<?php

declare(strict_types=1);

namespace Nucleo\Schema;

defined('ABSPATH') || exit;

use Nucleo\Bindings\BindSlot;
use Nucleo\Blocks\AncestorValidator;
use Nucleo\Blocks\Core\IconRenderer;
use Nucleo\Blocks\IconSlot;
use Nucleo\Blocks\Manifest;
use Nucleo\Blocks\NodeValidator;
use Nucleo\Blocks\Registry;
use Nucleo\Compiler\DocumentService;
use Nucleo\Compiler\ExprScopes;
use Nucleo\Compiler\LinkRefs;
use Nucleo\Css\Breakpoints;
use Nucleo\Css\KeyedParts;
use Nucleo\Css\Motion;
use Nucleo\Css\CustomRules;
use Nucleo\Css\PropertyMap;
use Nucleo\Css\RoleStyles;
use Nucleo\Css\Sheet\Limits;
use Nucleo\Expr\Wp\Destination;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Expr\Wp\ScopeContext;
use Nucleo\Messages\BlockMessages;
use Nucleo\Seo\SeoMeta;
use Nucleo\Site\SiteIcons;
use Nucleo\Tokens\TokenResolver;
use RuntimeException;

/** Valida un documento: prima lo schema JSON, poi le regole che dipendono dai manifest dei blocchi. */
final class DocumentValidator
{
    /** Impostazioni ammesse su ogni blocco. lang: lingua del contenuto del nodo (attributo lang del suo primo elemento). */
    public const COMMON_SETTINGS = [
        'lang' => ['type' => 'string', 'pattern' => '^[a-z]{2,3}(-[A-Za-z0-9]{2,8}){0,3}$'],
        // Script del sito (scripts/<nome>.js) collegato al nodo: docs/contracts/behaviors-e-script.md.
        'script' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9-]{0,40}$'],
        'className' => ['type' => 'string'],
        // Slot icon dei ruoli dell'anatomia (piano 3.4): ruolo → {name, position, only}; lo controlla checkIconSlots.
        'icons' => ['type' => 'object'],
    ];

    /** Frecce che nc/menu disegna da sé (mobileArrowIcon, settings.icons.link.name). */
    private const MENU_ARROWS = ['chevron', 'arrow'];

    private const SCHEMA_FILE = __DIR__ . '/../../schema/document.schema.json';

    /** Tipi JSON Schema veri. Gli altri tipi dei manifest (es. "inline-rich-text") si validano come stringa. */
    private const JSON_TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object'];

    private const ROLE_CONDITION = '/^(?:not_)?role:[a-z0-9_-]+$/D';

    /** Regola dell'id di un nodo: stessa di document.schema.json $defs.nodeId. */
    private const NODE_ID = '/^[a-z0-9]{1,12}$/D';

    /** Condizioni sul valore di un campo: con source e field; equals, not_equals e in anche con value. */
    private const FIELD_CONDITIONS = ['filled', 'empty', 'equals', 'not_equals', 'in'];

    /** Sorgenti ammesse in visibility.when: stesso elenco di document.schema.json. */
    private const FIELD_SOURCES = ['post', 'nucleo', 'item', 'acf', 'metabox', 'jetengine', 'author', 'term', 'site'];

    /** Codice degli errori di stile su un blocco che non ha il gruppo: DocumentService li riassume tutti insieme. */
    public const STYLE_GROUP_CODE = 'style_group_unsupported';

    /** Contenitore proposto per avvolgere un nodo che non ha il gruppo di stile. */
    private const WRAPPER = 'nc/container';

    /** Figli citati al massimo nel suggerimento di una chiave di stile da spostare. */
    private const MOVE_IDS_MAX = 4;




    /** @var array<string,mixed>|null */
    private ?array $schema = null;
    /** @var list<array{type:string,id:string}> antenati del nodo in visita, dalla radice al genitore */
    private array $ancestors = [];

    private readonly JsonSchemaValidator $validator;

    /**
     * @param ?TokenResolver $tokens token del sito: un riferimento $gruppo.chiave sconosciuto nello stile è un errore.
     *                               Senza token il controllo si salta (test dei soli manifest).
     */
    public function __construct(private readonly Registry $r, ?JsonSchemaValidator $v = null, private readonly ?TokenResolver $tokens = null)
    {
        $this->validator = $v ?? new JsonSchemaValidator();
    }

    /**
     * @param array<string,mixed> $doc
     * @return list<ValidationError>
     */
    public function validate(array $doc): array
    {
        $errors = $this->validator->validate($doc, $this->documentSchema());
        $this->ancestors = [];

        $ids = [];
        $walked = [];
        if (is_array($doc['root'] ?? null)) {
            $this->walk($doc['root'], '/root', null, $ids, $walked, ExprScopes::root($doc));
        }
        $noindex = $doc['meta']['seo']['noindex'] ?? null;
        if (is_array($noindex)) {
            $this->checkExprForm($noindex, '/meta/seo/noindex', Destination::for('visible'), ExprScopes::root($doc), [], $walked);
        }
        $this->checkSeoExprs($doc['meta']['seo'] ?? null, ExprScopes::root($doc), $walked);

        // Un id o un className che la regola rifiuta lo segnala walk() con la regola e la proposta: l'errore dello schema sullo stesso campo si toglie.
        $idPaths = [];
        foreach ($walked as $e) {
            if (str_ends_with($e->path, '/id') || str_ends_with($e->path, '/settings/className')) {
                $idPaths[] = $e->path;
            }
        }
        $errors = array_values(array_filter($errors, static fn (ValidationError $e): bool => !(str_ends_with($e->path, '/id') || str_ends_with($e->path, '/settings/className')) || !in_array($e->path, $idPaths, true)));

        return $this->unique([...$errors, ...$walked]);
    }

    /** @return array<string,mixed> */
    private function documentSchema(): array
    {
        if ($this->schema === null) {
            $raw = file_get_contents(self::SCHEMA_FILE);
            $decoded = $raw === false ? null : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
                throw new RuntimeException(sprintf(/* translators: %s: schema file path */ __('document schema is not readable: %s', 'nucleo'), self::SCHEMA_FILE));
            }
            $this->schema = $decoded;
        }

        return $this->schema;
    }

    /**
     * @param array<string,mixed> $node
     * @param array<string,true> $ids
     * @param list<ValidationError> $errors
     */
    private function walk(array $node, string $path, ?string $parent, array &$ids, array &$errors, ScopeContext $scope): void
    {
        $type = $node['type'] ?? null;
        $manifest = is_string($type) ? $this->r->get($type) : null;

        if ($manifest === null) {
            $errors[] = new ValidationError(
                "$path/type",
                sprintf(/* translators: %s: block type, or "missing" when absent */ __('block type not registered: %s', 'nucleo'), is_string($type) ? $type : __('missing', 'nucleo')),
                is_string($type) ? $type : null,
                array_keys($this->r->all()),
                __('use one of the registered block types', 'nucleo'),
            );
        }

        $id = $node['id'] ?? null;
        if (is_string($id)) {
            if (preg_match(self::NODE_ID, $id) !== 1) {
                $fixed = substr((string) preg_replace('/[^a-z0-9]/', '', strtolower($id)), 0, 12);
                // translators: %s: suggested node id.
                $hint = $fixed !== '' ? sprintf(__('use "%s"', 'nucleo'), $fixed) : __('use 1 to 12 lowercase letters or digits', 'nucleo');
                // translators: %s: hint on how to fix the id.
                $errors[] = new ValidationError("$path/id", sprintf(__('id must match ^[a-z0-9]{1,12}$ (lowercase letters and digits, max 12): %s', 'nucleo'), $hint), $id, [], $fixed !== '' ? $fixed : $hint);
            }
            if (isset($ids[$id])) {
                $errors[] = new ValidationError("$path/id", sprintf(/* translators: %s: duplicated id */ __('duplicate id: %s', 'nucleo'), $id), $id, [], __('every id in the document must be unique', 'nucleo'));
            }
            $ids[$id] = true;
        }

        if ($manifest !== null) {
            $this->checkParent($manifest, $parent, $path, $errors);
            $this->checkProps($node, 'content', $manifest->content, $path, $errors);
            $this->checkProps($node, 'settings', $manifest->settings + self::COMMON_SETTINGS, $path, $errors);
            $this->checkClassName($node, $path, $errors);
            $this->checkMessages($node, $manifest, $path, $errors);
            $this->checkStyle($node, $manifest, $parent, $path, $errors);
            $this->checkBind($node, $manifest, $path, $scope, $errors);
            $this->checkNode($node, $manifest, $path, $errors);
            $this->checkAncestor($manifest, $path, $errors);
            $this->checkAncestors($node, $manifest, $path, $errors);
            if ($manifest->name === 'nc/icon') {
                $this->checkIcon($node, $path, $errors);
            } elseif ($manifest->name === 'nc/menu') {
                $this->checkIcon($node, $path, $errors, 'mobileArrowIcon', self::MENU_ARROWS);
            }
            $this->checkIconSlots($node, $manifest, $path, $errors);
        }

        $this->checkUrls($node, $path, $errors);
        $this->checkVisibility($node, $path, $scope, $errors);

        $children = $node['children'] ?? [];
        if (!is_array($children)) {
            return;
        }

        if ($manifest !== null && $children !== []) {
            $this->checkChildTypes($manifest, $children, $path, $errors);
        }

        $childScope = ExprScopes::child(is_string($type) ? $type : '', is_array($node['settings'] ?? null) ? $node['settings'] : [], $scope);
        $this->ancestors[] = ['type' => is_string($type) ? $type : '', 'id' => is_string($id) ? $id : ''];
        foreach ($children as $i => $child) {
            if (is_array($child)) {
                $this->walk($child, "$path/children/$i", is_string($type) ? $type : null, $ids, $errors, $childScope);
            }
        }
        array_pop($this->ancestors);
    }

    /**
     * Chiavi che un nodo del blocco può legare in bind: content.<nome> e settings.<nome> del manifest.
     * nucleo/catalog-get le restituisce in supports.bind.
     * @return list<string>
     */
    public static function bindKeys(Manifest $manifest): array
    {
        $content = array_keys($manifest->content);

        return array_merge(
            array_map(static fn (string $k): string => "content.$k", array_map('strval', $content)),
            array_map(static fn (string $k): string => "settings.$k", array_map('strval', array_keys($manifest->settings))),
        );
    }

    /**
     * Chiavi di bind: content.<nome> o settings.<nome> dichiarati dal blocco. Le altre il compilatore le scarta in silenzio.
     * @param array<string,mixed> $node
     * @param list<ValidationError> $errors
     */
    private function checkBind(array $node, Manifest $manifest, string $path, ScopeContext $scope, array &$errors): void
    {
        $bind = $node['bind'] ?? [];
        if (!is_array($bind)) {
            return;
        }
        $allowed = self::bindKeys($manifest);
        foreach (array_keys($bind) as $key) {
            $keyErrors = count($errors);
            // settings.params.<nome> del nc/section-ref: il nome lo controlla SectionExpander contro i parametri dichiarati.
            $sectionParam = ($node['type'] ?? null) === 'nc/section-ref' && str_starts_with((string) $key, 'settings.params.');
            if (!$sectionParam && !in_array((string) $key, $allowed, true)) {
                $errors[] = new ValidationError(
                    "$path/bind/$key",
                    sprintf(/* translators: %s: bind key */ __('bind key not declared in the block: %s', 'nucleo'), (string) $key),
                    (string) $key,
                    $allowed,
                    __('use content.<name> or settings.<name> with a property of the block', 'nucleo'),
                );
            }
            $spec = $bind[$key] ?? null;
            if (!is_array($spec)) {
                continue;
            }
            $bindPath = "$path/bind/$key";
            if (array_key_exists('expr', $spec)) {
                $this->checkExprForm($spec, $bindPath, Destination::for((string) $key), $scope, ['fallback'], $errors);
                continue;
            }
            if (array_key_exists('separator', $spec) && (!is_string($spec['separator']) || mb_strlen($spec['separator']) > 20)) {
                $errors[] = new ValidationError(
                    "$bindPath/separator",
                    __('separator must be a text of at most 20 characters', 'nucleo'),
                    is_scalar($spec['separator']) ? $spec['separator'] : null,
                    [],
                    __('use a shorter separator', 'nucleo'),
                );
            }
            $this->checkCaseAndTemplate($spec, $bindPath, $errors);
            if (is_string($spec['source'] ?? null) && is_string($spec['field'] ?? null)) {
                $this->checkBindField($spec['source'], $spec['field'], "$bindPath/field", $errors);
            }
            $this->checkVia($spec, $bindPath, $errors);
            if (array_key_exists('parts', $spec)) {
                $this->checkBindParts($spec['parts'], $bindPath, $errors);
            }
            if (count($errors) === $keyErrors) {
                $this->checkLegacyTranslation('bind', $spec, Destination::for((string) $key), $bindPath, $scope, $errors);
            }
        }
    }

    /**
     * Parti di un bind: da 1 a 6 oggetti, ognuno con source e field validi come un bind singolo; errori a .../parts/<i>.
     * @param list<ValidationError> $errors
     */
    private function checkBindParts(mixed $parts, string $bindPath, array &$errors): void
    {
        if (!is_array($parts) || !array_is_list($parts) || count($parts) < 1 || count($parts) > 6) {
            $errors[] = new ValidationError(
                "$bindPath/parts",
                __('parts must be a list of 1 to 6 binds', 'nucleo'),
                is_scalar($parts) ? $parts : null,
                [],
                __('give one to six parts, each with source and field', 'nucleo'),
            );

            return;
        }
        foreach ($parts as $i => $part) {
            $partPath = "$bindPath/parts/$i";
            if (!is_array($part) || !is_string($part['source'] ?? null) || !is_string($part['field'] ?? null)) {
                $errors[] = new ValidationError(
                    $partPath,
                    __('each part needs a source and a field', 'nucleo'),
                    null,
                    [],
                    __('add source and field to the part', 'nucleo'),
                );
                continue;
            }
            $this->checkCaseAndTemplate($part, $partPath, $errors);
            $this->checkBindField($part['source'], $part['field'], $partPath, $errors);
            $this->checkVia($part, $partPath, $errors);
        }
    }

    /**
     * Case e template di un bind o di una parte. Il template è un testo con {value} oppure un oggetto
     * {zero?, one, other} di testi da 200 caratteri al massimo, con {value} facoltativo.
     * @param array<mixed> $spec
     * @param list<ValidationError> $errors
     */
    private function checkCaseAndTemplate(array $spec, string $at, array &$errors): void
    {
        if (array_key_exists('case', $spec) && !in_array($spec['case'], ['lower', 'upper', 'capitalize'], true)) {
            $errors[] = new ValidationError(
                "$at/case",
                __('case must be lower, upper or capitalize', 'nucleo'),
                is_scalar($spec['case']) ? $spec['case'] : null,
                ['lower', 'upper', 'capitalize'],
                __('use lower, upper or capitalize', 'nucleo'),
            );
        }
        if (!array_key_exists('template', $spec)) {
            return;
        }
        $template = $spec['template'];
        if (is_array($template)) {
            $valid = array_diff(array_keys($template), ['zero', 'one', 'other']) === []
                && is_string($template['one'] ?? null) && is_string($template['other'] ?? null);
            foreach ($template as $form) {
                if (!is_string($form) || mb_strlen($form) > 200) {
                    $valid = false;
                }
            }
            if (!$valid) {
                $errors[] = new ValidationError(
                    "$at/template",
                    __('template object must have one and other, and at most zero, one and other, each up to 200 characters', 'nucleo'),
                    null,
                    ['zero', 'one', 'other'],
                    __('write template as {"one": "...", "other": "..."}', 'nucleo'),
                );
            }

            return;
        }
        if (!is_string($template) || !str_contains($template, '{value}')) {
            $errors[] = new ValidationError(
                "$at/template",
                __('template must be a text containing {value}', 'nucleo'),
                is_scalar($template) ? $template : null,
                [],
                __('add {value} where the bound value goes', 'nucleo'),
            );
        }
    }

    /**
     * via di un bind, di una parte o di una condizione: chiave di una relation del modello, con una sorgente che legge un post.
     * @param array<string,mixed> $spec
     * @param list<ValidationError> $errors
     */
    private function checkVia(array $spec, string $at, array &$errors): void
    {
        if (!array_key_exists('via', $spec)) {
            return;
        }
        $via = $spec['via'];
        if (!is_string($via) || !FieldCatalog::isAnyRelation($via)) {
            $errors[] = new ValidationError(
                "$at/via",
                sprintf(/* translators: %s: value of via */ __('via is not a relation field of the model: %s', 'nucleo'), is_scalar($via) ? (string) $via : ''),
                is_scalar($via) ? $via : null,
                [],
                __('use the key of a relation field, for example the field that links an event to its speaker', 'nucleo'),
                'unknown_field',
            );
        }
        if (!in_array($spec['source'] ?? null, BindSlot::VIA_SOURCES, true)) {
            $errors[] = new ValidationError(
                "$at/via",
                __('via works only with a source that reads a post', 'nucleo'),
                is_string($spec['source'] ?? null) ? $spec['source'] : null,
                BindSlot::VIA_SOURCES,
                __('remove via or use one of these sources', 'nucleo'),
            );
        }
    }

    /**
     * Campo di una sorgente non valido: errore con codice unknown_field al percorso indicato.
     * @param list<ValidationError> $errors
     */
    private function checkBindField(string $source, string $field, string $at, array &$errors): void
    {
        $unknown = FieldCatalog::check($source, $field);
        if ($unknown !== null) {
            $errors[] = new ValidationError(
                $at,
                $unknown,
                $field,
                [],
                __('use a field that exists for the source', 'nucleo'),
                'unknown_field',
            );
        }
    }

    /**
     * Nome di un'icona (nc/icon name, nc/menu mobileArrowIcon): del set interno oppure del sito (opzione nucleo_icons).
     * @param array<string,mixed> $node
     * @param list<ValidationError> $errors
     * @param list<string> $extra valori propri del blocco ammessi oltre ai nomi di icona
     */
    private function checkIcon(array $node, string $path, array &$errors, string $key = 'name', array $extra = []): void
    {
        $settings = $node['settings'] ?? null;
        $name = is_array($settings) ? ($settings[$key] ?? null) : null;
        if (!is_string($name)) {
            return; // Il nome mancante o di tipo sbagliato lo segnala lo schema.
        }

        $allowed = $this->iconNames($extra);
        if (in_array($name, $allowed, true)) {
            return;
        }

        $errors[] = new ValidationError(
            "$path/settings/$key",
            sprintf(/* translators: %s: icon name */ __('unknown icon: %s', 'nucleo'), $name),
            $name,
            $allowed,
            __('use a built-in icon or add a site icon with nucleo-icons-set', 'nucleo'),
        );
    }

    /**
     * Nomi che lo slot accetta oltre alle icone: quelli che il blocco disegna da sé e che il suo preset già accetta
     * (enum e default dell'impostazione nominata da preset.name; chevron e arrow di nc/menu, come mobileArrowIcon).
     * @param array{preset:array{name?:string}} $spec
     * @return list<string>
     */
    private static function iconKeywords(\Nucleo\Blocks\Manifest $manifest, array $spec): array
    {
        $setting = $manifest->settings[$spec['preset']['name'] ?? ''] ?? [];
        $keywords = is_array($setting['enum'] ?? null) ? $setting['enum'] : [];
        $keywords[] = $setting['default'] ?? null;
        if ($manifest->name === 'nc/menu') {
            $keywords = [...$keywords, ...self::MENU_ARROWS];
        }

        $out = [];
        foreach ($keywords as $keyword) {
            if (is_string($keyword) && $keyword !== '' && !in_array($keyword, $out, true)) {
                $out[] = $keyword;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $extra
     * @return list<string>
     */
    private function iconNames(array $extra = []): array
    {
        return [...$extra, ...IconRenderer::names(), ...array_map('strval', array_keys(SiteIcons::all()))];
    }

    /**
     * settings.icons.<ruolo> (slot di IconSlot): il ruolo deve avere uno slot nel manifest; i campi sono name, position, only.
     * @param array<string,mixed> $node
     * @param list<ValidationError> $errors
     */
    private function checkIconSlots(array $node, Manifest $manifest, string $path, array &$errors): void
    {
        $settings = $node['settings'] ?? null;
        $icons = is_array($settings) ? ($settings['icons'] ?? null) : null;
        if (!is_array($icons)) {
            return;
        }

        $slots = array_keys($manifest->icons);
        foreach ($icons as $key => $slot) {
            $role = (string) $key;
            $at = "$path/settings/icons/$role";
            if (!array_key_exists($role, $manifest->anatomy)) {
                $errors[] = new ValidationError(
                    $at,
                    sprintf(/* translators: %s: anatomy role */ __('unknown icon role: %s', 'nucleo'), $role),
                    $role,
                    $slots,
                    __('use one of the roles that have an icon slot', 'nucleo'),
                    'icon_role_unknown',
                );
                continue;
            }
            if (!isset($manifest->icons[$role])) {
                $errors[] = new ValidationError(
                    $at,
                    sprintf(/* translators: %s: anatomy role */ __('role has no icon slot: %s', 'nucleo'), $role),
                    $role,
                    $slots,
                    __('use one of the roles that have an icon slot', 'nucleo'),
                    'icon_role_no_slot',
                );
                continue;
            }
            if (!is_array($slot) || array_diff(array_keys($slot), IconSlot::FIELDS) !== []) {
                $errors[] = new ValidationError(
                    $at,
                    sprintf(/* translators: %s: anatomy role */ __('icon slot of role %s must be an object with name, position or only', 'nucleo'), $role),
                    $slot,
                    IconSlot::FIELDS,
                    __('use an object with the keys name, position and only', 'nucleo'),
                    'icon_slot_shape',
                );
                continue;
            }

            $spec = $manifest->icons[$role];
            if (array_key_exists('name', $slot)) {
                $name = $slot['name'];
                $allowed = $this->iconNames(self::iconKeywords($manifest, $spec));
                if (!is_string($name) || ($name !== '' && !in_array($name, $allowed, true))) {
                    $errors[] = new ValidationError(
                        "$at/name",
                        sprintf(/* translators: %s: icon name */ __('unknown icon: %s', 'nucleo'), is_string($name) ? $name : gettype($name)),
                        $name,
                        $allowed,
                        __('use a built-in icon or add a site icon with nucleo-icons-set', 'nucleo'),
                        'icon_unknown',
                    );
                }
            }
            if (array_key_exists('position', $slot)) {
                $position = $slot['position'];
                if (!is_string($position) || !in_array($position, $spec['positions'], true)) {
                    $errors[] = new ValidationError(
                        "$at/position",
                        sprintf(/* translators: %s: icon position */ __('icon position not accepted: %s', 'nucleo'), is_string($position) ? $position : gettype($position)),
                        $position,
                        $spec['positions'],
                        $spec['positions'] === [] ? __('remove position', 'nucleo') : __('use one of the positions allowed for this role', 'nucleo'),
                        'icon_position',
                    );
                }
            }
            if (array_key_exists('only', $slot)) {
                $only = $slot['only'];
                if (!is_bool($only) || ($only === true && !$spec['only'])) {
                    $errors[] = new ValidationError(
                        "$at/only",
                        __('icon only not accepted for this role', 'nucleo'),
                        $only,
                        [],
                        __('use false, or true only on a role that allows only', 'nucleo'),
                        'icon_only',
                    );
                }
            }
        }
    }

    /**
     * Controlli sugli antenati, se il renderer implementa AncestorValidator (ADR-017).
     * @param array<string,mixed> $node
     * @param list<ValidationError> $errors
     */
    private function checkAncestors(array $node, Manifest $manifest, string $path, array &$errors): void
    {
        try {
            $renderer = $this->r->renderer($manifest->name);
        } catch (\Throwable) {
            return;
        }
        if ($renderer instanceof AncestorValidator) {
            array_push($errors, ...$renderer->validateAncestors($node, $path, $this->ancestors));
        }
    }

    /**
     * Controlli propri del blocco, se il renderer implementa NodeValidator.
     * @param array<string,mixed> $node
     * @param list<ValidationError> $errors
     */
    private function checkNode(array $node, Manifest $manifest, string $path, array &$errors): void
    {
        try {
            $renderer = $this->r->renderer($manifest->name);
        } catch (\Throwable) {
            return; // Renderer non caricabile: il compilatore lo segnala.
        }
        if ($renderer instanceof NodeValidator) {
            array_push($errors, ...$renderer->validateNode($node, $path));
        }
    }

    /**
     * @param array<mixed> $children
     * @param list<ValidationError> $errors
     */
    private function checkChildTypes(Manifest $manifest, array $children, string $path, array &$errors): void
    {
        if ($manifest->children === false) {
            $errors[] = new ValidationError(
                "$path/children",
                sprintf(/* translators: %s: block name */ __('block %s does not accept children', 'nucleo'), $manifest->name),
                null,
                [],
                __('remove the children or use a container block', 'nucleo'),
            );
            return;
        }

        if (!is_array($manifest->children)) {
            return;
        }

        foreach ($children as $i => $child) {
            $childType = is_array($child) ? ($child['type'] ?? null) : null;
            if (!is_string($childType) || !in_array($childType, $manifest->children, true)) {
                $errors[] = new ValidationError(
                    "$path/children/$i/type",
                    sprintf(/* translators: %s: block name */ __('child type not allowed by %s', 'nucleo'), $manifest->name),
                    is_string($childType) ? $childType : null,
                    $manifest->children,
                    __('use one of the allowed child types', 'nucleo'),
                );
            }
        }
    }

    /** @param list<ValidationError> $errors */
    private function checkParent(Manifest $manifest, ?string $parent, string $path, array &$errors): void
    {
        if ($manifest->parents === null || in_array($parent, $manifest->parents, true)) {
            return;
        }

        $errors[] = new ValidationError(
            "$path/type",
            sprintf(/* translators: 1: block name, 2: parent block type */ __('%1$s cannot be placed under %2$s', 'nucleo'), $manifest->name, $parent ?? __('the root', 'nucleo')),
            $parent,
            $manifest->parents,
            __('move it under one of the allowed parent blocks', 'nucleo'),
        );
    }

    /**
     * ancestor del manifest: uno dei tipi deve stare tra gli antenati, a qualunque profondità.
     * @param list<ValidationError> $errors
     */
    private function checkAncestor(Manifest $manifest, string $path, array &$errors): void
    {
        $ancestors = array_column($this->ancestors, 'type');
        if ($manifest->ancestor === null || array_intersect($manifest->ancestor, $ancestors) !== []) {
            return;
        }

        $errors[] = new ValidationError(
            "$path/type",
            sprintf(/* translators: 1: block name, 2: allowed ancestor types */ __('%1$s must be inside %2$s', 'nucleo'), $manifest->name, implode(', ', $manifest->ancestor)),
            $ancestors === [] ? null : $ancestors[count($ancestors) - 1],
            $manifest->ancestor,
            __('move it inside one of the allowed blocks, at any depth', 'nucleo'),
            code: 'bad_ancestor',
        );
    }

    /**
     * @param array<string,mixed> $node
     * @param array<string,array<string,mixed>> $decl
     * @param list<ValidationError> $errors
     */
    private function checkProps(array $node, string $key, array $decl, string $path, array &$errors): void
    {
        $values = $node[$key] ?? [];
        if (!is_array($values)) {
            return; // Lo schema JSON segnala già il tipo sbagliato.
        }

        // Una proprietà legata da bind (content.X, settings.X) non è obbligatoria nel documento: il valore arriva dal binding.
        $bound = is_array($node['bind'] ?? null) ? array_keys($node['bind']) : [];
        $this->checkValues($values, "$path/$key", $decl, $key, $errors, $bound);
    }

    /**
     * content.messages: chiavi dichiarate dal blocco e testi che compilano (docs/contracts/messages.md).
     * @param array<string,mixed> $node
     * @param list<ValidationError> $errors
     */
    private function checkMessages(array $node, Manifest $manifest, string $path, array &$errors): void
    {
        $content = $node['content'] ?? null;
        if ($manifest->messages === [] || !is_array($content) || !array_key_exists('messages', $content)) {
            return;
        }
        foreach (BlockMessages::errors($manifest, $content['messages']) as $e) {
            $errors[] = new ValidationError(
                "$path/content/messages" . ($e['key'] !== '' ? '/' . $e['key'] : ''),
                $e['code'] . ': ' . $e['message'],
                null,
                $e['allowed'],
                $e['fix'],
            );
        }
    }

    /**
     * settings.className: su ogni blocco, nomi di classe separati da uno spazio, senza ripetizioni. Un valore non stringa
     * lo segnala checkValues.
     * @param array<string,mixed> $node
     * @param list<ValidationError> $errors
     */
    private function checkClassName(array $node, string $path, array &$errors): void
    {
        $settings = $node['settings'] ?? null;
        $value = is_array($settings) ? ($settings['className'] ?? null) : null;
        if (!is_string($value)) {
            return;
        }
        $names = explode(' ', $value);
        if (preg_match(Limits::CLASS_NAME, $value) === 1 && count($names) === count(array_unique($names))) {
            return;
        }

        $errors[] = new ValidationError(
            "$path/settings/className",
            __('className must be lowercase class names separated by one space, no repeats, at most 8 names of 41 characters', 'nucleo'),
            $value,
            [],
            __('use names like "hero dark"', 'nucleo'),
        );
    }

    /**
     * Chiavi dichiarate, valori e campi required di content, settings o di un elemento di un array con "item".
     * @param array<mixed> $values
     * @param array<string,mixed> $decl
     * @param list<ValidationError> $errors
     * @param list<string> $bound chiavi di bind ("content.X", "settings.X") che non richiedono un valore nel documento
     */
    private function checkValues(array $values, string $base, array $decl, string $label, array &$errors, array $bound = []): void
    {
        foreach ($values as $name => $value) {
            $name = (string) $name;
            if (!isset($decl[$name]) || !is_array($decl[$name])) {
                $errors[] = new ValidationError(
                    "$base/$name",
                    sprintf(/* translators: 1: "content", "settings" or "item", 2: property name */ __('%1$s not declared in the block: %2$s', 'nucleo'), $label, $name),
                    is_array($value) ? null : $value,
                    array_keys($decl),
                    __('remove the key or use one of the allowed ones', 'nucleo'),
                );
                continue;
            }

            foreach ($this->validator->validate($value, $this->propertySchema($decl[$name])) as $e) {
                $errors[] = new ValidationError("$base/$name" . $e->path, $e->message, $e->got, $e->allowed, $e->fix);
            }

            // Array con "item" nel manifest: ogni elemento è un oggetto con le chiavi dichiarate in "item".
            $item = $decl[$name]['item'] ?? null;
            if (is_array($item) && is_array($value)) {
                foreach ($value as $i => $element) {
                    if (!is_array($element)) {
                        $errors[] = new ValidationError("$base/$name/$i", __('each item must be an object', 'nucleo'), $element, [], __('use an object with the item keys', 'nucleo'));
                        continue;
                    }
                    $this->checkValues($element, "$base/$name/$i", $item, 'item', $errors);
                }
            }
        }

        foreach ($decl as $name => $prop) {
            if (
                is_array($prop) && ($prop['required'] ?? false) === true && !array_key_exists((string) $name, $values)
                && !in_array("$label.$name", $bound, true)
            ) {
                $errors[] = new ValidationError(
                    "$base/$name",
                    sprintf(/* translators: %s: property name */ __('required field missing: %s', 'nucleo'), $name),
                    null,
                    [],
                    __('add the required value', 'nucleo'),
                );
            }
        }
    }

    /**
     * @param array<string,mixed> $node
     * @param list<ValidationError> $errors
     */
    private function checkStyle(array $node, Manifest $manifest, ?string $parent, string $path, array &$errors): void
    {
        $supports = $manifest->supports;
        $style = $node['style'] ?? [];
        if (!is_array($style)) {
            return;
        }

        // Chiavi riservate: style.parts, style.custom e style.roles si validano qui, non come gruppi di stile.
        if (array_key_exists('parts', $style)) {
            $this->checkParts($style['parts'], $manifest, $path, $errors);
        }
        if (array_key_exists('custom', $style)) {
            $this->checkCustom($style['custom'], $path, $errors);
        }
        if (array_key_exists('roles', $style)) {
            $roles = $this->r->roleSelectors()[$manifest->name] ?? [];
            $unknown = fn (string $v): ?string => $this->unknownToken($v);
            array_push($errors, ...RoleStyles::errors($style['roles'], $roles, "$path/style", $unknown));
        }

        $groups = is_array($supports['style'] ?? null) ? array_values($supports['style']) : [];
        foreach ($style as $key => $value) {
            $key = (string) $key;
            if ($key === 'parts' || $key === 'custom' || $key === 'roles') {
                continue;
            }
            $at = "$path/style/$key";
            $group = PropertyMap::group($key);

            if ($group === null) {
                $errors[] = new ValidationError(
                    $at,
                    sprintf(/* translators: %s: style property name */ __('unknown style property: %s', 'nucleo'), $key),
                    $key,
                    $groups,
                    __('use a property from one of the style groups supported by the block', 'nucleo'),
                );
                continue;
            }
            if (!in_array($group, $groups, true)) {
                $errors[] = new ValidationError(
                    $at,
                    sprintf(/* translators: %s: style group name */ __('style group "%s" not supported by the block', 'nucleo'), $group),
                    $key,
                    $groups,
                    $this->whereStyleGoes($node, $manifest, $parent, $path, $key, $value, $group),
                    self::STYLE_GROUP_CODE,
                );
                continue;
            }

            $this->checkStyleValue($key, $group, $value, $at, $errors);
        }
    }

    /**
     * Valore di una chiave di stile, semplice oppure per breakpoint (base, md, lg, xl). Lo usano i nodi e le parti.
     *
     * @param list<ValidationError> $errors
     */
    private function checkStyleValue(string $key, string $group, mixed $value, string $at, array &$errors): void
    {
        $values = is_array($value) ? $value : [$value];
        foreach ($values as $bp => $v) {
            if ($group === 'motion' && !Motion::accepts($key, $v)) {
                $errors[] = new ValidationError(
                    is_array($value) ? "$at/$bp" : $at,
                    sprintf(/* translators: %s: style property name */ __('motion value not allowed for %s', 'nucleo'), $key),
                    $v,
                    Motion::allowed($key),
                    __('use one of the allowed motion values', 'nucleo'),
                );
                continue;
            }
            if (!PropertyMap::accepts($key, $v)) {
                $errors[] = new ValidationError(
                    is_array($value) ? "$at/$bp" : $at,
                    sprintf(/* translators: %s: style property name */ __('value not allowed for %s', 'nucleo'), $key),
                    $v,
                    PropertyMap::allowed($key),
                    __('use one of the allowed values', 'nucleo'),
                );
                continue;
            }
            if (is_string($v) && !Sanitizer::cssValue($v)) {
                $errors[] = new ValidationError(
                    is_array($value) ? "$at/$bp" : $at,
                    sprintf(/* translators: %s: style property name */ __('CSS value not allowed for %s', 'nucleo'), $key),
                    $v,
                    [],
                    __('remove ; { } < > \\ /* */ url( image-set( image( cross-fade( element( src( expression( @import and control characters; close every parenthesis and quote', 'nucleo'),
                );
                continue;
            }
            $unknown = is_string($v) ? $this->unknownToken($v) : null;
            if ($unknown !== null) {
                $errors[] = new ValidationError(
                    is_array($value) ? "$at/$bp" : $at,
                    sprintf(/* translators: %s: token reference, e.g. $space.20 */ __('unknown token: %s', 'nucleo'), $unknown),
                    $v,
                    [],
                    __('use a token that exists (nucleo/tokens-get) or add it with nucleo/tokens-set', 'nucleo'),
                );
            }
        }
    }

    /**
     * style.parts: oggetto nome parte → chiavi di stile. Le parti sono quelle del manifest; i gruppi sono PropertyMap::PART_GROUPS.
     *
     * @param list<ValidationError> $errors
     */
    private function checkParts(mixed $parts, Manifest $manifest, string $path, array &$errors): void
    {
        $base = "$path/style/parts";
        if (!is_array($parts)) {
            $errors[] = new ValidationError($base, __('style.parts must be an object of part name to style', 'nucleo'), $parts, [], __('use {part: {styleKey: value}}', 'nucleo'));
            return;
        }

        $declared = array_keys($manifest->parts);
        foreach ($parts as $name => $partStyle) {
            $name = (string) $name;
            $partAt = "$base/$name";
            if (KeyedParts::resolve($manifest->parts, $name) === null) {
                $errors[] = new ValidationError(
                    $partAt,
                    sprintf(/* translators: %s: part name */ __('part not declared in the block: %s', 'nucleo'), $name),
                    $name,
                    $declared,
                    __('use one of the parts declared by the block', 'nucleo'),
                );
                continue;
            }
            if (!is_array($partStyle)) {
                $errors[] = new ValidationError($partAt, sprintf(/* translators: %s: part name */ __('style of the part must be an object: %s', 'nucleo'), $name), $partStyle, [], __('use {styleKey: value}', 'nucleo'));
                continue;
            }

            foreach ($partStyle as $key => $value) {
                $key = (string) $key;
                $at = "$partAt/$key";
                $group = PropertyMap::group($key);
                if ($group === null) {
                    $errors[] = new ValidationError(
                        $at,
                        sprintf(/* translators: %s: style property name */ __('unknown style property: %s', 'nucleo'), $key),
                        $key,
                        PropertyMap::PART_GROUPS,
                        __('use a property from one of the style groups allowed in a part', 'nucleo'),
                    );
                    continue;
                }
                if (!in_array($group, PropertyMap::PART_GROUPS, true)) {
                    $errors[] = new ValidationError(
                        $at,
                        sprintf(/* translators: %s: style group name */ __('style group "%s" not allowed in a part', 'nucleo'), $group),
                        $key,
                        PropertyMap::PART_GROUPS,
                        __('use a property from one of the style groups allowed in a part', 'nucleo'),
                    );
                    continue;
                }
                $this->checkStyleValue($key, $group, $value, $at, $errors);
            }
        }
    }

    /**
     * style.custom: lista di regole strutturate (CustomRules); un errore per struttura, proprietà o valore.
     *
     * @param list<ValidationError> $errors
     */
    private function checkCustom(mixed $custom, string $path, array &$errors): void
    {
        $base = "$path/style/custom";
        // Struttura, selettore e nomi delle proprietà: liste chiuse di CustomRules. Qui si controllano i valori.
        $structure = CustomRules::errors($custom, $base);
        if ($structure !== [] || !is_array($custom)) {
            array_push($errors, ...$structure);
            return;
        }

        foreach ($custom as $i => $rule) {
            foreach ($rule['css'] as $property => $raw) {
                $property = (string) $property;
                // Valore per breakpoint: {"base": "sticky", "md": "static"}, come nelle altre chiavi di stile.
                $byBreakpoint = is_array($raw) && $raw !== [] && !array_is_list($raw) ? $raw : null;
                if ($byBreakpoint !== null && array_diff(array_keys($byBreakpoint), Breakpoints::KEYS) !== []) {
                    $errors[] = new ValidationError(
                        "$base/$i/css/$property",
                        sprintf(/* translators: %s: custom property name */ __('unknown breakpoint in the custom value of %s', 'nucleo'), $property),
                        array_keys($byBreakpoint),
                        Breakpoints::KEYS,
                    );
                    continue;
                }
                foreach ($byBreakpoint ?? ['' => $raw] as $bp => $value) {
                    $at = "$base/$i/css/$property" . ($bp === '' ? '' : "/$bp");
                    if (!is_string($value) && !is_int($value) && !is_float($value)) {
                        $errors[] = new ValidationError(
                            $at,
                            sprintf(/* translators: %s: custom property name */ __('custom value must be a string or a number: %s', 'nucleo'), $property),
                            is_array($value) ? null : $value,
                            [],
                            __('use a string or a number', 'nucleo'),
                        );
                        continue;
                    }
                    $code = CustomRules::valueError($property, $value);
                    if ($code !== null) {
                        $errors[] = match ($code) {
                            'media-property' => new ValidationError(
                                $at,
                                sprintf(/* translators: %s: custom property name */ __('media: reference not allowed for %s', 'nucleo'), $property),
                                $value,
                                [],
                                __('use media: only in background-image or other URL properties', 'nucleo'),
                            ),
                            'media-count' => new ValidationError(
                                $at,
                                sprintf(/* translators: %d: maximum number of media: references in one value */ __('too many media: references in one value (maximum %d)', 'nucleo'), CustomRules::MAX_MEDIA_REFS),
                                $value,
                                [],
                                sprintf(/* translators: %d: maximum number of media: references in one value */ __('use at most %d media: references in one value', 'nucleo'), CustomRules::MAX_MEDIA_REFS),
                            ),
                            default => new ValidationError(
                                $at,
                                sprintf(/* translators: %s: custom property name */ __('custom CSS value not allowed for %s', 'nucleo'), $property),
                                $value,
                                [],
                                __('remove ; { } < > \\ /* */ url( image-set( image( cross-fade( element( src( expression( @import and control characters; close every parenthesis and quote', 'nucleo'),
                            ),
                        };
                        continue;
                    }
                    $unknown = is_string($value) ? $this->unknownToken($value) : null;
                    if ($unknown !== null) {
                        $errors[] = new ValidationError(
                            $at,
                            sprintf(/* translators: %s: token reference, e.g. $space.20 */ __('unknown token: %s', 'nucleo'), $unknown),
                            $value,
                            [],
                            __('use a token that exists (nucleo/tokens-get) or add it with nucleo/tokens-set', 'nucleo'),
                        );
                    }
                }
            }
        }
    }

    /** Primo riferimento $gruppo.chiave del valore che non esiste nei token del sito, o null. */
    private function unknownToken(string $value): ?string
    {
        if ($this->tokens === null || !str_contains($value, '$')) {
            return null;
        }
        preg_match_all('/\$[a-z]+\.[a-z0-9-]+/', $value, $matches);
        foreach ($matches[0] as $token) {
            if ($this->tokens->resolve($token) === null) {
                return $token;
            }
        }

        return null;
    }

    /**
     * Dove va una chiave di stile che il blocco rifiuta: sui figli che hanno il gruppo, oppure su un contenitore
     * che avvolge il nodo (doc-patch wrap), oppure su uno dei blocchi che hanno il gruppo.
     * @param array<string,mixed> $node
     */
    private function whereStyleGoes(array $node, Manifest $manifest, ?string $parent, string $path, string $key, mixed $value, string $group): string
    {
        $ids = [];
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
            $m = is_array($child) && is_string($child['type'] ?? null) ? $this->r->get($child['type']) : null;
            if ($m !== null && in_array($group, (array) ($m->supports['style'] ?? []), true) && is_scalar($child['id'] ?? null)) {
                $ids[] = sprintf('%s (%s)', (string) $child['id'], $m->name);
            }
        }
        if ($ids !== []) {
            /* translators: 1: style key, 2: style group, 3: child node ids with their block types. */
            return sprintf(__('move %1$s to the children that accept the %2$s group: %3$s', 'nucleo'), $key, $group, implode(', ', array_slice($ids, 0, self::MOVE_IDS_MAX)));
        }

        $accepting = [];
        foreach ($this->r->all() as $name => $m) {
            if (in_array($group, (array) ($m->supports['style'] ?? []), true)) {
                $accepting[] = (string) $name;
            }
        }
        if ($this->canWrap($manifest, $parent, $path, $accepting) && is_scalar($node['id'] ?? null)) {
            $patch = wp_json_encode(['op' => 'wrap', 'ids' => [(string) $node['id']], 'with' => ['type' => self::WRAPPER, 'style' => [$key => $value]]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            /* translators: 1: style key, 2: wrapper block type, 3: doc-patch operation as JSON. */
            return sprintf(__('wrap the node in %2$s and put %1$s on the wrapper: doc-patch %3$s, or do the same in the file', 'nucleo'), $key, self::WRAPPER, (string) $patch);
        }

        /* translators: 1: style key, 2: style group, 3: block types. */
        return sprintf(__('put %1$s on a block that accepts the %2$s group: %3$s', 'nucleo'), $key, $group, implode(', ', $accepting));
    }

    /**
     * Il nodo si può avvolgere in nc/container: non è il root, può stare dentro un contenitore qualsiasi
     * (nessun parents nel manifest) e il genitore accetta nc/container; il contenitore ha il gruppo.
     * @param list<string> $accepting blocchi che hanno il gruppo
     */
    private function canWrap(Manifest $manifest, ?string $parent, string $path, array $accepting): bool
    {
        if ($path === '/root' || $manifest->parents !== null || !in_array(self::WRAPPER, $accepting, true)) {
            return false;
        }
        $parentManifest = $parent !== null ? $this->r->get($parent) : null;
        if ($parentManifest === null) {
            return false;
        }

        return $parentManifest->children === true || (is_array($parentManifest->children) && in_array(self::WRAPPER, $parentManifest->children, true));
    }

    /**
     * @param array<string,mixed> $node
     * @param list<ValidationError> $errors
     */
    private function checkUrls(array $node, string $path, array &$errors): void
    {
        $checks = [['settings', 'href'], ['content', 'src']];
        foreach ($checks as [$section, $key]) {
            // Un valore legato da bind arriva dal binding: non è un URL scritto nel documento.
            if (is_array($node['bind'] ?? null) && array_key_exists("$section.$key", $node['bind'])) {
                continue;
            }
            $bag = $node[$section] ?? null;
            $value = is_array($bag) ? ($bag[$key] ?? null) : null;
            // settings.href accetta anche un riferimento interno ("page:chi-siamo"): diventa URL al salvataggio.
            if (is_string($value) && Sanitizer::url($value) === null && !($key === 'href' && LinkRefs::isRef($value))) {
                $errors[] = new ValidationError(
                    "$path/$section/$key",
                    sprintf(/* translators: 1: section name, 2: key name */ __('URL not allowed in %1$s.%2$s', 'nucleo'), $section, $key),
                    $value,
                    [],
                    $key === 'href' ? __('use an http(s), mailto:, tel: or relative URL, or a reference: home, page:<slug>, post:<slug>, <post-type>:<slug>, term:<taxonomy>/<slug>', 'nucleo') : __('use an http(s), mailto:, tel: or relative URL', 'nucleo'),
                );
            }
        }
    }

    /**
     * Condizioni di visibility.when: logged_in, logged_out, role:<slug>, oppure condizioni su un campo (FIELD_CONDITIONS).
     *
     * @param array<string,mixed> $node
     * @param list<ValidationError> $errors
     */
    private function checkVisibility(array $node, string $path, ScopeContext $scope, array &$errors): void
    {
        $visibility = $node['visibility'] ?? null;
        $when = is_array($visibility) ? ($visibility['when'] ?? null) : null;
        if (!is_array($when)) {
            return;
        }
        if (array_key_exists('expr', $when)) {
            $this->checkExprForm($when, "$path/visibility/when", Destination::for('visibility.when'), $scope, [], $errors);

            return;
        }

        $keyErrors = count($errors);
        foreach ($when as $i => $condition) {
            $is = is_array($condition) ? ($condition['is'] ?? null) : null;
            if (is_string($is) && ($is === 'logged_in' || $is === 'logged_out' || preg_match(self::ROLE_CONDITION, $is) === 1)) {
                continue;
            }
            if (is_string($is) && in_array($is, self::FIELD_CONDITIONS, true)) {
                $this->checkFieldCondition(is_array($condition) ? $condition : [], $is, "$path/visibility/when/$i", $errors);
                continue;
            }

            $errors[] = new ValidationError(
                "$path/visibility/when/$i/is",
                sprintf(/* translators: %s: condition found, or "missing" when absent */ __('visibility condition not allowed: %s', 'nucleo'), is_string($is) ? $is : __('missing', 'nucleo')),
                is_string($is) ? $is : null,
                ['logged_in', 'logged_out', 'role:<slug>', 'not_role:<slug>', 'filled', 'empty', 'equals', 'not_equals', 'in'],
                __('use logged_in, logged_out, role: or not_role: followed by a slug [a-z0-9_-]+, or filled, empty, equals, not_equals and in with a source and a field (equals, not_equals and in also with a value)', 'nucleo'),
            );
        }
        if ($when !== [] && count($errors) === $keyErrors) {
            $this->checkLegacyTranslation('when', $when, Destination::for('visibility.when'), "$path/visibility/when", $scope, $errors);
        }
    }

    /**
     * Le {expr} di meta.seo: title, description, image e, a ogni profondità, i valori di schema.
     *
     * @param list<ValidationError> $errors
     */
    private function checkSeoExprs(mixed $seo, ScopeContext $scope, array &$errors): void
    {
        if (!is_array($seo)) {
            return;
        }
        foreach (['title', 'description', 'image'] as $field) {
            if (is_array($seo[$field] ?? null)) {
                $this->checkExprForm($seo[$field], "/meta/seo/$field", SeoMeta::destination($field), $scope, [], $errors);
            }
        }
        $this->checkSchemaExprs($seo['schema'] ?? null, '/meta/seo/schema', $scope, $errors);
    }

    /** @param list<ValidationError> $errors */
    private function checkSchemaExprs(mixed $value, string $at, ScopeContext $scope, array &$errors): void
    {
        if (!is_array($value)) {
            return;
        }
        if (array_key_exists('expr', $value)) {
            $this->checkExprForm($value, $at, SeoMeta::destination('schema'), $scope, [], $errors);

            return;
        }
        foreach ($value as $key => $item) {
            $this->checkSchemaExprs($item, "$at/$key", $scope, $errors);
        }
    }

    /**
     * Forma {expr}: l'espressione va al linguaggio con lo scope del punto. Accanto ci possono essere solo le chiavi in $own:
     * altre chiavi della forma vecchia danno expr_mixed_form sull'oggetto.
     *
     * @param array<mixed> $value
     * @param list<string> $own
     * @param list<ValidationError> $errors
     */
    private function checkExprForm(array $value, string $at, Destination $dest, ScopeContext $scope, array $own, array &$errors): void
    {
        $mixed = array_values(array_diff(array_map('strval', array_keys($value)), ['expr', ...$own]));
        if ($mixed !== []) {
            $errors[] = new ValidationError(
                $at,
                __('expr cannot be mixed with the other keys of the same object', 'nucleo'),
                $mixed,
                [],
                __('keep only expr (and fallback in a bind); remove the other keys', 'nucleo'),
                'expr_mixed_form',
            );

            return;
        }
        $src = ExprScopes::source($value);
        if ($src === null || $src === '') {
            // Stringa vuota o non stringa: la segnala lo schema.
            return;
        }
        array_push($errors, ...Expr::service()->check($src, $scope, $dest, "$at/expr"));
    }

    /**
     * Forma vecchia di bind o when: se il traduttore dà kind ok, si controlla l'espressione tradotta.
     * Gli errori tornano sul percorso della chiave vecchia, con l'espressione come fix.
     * Chiamata solo se le regole vecchie non hanno dato errori; un'eccezione del traduttore salta il controllo.
     *
     * @param list<ValidationError> $errors
     */
    private function checkLegacyTranslation(string $kind, mixed $legacy, Destination $dest, string $oldPath, ScopeContext $scope, array &$errors): void
    {
        try {
            $translated = Expr::service()->translate($kind, $legacy, $scope);
            $src = $translated['expr'] ?? null;
            if (($translated['kind'] ?? null) !== 'ok' || !is_string($src) || $src === '') {
                return;
            }
            $found = Expr::service()->check($src, $scope, $dest, "$oldPath/expr");
        } catch (\Throwable) {
            return;
        }
        foreach ($found as $e) {
            // La forma vecchia resta sul runtime vecchio, che converte ogni scalare in testo: un tipo diverso
            // dalla destinazione (item.index in content.html) non rende invalido un documento che oggi lo è.
            if ($e->code === 'expr_type') {
                continue;
            }
            $errors[] = new ValidationError($oldPath, $e->message, $e->got, $e->allowed, $src, $e->code, $e->span);
        }
    }

    /**
     * Condizione su un campo: source tra quelli di bind (elenco FIELD_SOURCES), field non vuoto e che esiste
     * per la sorgente (FieldCatalog), value dove la condizione lo richiede.
     *
     * @param array<string,mixed> $condition
     * @param list<ValidationError> $errors
     */
    private function checkFieldCondition(array $condition, string $is, string $path, array &$errors): void
    {
        // filled/empty su un parametro di sezione con parts: ogni parte è una coppia source e field.
        if (($is === 'filled' || $is === 'empty') && is_array($condition['parts'] ?? null) && $condition['parts'] !== []) {
            foreach (array_values($condition['parts']) as $i => $part) {
                $this->checkFieldCondition(is_array($part) ? $part : [], $is, "$path/parts/$i", $errors);
            }

            return;
        }
        $source = $condition['source'] ?? null;
        if (!is_string($source) || !in_array($source, self::FIELD_SOURCES, true)) {
            $errors[] = new ValidationError(
                "$path/source",
                sprintf(/* translators: %s: source found, or "missing" when absent */ __('visibility source not allowed: %s', 'nucleo'), is_string($source) ? $source : __('missing', 'nucleo')),
                is_string($source) ? $source : null,
                self::FIELD_SOURCES,
                __('use one of the allowed sources of a visibility condition', 'nucleo'),
            );
        }

        $field = $condition['field'] ?? null;
        if (!is_string($field) || trim($field) === '') {
            $errors[] = new ValidationError(
                "$path/field",
                __('visibility field missing', 'nucleo'),
                is_string($field) ? $field : null,
                [],
                __('add the field key, for example meta:pdf or the key of a repeater', 'nucleo'),
            );
        } elseif (is_string($source) && in_array($source, self::FIELD_SOURCES, true)) {
            $unknown = FieldCatalog::check($source, $field);
            if ($unknown !== null) {
                $errors[] = new ValidationError("$path/field", $unknown, $field, [], __('use a field that exists for the source', 'nucleo'), 'unknown_field');
            }
        }

        $this->checkVia($condition, $path, $errors);

        $value = $condition['value'] ?? null;
        if (in_array($is, ['equals', 'not_equals'], true) && !is_scalar($value)) {
            $errors[] = new ValidationError(
                "$path/value",
                __('visibility value missing or not a scalar', 'nucleo'),
                null,
                [],
                __('add value with a string, number or boolean', 'nucleo'),
            );
        }
        if ($is === 'in' && !(is_array($value) && $value !== [] && array_is_list($value) && array_filter($value, static fn (mixed $v): bool => !is_scalar($v)) === [])) {
            $errors[] = new ValidationError(
                "$path/value",
                __('visibility value missing or not a list with at least one scalar', 'nucleo'),
                is_scalar($value) ? $value : null,
                [],
                __('add value as a list with at least one string, number or boolean', 'nucleo'),
            );
        }
    }

    /**
     * @param list<ValidationError> $errors
     * @return list<ValidationError>
     */
    private function unique(array $errors): array
    {
        $seen = [];
        $out = [];
        foreach ($errors as $e) {
            $key = $e->path . "\0" . $e->message;
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $e;
            }
        }

        return $out;
    }

    /**
     * Schema JSON di una proprietà: si tolgono le parole chiave del manifest che JSON Schema non conosce.
     *
     * @param array<string,mixed> $prop
     * @return array<string,mixed>
     */
    private function propertySchema(array $prop): array
    {
        $schema = array_diff_key($prop, array_flip(['type', 'required', 'translatable', 'default', 'item']));
        $type = $prop['type'] ?? null;
        if (is_string($type)) {
            $schema['type'] = in_array($type, self::JSON_TYPES, true) ? $type : 'string';
        }

        return $schema;
    }
}
