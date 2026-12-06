<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Content\ModelRepository;
use Nucleo\Schema\ValidationError;

/**
 * settings.group di nc/collection e nc/query: risultati raggruppati per valore di un campo
 * (docs/21-gruppi-e-citazioni.md).
 */
final class GroupSpec
{
    public const KINDS = ['field', 'tax'];
    public const FIELD_TYPES = ['relation', 'select', 'boolean'];
    public const ORDERBY = ['natural', 'count'];
    public const TAGS = ['h2', 'h3', 'h4', 'h5', 'h6'];
    public const MAX_GROUPS = 50;
    public const DEFAULT_GROUPS = 10;

    private const KEYS = ['by', 'orderby', 'order', 'groups', 'limit', 'missing', 'tag', 'link', 'counts'];

    /**
     * @param 'field'|'tax' $kind
     * @param string $key chiave del campo del modello (meta key) o nome della tassonomia
     * @param string $fieldType relation, select o boolean; '' per tax
     * @param 'natural'|'count' $orderby
     * @param 'asc'|'desc' $order
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $key,
        public readonly string $fieldType,
        public readonly string $orderby,
        public readonly string $order,
        public readonly int $groups,
        public readonly int $limit,
        public readonly bool $missing,
        public readonly string $tag,
        public readonly bool $link,
        public readonly bool $counts,
    ) {
    }

    /**
     * Normalizza settings.group al salvataggio: valori fuori dominio tornano al default; null se group manca,
     * non è un oggetto o by non è valido per il tipo.
     *
     * @param int $perPage settings.perPage, default di limit
     * @param int $maxLimit 48 in nc/collection, 24 in nc/query
     */
    public static function fromSettings(mixed $raw, string $postType, int $perPage, int $maxLimit): ?self
    {
        if (!is_array($raw)) {
            return null;
        }
        $target = self::target($raw['by'] ?? null, $postType);
        if ($target === null) {
            return null;
        }
        $orderby = self::pick($raw['orderby'] ?? null, self::ORDERBY, 'natural');

        return new self(
            kind: $target['kind'],
            key: $target['key'],
            fieldType: $target['fieldType'],
            orderby: $orderby,
            order: self::pick($raw['order'] ?? null, ['asc', 'desc'], $orderby === 'count' ? 'desc' : 'asc'),
            groups: self::intIn($raw['groups'] ?? null, 1, self::MAX_GROUPS, self::DEFAULT_GROUPS),
            limit: self::intIn($raw['limit'] ?? null, 1, $maxLimit, min($perPage, $maxLimit)),
            missing: self::flag($raw['missing'] ?? null, true),
            tag: self::pick($raw['tag'] ?? null, self::TAGS, 'h3'),
            link: self::flag($raw['link'] ?? null, false),
            counts: self::flag($raw['counts'] ?? null, true),
        );
    }

    /** @param array<string,mixed> $data output di toArray(); null se malformato */
    public static function fromArray(array $data): ?self
    {
        foreach (['by', 'kind', 'key', 'fieldType', 'orderby', 'order', 'tag'] as $name) {
            if (!is_string($data[$name] ?? null)) {
                return null;
            }
        }
        foreach (['groups', 'limit'] as $name) {
            if (!is_int($data[$name] ?? null)) {
                return null;
            }
        }
        foreach (['missing', 'link', 'counts'] as $name) {
            if (!is_bool($data[$name] ?? null)) {
                return null;
            }
        }
        $kind = $data['kind'];
        if (!in_array($kind, self::KINDS, true) || $data['key'] === '') {
            return null;
        }
        if ($data['by'] !== ($kind === 'field' ? 'field:' : 'tax:') . $data['key']) {
            return null;
        }
        if ($kind === 'field' ? !in_array($data['fieldType'], self::FIELD_TYPES, true) : $data['fieldType'] !== '') {
            return null;
        }
        if (
            !in_array($data['orderby'], self::ORDERBY, true)
            || !in_array($data['order'], ['asc', 'desc'], true)
            || !in_array($data['tag'], self::TAGS, true)
            || !self::validInt($data['groups'], 1, self::MAX_GROUPS)
            || $data['limit'] < 1
        ) {
            return null;
        }

        return new self(
            kind: $kind,
            key: $data['key'],
            fieldType: $data['fieldType'],
            orderby: $data['orderby'],
            order: $data['order'],
            groups: $data['groups'],
            limit: $data['limit'],
            missing: $data['missing'],
            tag: $data['tag'],
            link: $data['link'],
            counts: $data['counts'],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'by' => ($this->kind === 'field' ? 'field:' : 'tax:') . $this->key,
            'kind' => $this->kind,
            'key' => $this->key,
            'fieldType' => $this->fieldType,
            'orderby' => $this->orderby,
            'order' => $this->order,
            'groups' => $this->groups,
            'limit' => $this->limit,
            'missing' => $this->missing,
            'tag' => $this->tag,
            'link' => $this->link,
            'counts' => $this->counts,
        ];
    }

    /**
     * Errori di settings.group (codici invalid_group, unknown_field, unknown_taxonomy). $raw null: nessun errore.
     * group_not_allowed lo controlla il blocco.
     *
     * @return list<ValidationError>
     */
    public static function errors(mixed $raw, string $postType, int $maxLimit, string $path): array
    {
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw)) {
            return [new ValidationError(
                $path,
                __('group must be an object', 'nucleo'),
                $raw,
                [],
                __('use {"by": "field:<key>"} or {"by": "tax:<taxonomy>"}', 'nucleo'),
                'invalid_group',
            )];
        }

        $errors = [];
        foreach (array_keys($raw) as $name) {
            if (!in_array((string) $name, self::KEYS, true)) {
                $errors[] = new ValidationError(
                    "$path/$name",
                    sprintf(/* translators: %s: key name */ __('unknown group key: %s', 'nucleo'), (string) $name),
                    (string) $name,
                    self::KEYS,
                    null,
                    'invalid_group',
                );
            }
        }

        $by = $raw['by'] ?? null;
        if (!is_string($by) || !(str_starts_with($by, 'field:') || str_starts_with($by, 'tax:'))) {
            $errors[] = new ValidationError(
                "$path/by",
                __('by must be field:<key> or tax:<taxonomy>', 'nucleo'),
                $by,
                [],
                null,
                'invalid_group',
            );
        } elseif (str_starts_with($by, 'field:')) {
            $key = substr($by, 6);
            $fields = self::groupableFields($postType);
            if ($key === '' || !isset($fields[$key])) {
                $errors[] = new ValidationError(
                    "$path/by",
                    __('by must name a relation, select or boolean field of the type', 'nucleo'),
                    $by,
                    array_map(static fn ($k): string => "field:$k", array_keys($fields)),
                    __('choose one of the allowed values', 'nucleo'),
                    'unknown_field',
                );
            }
        } elseif (!in_array(substr($by, 4), self::taxonomies($postType), true)) {
            $errors[] = new ValidationError(
                "$path/by",
                __('taxonomy is not registered for the type or is not public', 'nucleo'),
                $by,
                array_map(static fn (string $t): string => "tax:$t", self::taxonomies($postType)),
                __('choose one of the allowed values', 'nucleo'),
                'unknown_taxonomy',
            );
        }

        foreach (['orderby' => self::ORDERBY, 'order' => ['asc', 'desc'], 'tag' => self::TAGS] as $name => $domain) {
            if (array_key_exists($name, $raw) && !in_array($raw[$name], $domain, true)) {
                $errors[] = new ValidationError(
                    "$path/$name",
                    sprintf(/* translators: %s: key name */ __('%s has a value not allowed', 'nucleo'), $name),
                    $raw[$name],
                    $domain,
                    null,
                    'invalid_group',
                );
            }
        }
        if (array_key_exists('groups', $raw) && !self::validInt($raw['groups'], 1, self::MAX_GROUPS)) {
            $errors[] = new ValidationError(
                "$path/groups",
                sprintf(/* translators: %d: maximum number of groups */ __('groups must be an integer from 1 to %d', 'nucleo'), self::MAX_GROUPS),
                $raw['groups'],
                [],
                null,
                'invalid_group',
            );
        }
        if (array_key_exists('limit', $raw) && !self::validInt($raw['limit'], 1, $maxLimit)) {
            $errors[] = new ValidationError(
                "$path/limit",
                sprintf(/* translators: %d: maximum cards per group */ __('limit must be an integer from 1 to %d', 'nucleo'), $maxLimit),
                $raw['limit'],
                [],
                null,
                'invalid_group',
            );
        }
        foreach (['missing', 'link', 'counts'] as $name) {
            if (array_key_exists($name, $raw) && !is_bool($raw[$name])) {
                $errors[] = new ValidationError(
                    "$path/$name",
                    sprintf(/* translators: %s: key name */ __('%s must be true or false', 'nucleo'), $name),
                    $raw[$name],
                    [true, false],
                    null,
                    'invalid_group',
                );
            }
        }

        return $errors;
    }

    /**
     * Campi di primo livello del tipo che possono formare i gruppi: chiave => fieldType.
     *
     * @return array<string,string>
     */
    private static function groupableFields(string $postType): array
    {
        $fields = [];
        foreach (ModelRepository::model()['fieldGroups'] as $group) {
            if (($group['location']['postType'] ?? null) !== $postType) {
                continue;
            }
            foreach ($group['fields'] ?? [] as $field) {
                $type = $field['type'] ?? null;
                if (is_string($field['key'] ?? null) && is_string($type) && in_array($type, self::FIELD_TYPES, true)) {
                    $fields[$field['key']] = $type;
                }
            }
        }

        return $fields;
    }

    /**
     * Tassonomie ammesse come gruppo: collegate al tipo e pubbliche.
     *
     * @return list<string>
     */
    private static function taxonomies(string $postType): array
    {
        return array_values(array_filter(
            get_object_taxonomies($postType),
            static fn (string $taxonomy): bool => CollectionQuery::taxonomyAllowed($taxonomy),
        ));
    }

    /** @return array{kind:'field'|'tax',key:string,fieldType:string}|null */
    private static function target(mixed $by, string $postType): ?array
    {
        if (!is_string($by)) {
            return null;
        }
        if (str_starts_with($by, 'field:')) {
            $key = substr($by, 6);
            $fields = self::groupableFields($postType);
            if ($key === '' || !isset($fields[$key])) {
                return null;
            }

            return ['kind' => 'field', 'key' => $key, 'fieldType' => $fields[$key]];
        }
        if (str_starts_with($by, 'tax:')) {
            $taxonomy = substr($by, 4);
            if (!in_array($taxonomy, self::taxonomies($postType), true)) {
                return null;
            }

            return ['kind' => 'tax', 'key' => $taxonomy, 'fieldType' => ''];
        }

        return null;
    }

    /**
     * @template T of string
     * @param list<T> $domain
     * @param T $default
     * @return T
     */
    private static function pick(mixed $value, array $domain, string $default): string
    {
        return is_string($value) && in_array($value, $domain, true) ? $value : $default;
    }

    private static function intIn(mixed $value, int $min, int $max, int $default): int
    {
        return self::validInt($value, $min, $max) ? (int) $value : $default;
    }

    private static function validInt(mixed $value, int $min, int $max): bool
    {
        return is_int($value) && $value >= $min && $value <= $max;
    }

    private static function flag(mixed $value, bool $default): bool
    {
        return is_bool($value) ? $value : $default;
    }
}
