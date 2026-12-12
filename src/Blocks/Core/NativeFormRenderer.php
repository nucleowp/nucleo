<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;
use Nucleo\Blocks\NodeValidator;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Content\ModelRepository;
use Nucleo\Extend\Components;
use Nucleo\Forms\FieldCondition;
use Nucleo\Forms\FormConfig;
use Nucleo\Forms\FormPiecesValidator;
use Nucleo\Forms\FormExpr;
use Nucleo\Forms\UserActionRules;
use Nucleo\Forms\UserActions;
use Nucleo\Schema\ValidationError;

/**
 * nc/native-form (docs/15-dati-dinamici.md, livello 3). Al salvataggio compila configurazione ed etichette;
 * lo slot nc/native-form scrive nonce, contesto ed esito a ogni richiesta.
 */
final class NativeFormRenderer implements Renderer, NodeValidator
{
    private const TYPE = 'nc/native-form';
    private const SUCCESS = 'nc/form-success';
    private const PART = 'nc/form-part';
    private const OPTION_TYPES = ['select', 'radio', 'checkboxes'];
    private const STATUSES = ['draft', 'pending'];
    private const PLACEHOLDER = '/\{field:([^}]*)\}/';
    /** Ancora (settings.anchor e groupAnchor) come id HTML: minuscole, cifre e trattini. */
    private const ANCHOR = '/^[a-z][a-z0-9-]{0,63}$/D';

    public function render(Node $node, RenderContext $ctx): string
    {
        $config = FormConfig::fromNode($node->id, self::liftPieceIcons($node, self::compiledConditions($node->settings)), $node->content);

        $classes = preg_split('/\s+/', trim($ctx->classes($node))) ?: [];
        $class = implode(' ', array_values(array_filter(
            $classes,
            static fn (string $c): bool => $c !== '' && $c !== 'nc-native-form',
        )));

        // Figlio nc/form-success: il messaggio di esito che lo slot mostra dopo l'invio riuscito.
        // Figli nc/form-part: contenuto del modulo prima dei campi (start) o dopo i pulsanti (end), nell'ordine.
        $successNode = null;
        $parts = ['start' => '', 'end' => ''];
        foreach ($node->children as $child) {
            if ($child->type === self::SUCCESS && $successNode === null) {
                $successNode = $child;
            } elseif ($child->type === self::PART) {
                $place = ($child->settings['place'] ?? 'start') === 'end' ? 'end' : 'start';
                $classes = trim('nc-native-form__part ' . $ctx->classes($child));
                $parts[$place] .= '<div class="' . esc_attr($classes) . '">' . $ctx->renderChildren($child) . '</div>';
            }
        }

        // Modulo senza pezzi: i passi e i pulsanti generati entrano nel modello; con i pezzi resta com'è.
        $expanded = \Nucleo\Forms\FormPresetExpander::expand($node);

        $data = [
            'node' => $node->id,
            'config' => $config->toArray(),
            'class' => $class,
            'success' => $successNode === null ? '' : $ctx->renderChildren($successNode),
            'successClass' => $successNode === null ? '' : $ctx->classes($successNode),
            'partsStart' => $parts['start'],
            'partsEnd' => $parts['end'],
            'layout' => $ctx->renderChildren($expanded),
        ];

        return $ctx->slot(self::TYPE, $data, '');
    }

    /**
     * Icone dei pezzi portate nelle impostazioni del modulo, prima di FormConfig (@pieces): settings.icons.submit/next/back
     * di nc/form-actions sovrascrivono i pulsanti del modulo; settings.icons.control di nc/form-field sovrascrive fields[].icon
     * del campo con lo stesso nome del pezzo. Il pezzo cambia solo il suo valore: gli altri campi restano come sono.
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private static function liftPieceIcons(Node $node, array $settings): array
    {
        $controls = [];
        $pieces = $node->children;
        for ($i = 0; $i < count($pieces); $i++) {
            $piece = $pieces[$i];
            if ($piece->type === \Nucleo\Forms\FormPieces::ACTIONS) {
                foreach (['submit', 'next', 'back'] as $role) {
                    $own = \Nucleo\Blocks\IconSlot::own($piece->settings, $role);
                    if ($own !== []) {
                        $settings['icons'][$role] = array_merge(\Nucleo\Blocks\IconSlot::own($settings, $role), $own);
                    }
                }
            }
            if ($piece->type === \Nucleo\Forms\FormPieces::FIELD) {
                $control = \Nucleo\Blocks\IconSlot::own($piece->settings, 'control');
                if (isset($control['name']) && is_string($piece->settings['name'] ?? null)) {
                    $controls[$piece->settings['name']] = $control['name'];
                }
            }
            array_push($pieces, ...$piece->children);
        }
        if ($controls !== [] && is_array($settings['fields'] ?? null)) {
            foreach ($settings['fields'] as $i => $field) {
                if (is_array($field) && isset($controls[$field['name'] ?? ''])) {
                    $settings['fields'][$i]['icon'] = $controls[$field['name']];
                }
            }
        }

        return $settings;
    }

    public function validateNode(array $node, string $path): array
    {
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $steps = self::items($settings['steps'] ?? null);
        $actions = self::items($settings['actions'] ?? null);
        $errors = [];
        if (array_key_exists('anchor', $settings) && !self::isAnchor($settings['anchor'])) {
            $errors[] = $this->error(
                "$path/settings/anchor",
                __('anchor not valid', 'nucleo'),
                $settings['anchor'],
                __('use lowercase letters, digits and hyphens, starting with a letter', 'nucleo'),
                'bad_anchor',
            );
        }
        foreach (['submitIcon', 'nextIcon', 'backIcon', 'errorIcon', 'selectIcon'] as $key) {
            if (array_key_exists($key, $settings) && !self::isIconName($settings[$key])) {
                $errors[] = $this->error(
                    "$path/settings/$key",
                    __('icon not valid', 'nucleo'),
                    $settings[$key],
                    __('use the name of an icon: lowercase letters, digits and hyphens', 'nucleo'),
                    'bad_icon',
                );
            }
        }

        /** nome campo => tipo, dei campi già letti */
        $types = [];
        /** nome campo => passo, dei campi già letti */
        $fieldSteps = [];
        /** condizioni `when` valide da verificare dopo aver letto tutti i campi: [percorso, nome campo, condizione] */
        $conditions = [];
        foreach (self::items($settings['fields'] ?? null) as $i => $field) {
            if (!is_array($field)) {
                continue;
            }
            $base = "$path/settings/fields/$i";
            $name = $field['name'] ?? null;
            $type = $field['type'] ?? null;
            if (is_string($name) && isset($types[$name])) {
                $errors[] = $this->error(
                    "$base/name",
                    __('field name repeated', 'nucleo'),
                    $name,
                    __('use a unique name for each field', 'nucleo'),
                    'duplicate_field',
                );
            } elseif (is_string($name)) {
                $types[$name] = is_string($type) ? $type : '';
                $fieldSteps[$name] = is_int($field['step'] ?? null) ? $field['step'] : 0;
            }
            if (in_array($type, self::OPTION_TYPES, true) && self::items($field['options'] ?? null) === []) {
                $errors[] = $this->error(
                    "$base/options",
                    __('select, radio and checkboxes fields need options', 'nucleo'),
                    $field['options'] ?? null,
                    __('add at least one option with value and label', 'nucleo'),
                    'bad_options',
                );
            }
            if (($field['icon'] ?? '') !== '' && !self::isIconName($field['icon'])) {
                $errors[] = $this->error(
                    "$base/icon",
                    __('icon not valid', 'nucleo'),
                    $field['icon'],
                    __('use the name of an icon: lowercase letters, digits and hyphens', 'nucleo'),
                    'bad_icon',
                );
            }
            if (
                ($field['display'] ?? '') !== ''
                && !(in_array($type, ['radio', 'checkboxes'], true) && $field['display'] === 'segmented')
            ) {
                $errors[] = $this->error(
                    "$base/display",
                    __('display not allowed on this field', 'nucleo'),
                    $field['display'],
                    __('use segmented on radio or checkboxes fields', 'nucleo'),
                    'bad_display',
                );
            }
            $step = $field['step'] ?? 0;
            if (is_int($step) && (count($steps) === 0 ? $step > 0 : $step >= count($steps))) {
                $errors[] = $this->error(
                    "$base/step",
                    __('step not in the form steps', 'nucleo'),
                    $step,
                    __('use a step index below the number of steps, or 0 without steps', 'nucleo'),
                    'bad_step',
                );
            }
            if (is_array($field['when'] ?? null) && array_key_exists('expr', $field['when'])) {
                // Forma expr: tipi, radici (form e var o dati della pagina) e sottoinsieme del browser.
                $errors = [...$errors, ...FormExpr::validate($field['when'], is_string($name) ? $name : '', self::items($settings['fields'] ?? null), "$base/when")];
            } elseif (($field['when'] ?? null) !== null) {
                // ast, client e max li scrive solo il compilatore: in una condizione del documento non valgono.
                $when = is_array($field['when']) && array_intersect(['ast', 'client', 'max'], array_keys($field['when'])) === []
                    ? FieldCondition::normalize($field['when'])
                    : null;
                if ($when === null) {
                    $errors[] = $this->invalidWhen("$base/when", $name);
                } elseif (is_string($name)) {
                    $conditions[] = ["$base/when", $name, $when];
                }
            }
            if (array_key_exists('groupAnchor', $field) && !self::isAnchor($field['groupAnchor'])) {
                $errors[] = $this->error(
                    "$base/groupAnchor",
                    __('anchor not valid', 'nucleo'),
                    $field['groupAnchor'],
                    __('use lowercase letters, digits and hyphens, starting with a letter', 'nucleo'),
                    'bad_anchor',
                );
            }
        }

        // Il campo citato deve esistere nel modulo (o essere post:) e non può essere il campo stesso.
        foreach ($conditions as [$at, $name, $when]) {
            if (!FieldCondition::onPost($when) && ($when['field'] === $name || !isset($types[$when['field']]))) {
                $errors[] = $this->invalidWhen($at, $name);
            }
        }

        /** campi verificati da un'azione otp valida: prima azione, campo email dichiarato */
        $verified = [];
        $first = $actions[0] ?? null;
        if (
            is_array($first) && ($first['type'] ?? null) === 'otp' && is_string($first['field'] ?? null)
            && ($types[$first['field']] ?? null) === 'email'
        ) {
            $verified[$first['field']] = true;
        }

        $userActions = 0;
        foreach ($actions as $i => $action) {
            if (!is_array($action)) {
                continue;
            }
            $base = "$path/settings/actions/$i";
            $type = $action['type'] ?? null;
            if (is_string($type) && in_array($type, UserActions::TYPES, true)) {
                // Un modulo cambia al massimo un utente, in un modo solo.
                if (++$userActions > 1) {
                    $errors[] = $this->error(
                        "$base/type",
                        __('only one user action per form', 'nucleo'),
                        $type,
                        __('use a separate form for each user action', 'nucleo'),
                        'user_action_repeated',
                    );
                }
                $errors = [...$errors, ...UserActionRules::validate($action, $base, $types, $settings)];
                foreach (self::pairs($action['fields'] ?? null) as [$key, $value]) {
                    foreach (self::placeholders($value) as $name) {
                        if (!isset($types[$name])) {
                            $errors[] = $this->unknownField("$base/fields/$key", $name);
                        }
                    }
                }
                continue;
            }
            /** @var list<array{string,mixed}> $texts percorso e testo da cercare con {field:x} */
            $texts = [];

            if ($type === 'otp') {
                if ($i !== 0) {
                    $errors[] = $this->error(
                        "$base/type",
                        __('the otp action must be the first action', 'nucleo'),
                        $i,
                        __('move the otp action to the first position', 'nucleo'),
                        'otp_first',
                    );
                }
                $field = $action['field'] ?? null;
                if (!is_string($field) || !isset($types[$field])) {
                    $errors[] = $this->unknownField("$base/field", $field);
                } elseif ($types[$field] !== 'email') {
                    $errors[] = $this->error(
                        "$base/field",
                        __('the otp field must be an email field', 'nucleo'),
                        $field,
                        __('use a field of type email', 'nucleo'),
                        'otp_first',
                    );
                }
                // Passo "step": il codice si verifica uscendo da quel passo; serve almeno un passo dopo, e il campo email non va dopo.
                if (array_key_exists('step', $action) && $action['step'] !== null) {
                    $otpStep = $action['step'];
                    $fieldStep = is_string($field) ? ($fieldSteps[$field] ?? 0) : 0;
                    if (!is_int($otpStep) || $otpStep < 0 || $otpStep > count($steps) - 2 || $fieldStep > $otpStep) {
                        $errors[] = $this->error(
                            "$base/step",
                            __('otp step does not match the form steps', 'nucleo'),
                            $otpStep,
                            __('use a step before the last one, not before the step of the email field', 'nucleo'),
                            'otp_step',
                        );
                    }
                }
                $texts = [["$base/subject", $action['subject'] ?? null], ["$base/body", $action['body'] ?? null]];
            } elseif ($type === 'save') {
                // Nessun parametro da controllare.
            } elseif ($type === 'email') {
                foreach (['to', 'replyTo'] as $key) {
                    $target = $action[$key] ?? null;
                    if (is_string($target) && str_starts_with($target, 'field:') && !isset($types[substr($target, 6)])) {
                        $errors[] = $this->unknownField("$base/$key", $target);
                    } elseif ($key === 'to' && is_string($target) && str_starts_with($target, 'field:') && !isset($verified[substr($target, 6)])) {
                        // Un invio a un indirizzo non confermato dall'utente: serve un'azione otp sullo stesso campo.
                        $errors[] = $this->error(
                            "$base/to",
                            __('recipient field not verified', 'nucleo'),
                            $target,
                            __('add an otp action on the same email field', 'nucleo'),
                            'unverified_recipient',
                        );
                    }
                }
                $texts = [["$base/subject", $action['subject'] ?? null], ["$base/body", $action['body'] ?? null]];
            } elseif ($type === 'create-post') {
                if (!in_array($action['postType'] ?? null, self::modelPostTypes(), true)) {
                    $errors[] = $this->error(
                        "$base/postType",
                        __('post type not in the model', 'nucleo'),
                        $action['postType'] ?? null,
                        __('use a post type of the model', 'nucleo'),
                        'unknown_post_type',
                    );
                }
                if (!in_array($action['status'] ?? null, self::STATUSES, true)) {
                    $errors[] = $this->error(
                        "$base/status",
                        __('status not allowed for create-post', 'nucleo'),
                        $action['status'] ?? null,
                        __('use draft or pending', 'nucleo'),
                        'bad_status',
                    );
                }
                $texts = [["$base/title", $action['title'] ?? null]];
                foreach (self::pairs($action['fields'] ?? null) as [$key, $value]) {
                    $texts[] = ["$base/fields/$key", $value];
                }
            } elseif ($type === 'webhook') {
                $url = $action['url'] ?? null;
                if (!is_string($url) || !str_starts_with(strtolower($url), 'https://')) {
                    $errors[] = $this->error(
                        "$base/url",
                        __('webhook url must use https', 'nucleo'),
                        $url,
                        __('use an https address', 'nucleo'),
                        'unsafe_url',
                    );
                }
            } elseif ($type === 'component') {
                $name = is_string($action['name'] ?? null) ? $action['name'] : '';
                if (Components::instance()->action($name) === null) {
                    $errors[] = $this->error(
                        "$base/name",
                        __('the component action is not registered', 'nucleo'),
                        $action['name'] ?? null,
                        __('use a component action registered by a plugin', 'nucleo'),
                        'unknown_component',
                    );
                }
                foreach (self::pairs($action['input'] ?? null) as [$key, $value]) {
                    $texts[] = ["$base/input/$key", $value];
                }
            }

            foreach ($texts as [$at, $text]) {
                foreach (self::placeholders($text) as $name) {
                    if (!isset($types[$name])) {
                        $errors[] = $this->unknownField($at, $name);
                    }
                }
            }
        }

        // Pezzi per composizione (nc/form-field, nc/form-step, nc/form-actions) tra i discendenti.
        return [...$errors, ...FormPiecesValidator::errors($node, $path)];
    }

    /**
     * Impostazioni con le condizioni dei campi compilate: la forma expr e la forma vecchia tradotta diventano
     * {expr, ast, client, max}; una forma vecchia senza traduzione resta com'è e segue il percorso di oggi.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private static function compiledConditions(array $settings): array
    {
        if (!is_array($settings['fields'] ?? null)) {
            return $settings;
        }
        $fields = self::items($settings['fields']);
        foreach ($fields as $i => $field) {
            if (!is_array($field) || ($field['when'] ?? null) === null) {
                continue;
            }
            $compiled = FormExpr::compile($field['when'], is_string($field['name'] ?? null) ? $field['name'] : '', $fields);
            // Senza traduzione resta la forma vecchia, con le sole chiavi field, is e value: un ast scritto dall'autore
            // non arriva mai al valutatore senza il controllo dei tipi e delle radici.
            $field['when'] = $compiled ?? FieldCondition::normalize($field['when']);
            if ($field['when'] === null) {
                unset($field['when']);
            }
            $fields[$i] = $field;
        }
        $settings['fields'] = $fields;

        return $settings;
    }

    private function invalidWhen(string $path, mixed $name): ValidationError
    {
        return $this->error(
            $path,
            __('invalid condition on the field', 'nucleo'),
            $name,
            __('use a field of the form or post: for the page content, with a known operator', 'nucleo'),
            'invalid_when',
        );
    }

    private function unknownField(string $path, mixed $value): ValidationError
    {
        return $this->error(
            $path,
            __('field not declared in the form', 'nucleo'),
            $value,
            __('use the name of a field of the form', 'nucleo'),
            'unknown_field',
        );
    }

    private function error(string $path, string $message, mixed $value, string $hint, string $code): ValidationError
    {
        return new ValidationError($path, $message, $value, [], $hint, $code);
    }

    /**
     * Tipi di contenuto del modello, come slug.
     * @return list<string>
     */
    private static function modelPostTypes(): array
    {
        $slugs = [];
        foreach (self::items(ModelRepository::model()['postTypes'] ?? null) as $entry) {
            $slug = is_string($entry) ? $entry : (is_array($entry) ? ($entry['slug'] ?? null) : null);
            if (is_string($slug)) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    /** Ancora valida se è una stringa che rispetta ANCHOR. */
    private static function isAnchor(mixed $value): bool
    {
        return is_string($value) && preg_match(self::ANCHOR, $value) === 1;
    }

    /** Nome di icona valido se è una stringa di lettere minuscole, cifre e trattini (come nc/icon). */
    private static function isIconName(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-z0-9-]{1,40}$/D', $value) === 1;
    }

    /**
     * Nomi dei segnaposto {field:x} nel testo.
     * @return list<string>
     */
    private static function placeholders(mixed $text): array
    {
        if (!is_string($text) || preg_match_all(self::PLACEHOLDER, $text, $matches) === false) {
            return [];
        }

        // {field:x.value} cita il campo x: il suffisso chiede il valore salvato al posto dell'etichetta dell'opzione.
        return array_map(static fn (string $name): string => str_ends_with($name, '.value') ? substr($name, 0, -6) : $name, $matches[1]);
    }

    /**
     * Coppie chiave => valore di una mappa, o nessuna se non è una mappa.
     * @return list<array{string,mixed}>
     */
    private static function pairs(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $pairs = [];
        foreach ($value as $key => $item) {
            $pairs[] = [(string) $key, $item];
        }

        return $pairs;
    }

    /** @return list<mixed> */
    private static function items(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }
}
