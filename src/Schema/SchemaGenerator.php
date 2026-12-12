<?php

declare(strict_types=1);

namespace Nucleo\Schema;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Manifest;
use Nucleo\Blocks\Registry;
use Nucleo\Css\KeyedParts;
use Nucleo\Css\PropertyMap;

/**
 * Parti di document.schema.json e block.schema.json derivate dal codice (fase 5.1): CustomRules, PropertyMap,
 * RoleStyles, KeyedParts, Behaviors\Markup, Registry e i manifest dei blocchi. Le regole per blocco stanno sotto
 * if/then: JsonSchemaValidator ignora if, quindi DocumentValidator non le rivaluta e i suoi errori non cambiano.
 */
final class SchemaGenerator
{
    /** Tipi JSON Schema veri, come DocumentValidator::JSON_TYPES. */
    private const JSON_TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object'];

    /** Massimo di style.custom: stesso valore di document.schema.json. */
    private const CUSTOM_MAX_ITEMS = 200;

    /** Stati di CustomRules::STATES che oggi stanno in anatomyRole.states di block.schema.json. */
    private const ANATOMY_STATES = [
        'hover', 'focus', 'focus-visible', 'focus-within', 'active', 'visited', 'checked', 'disabled',
        'open', 'expanded', 'opened', 'empty', 'current',
    ];

    /** Sorgente dei manifest dei blocchi, per il "$comment" delle parti che ne derivano. */
    private const BLOCKS_SOURCE = 'blocks/*/block.nucleo.json';

    public function __construct(private readonly Registry $registry)
    {
    }

    /** @return array<string,array<string,mixed>> $defs generate di document.schema.json, nome → schema con "$comment" */
    public function documentDefs(): array
    {
        $defs = StyleSchemas::defs() + $this->styleDefs();
        $defs['blockByType'] = $this->blockByType();
        $defs['rootNode'] = $this->rootNode();
        foreach ($this->registry->all() as $type => $manifest) {
            $defs[self::blockDefName((string) $type)] = $this->blockDef($manifest);
        }

        return $defs;
    }

    /**
     * Definizioni di stile condivise da tutti i blocchi: una sola copia in document.schema.json.
     * @return array<string,array<string,mixed>>
     */
    public function styleDefs(): array
    {
        $source = 'Nucleo\Css\PropertyMap';
        $groups = PropertyMap::keysByGroup();

        $defs = [
            'styleKeys' => [
                '$comment' => self::comment($source),
                'type' => 'object',
                'properties' => self::jsonObject(self::styleRefs(array_keys($groups))),
            ],
        ];
        foreach ($groups as $group => $names) {
            $defs['styleGroup.' . $group] = ['$comment' => self::comment($source), 'enum' => $names];
        }
        $partAnyOf = [];
        foreach (PropertyMap::PART_GROUPS as $group) {
            $partAnyOf[] = ['$ref' => '#/$defs/styleGroup.' . $group];
        }
        $defs['partStyle'] = [
            '$comment' => self::comment($source),
            '$ref' => '#/$defs/styleKeys',
            'propertyNames' => ['anyOf' => $partAnyOf],
        ];

        return $defs;
    }

    /** "$comment" di una $defs generata dalla fonte indicata. */
    public static function comment(string $source): string
    {
        return SchemaFile::MARKER . ' from ' . $source . ': do not edit by hand.';
    }

    /**
     * {"$comment", "allOf": [{"if": tipo uguale al blocco, "then": {"$ref": "#/$defs/block.…"}}, …]} in ordine di nome.
     * @return array<string,mixed>
     */
    public function blockByType(): array
    {
        $allOf = [];
        foreach (array_keys($this->registry->all()) as $type) {
            $allOf[] = [
                'if' => ['properties' => ['type' => ['const' => (string) $type]], 'required' => ['type']],
                'then' => ['$ref' => '#/$defs/' . self::blockDefName((string) $type)],
            ];
        }

        return ['$comment' => self::comment(self::BLOCKS_SOURCE), 'allOf' => $allOf];
    }

    /**
     * Radice: un blocco con parents o ancestor nel manifest non può stare nel root ({"if": tipo tra quelli, "then": false}).
     * @return array<string,mixed>
     */
    public function rootNode(): array
    {
        $types = [];
        foreach ($this->registry->all() as $type => $manifest) {
            if (($manifest->parents !== null && $manifest->parents !== []) || ($manifest->ancestor !== null && $manifest->ancestor !== [])) {
                $types[] = (string) $type;
            }
        }

        $out = ['$comment' => self::comment(self::BLOCKS_SOURCE)];
        if ($types !== []) {
            $out['if'] = ['properties' => ['type' => ['enum' => $types]], 'required' => ['type']];
            $out['then'] = false;
        }

        return $out;
    }

    /** @return array<string,array<string,mixed>> $defs generate di block.schema.json */
    public function blockDefs(): array
    {
        return [
            'styleGroup' => [
                '$comment' => self::comment('nucleo/src/Css/PropertyMap.php'),
                'enum' => array_keys(PropertyMap::keysByGroup()),
            ],
            'anatomyState' => [
                '$comment' => self::comment('nucleo/src/Css/CustomRules.php'),
                'enum' => self::ANATOMY_STATES,
            ],
        ];
    }

    /** Nome della $defs di un blocco: "nc/accordion-item" → "block.nc.accordion-item". */
    public static function blockDefName(string $type): string
    {
        return 'block.' . str_replace('/', '.', $type);
    }

    /**
     * Schema JSON di una proprietà di content o settings del manifest, con la semantica di
     * DocumentValidator::checkValues() e JsonSchemaValidator.
     *
     * @param array<string,mixed> $prop
     * @return array<string,mixed>
     */
    public static function propertySchema(array $prop): array
    {
        // Le parole chiave del manifest che JSON Schema non conosce non entrano nello schema.
        // Una proprietà senza "type" (per esempio where, descritta con anyOf) tiene le altre parole chiave.
        $schema = array_diff_key($prop, array_flip(['type', 'required', 'translatable', 'default', 'item']));
        $type = $prop['type'] ?? null;
        if (is_string($type)) {
            $schema['type'] = in_array($type, self::JSON_TYPES, true) ? $type : 'string';
        }

        return $schema;
    }

    /** Pattern ECMA 262 di una regex PCRE con delimitatori, \A \z \Z e flag D: "/^a\z/D" → "^a$". */
    public static function pattern(string $pcre): string
    {
        $delimiter = $pcre[0] ?? '';
        $end = strrpos($pcre, $delimiter);
        if ($delimiter === '' || $end === false || $end === 0 || trim(substr($pcre, $end + 1), 'Dsu') !== '') {
            throw new \InvalidArgumentException('regex cannot be converted: ' . $pcre); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- solo riga di comando e test.
        }
        $body = substr($pcre, 1, $end - 1);

        return strtr($body, ['\\A' => '^', '\\z' => '$', '\\Z' => '$']);
    }

    /**
     * Schema della $defs di un blocco: content, settings, style (chiavi, parts, roles, custom), bind, children.
     * @return array<string,mixed>
     */
    public function blockDef(Manifest $m): array
    {
        $short = str_contains($m->name, '/') ? substr($m->name, strpos($m->name, '/') + 1) : $m->name;

        $content = ['type' => 'object', 'properties' => self::jsonObject(self::propertyMap($m->content)), 'additionalProperties' => false];
        $settings = [
            'type' => 'object',
            'properties' => self::jsonObject(self::propertyMap($m->settings) + ['icons' => $this->iconsSchema($m)] + DocumentValidator::COMMON_SETTINGS),
            'additionalProperties' => false,
        ];

        $groups = is_array($m->supports['style'] ?? null) ? array_values($m->supports['style']) : [];
        $roles = $this->registry->roleSelectors()[$m->name] ?? [];
        $styleNames = [['enum' => ['parts', 'roles', 'custom']]];
        foreach ($groups as $group) {
            $styleNames[] = ['$ref' => '#/$defs/styleGroup.' . $group];
        }
        $style = [
            '$ref' => '#/$defs/styleKeys',
            'properties' => [
                'parts' => self::keyedObject($m->parts, ['$ref' => '#/$defs/partStyle']),
                'roles' => self::keyedObject($roles, ['$ref' => '#/$defs/roleStyle']),
                'custom' => ['type' => 'array', 'maxItems' => self::CUSTOM_MAX_ITEMS, 'items' => ['$ref' => '#/$defs/customRule']],
            ],
            'propertyNames' => ['anyOf' => $styleNames],
        ];

        $keys = DocumentValidator::bindKeys($m);
        $bindNames = $keys === [] ? ['maxProperties' => 0] : ['propertyNames' => ['enum' => $keys]];
        $bind = ['allOf' => [['$ref' => '#/$defs/bind'], $bindNames]];

        // Campo richiesto: presente nella sezione oppure legato in bind, come checkValues.
        $allOf = [];
        foreach (['content' => $m->content, 'settings' => $m->settings] as $section => $props) {
            foreach ($props as $name => $prop) {
                if (is_array($prop) && ($prop['required'] ?? false) === true) {
                    $allOf[] = ['anyOf' => [
                        ['required' => [$section], 'properties' => [$section => ['required' => [(string) $name]]]],
                        ['required' => ['bind'], 'properties' => ['bind' => ['required' => [$section . '.' . $name]]]],
                    ]];
                }
            }
        }

        $def = [
            '$comment' => self::comment('blocks/' . $short . '/block.nucleo.json'),
            'type' => 'object',
            'properties' => [
                'content' => $content,
                'settings' => $settings,
                'style' => $style,
                'bind' => $bind,
                'children' => $this->childrenSchema($m),
            ],
        ];
        if ($allOf !== []) {
            $def['allOf'] = $allOf;
        }

        return $def;
    }

    /**
     * Figli come checkChildTypes: tipi del manifest, tolti quelli che hanno parents senza questo blocco (checkParent).
     * @return array<string,mixed>
     */
    private function childrenSchema(Manifest $m): array
    {
        if ($m->children === false) {
            return ['maxItems' => 0];
        }
        if (!is_array($m->children)) {
            return ['type' => 'array'];
        }

        $manifests = $this->registry->all();
        $allowed = [];
        foreach ($m->children as $type) {
            $type = (string) $type;
            $child = $manifests[$type] ?? null;
            if ($child !== null && $child->parents !== null && !in_array($m->name, $child->parents, true)) {
                continue;
            }
            $allowed[] = $type;
        }

        if ($allowed === []) {
            return ['maxItems' => 0];
        }

        return [
            'type' => 'array',
            'items' => ['type' => 'object', 'required' => ['type'], 'properties' => ['type' => ['enum' => $allowed]]],
        ];
    }

    /**
     * settings.icons (sovrascrive quello generico di COMMON_SETTINGS): un campo per ruolo con slot icona (IconSlot);
     * senza slot nessuna chiave.
     * @return array<string,mixed>
     */
    private function iconsSchema(Manifest $m): array
    {
        if ($m->icons === []) {
            return ['type' => 'object', 'maxProperties' => 0];
        }

        $roles = [];
        foreach ($m->icons as $role => $slot) {
            $props = ['name' => ['type' => 'string']];
            if ($slot['positions'] !== []) {
                $props['position'] = ['enum' => $slot['positions']];
            }
            if ($slot['only']) {
                $props['only'] = ['type' => 'boolean'];
            }
            $roles[(string) $role] = ['type' => 'object', 'additionalProperties' => false, 'properties' => $props];
        }

        return ['type' => 'object', 'additionalProperties' => false, 'properties' => $roles];
    }

    /**
     * Proprietà del manifest (content o settings) → schema di ciascuna.
     * @param array<mixed> $decl
     * @return array<string,array<string,mixed>|\stdClass>
     */
    private static function propertyMap(array $decl): array
    {
        $out = [];
        foreach ($decl as $name => $prop) {
            if (is_array($prop)) {
                // Uno schema vuoto resta un oggetto JSON: [] non è uno schema valido.
                $out[(string) $name] = self::jsonObject(self::propertySchema($prop));
            }
        }

        return $out;
    }

    /**
     * Chiavi di stile dei gruppi dati → riferimento a $defs.styleKey.<chiave>.
     * @param list<string> $groups
     * @return array<string,array<string,string>>
     */
    private static function styleRefs(array $groups): array
    {
        $keys = PropertyMap::keysByGroup();
        $refs = [];
        foreach ($groups as $group) {
            foreach ($keys[$group] ?? [] as $key) {
                $refs[$key] = ['$ref' => '#/$defs/styleKey.' . $key];
            }
        }

        return $refs;
    }

    /**
     * Oggetto con i nomi dichiarati; un nome "nome:*" è un modello e vale per ogni chiave di KeyedParts::KEY_PATTERN.
     * @param array<mixed> $names solo le chiavi contano
     * @param array<string,mixed> $value schema di ogni valore
     * @return array<string,mixed>
     */
    private static function keyedObject(array $names, array $value): array
    {
        $properties = [];
        $patterns = [];
        $key = substr(self::pattern(KeyedParts::KEY_PATTERN), 1, -1);
        foreach (array_keys($names) as $name) {
            $name = (string) $name;
            if (str_ends_with($name, ':*')) {
                $patterns['^' . substr($name, 0, -1) . $key . '$'] = $value;
            } else {
                $properties[$name] = $value;
            }
        }

        $out = ['type' => 'object', 'properties' => self::jsonObject($properties)];
        if ($patterns !== []) {
            $out['patternProperties'] = $patterns;
        }
        $out['additionalProperties'] = false;

        return $out;
    }

    /**
     * Un oggetto JSON anche quando è vuoto: un array vuoto si codificherebbe come lista.
     * @param array<string,mixed> $map
     * @return array<string,mixed>|\stdClass
     */
    private static function jsonObject(array $map): array|\stdClass
    {
        return $map === [] ? new \stdClass() : $map;
    }
}
