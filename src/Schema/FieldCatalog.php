<?php

declare(strict_types=1);

namespace Nucleo\Schema;

defined('ABSPATH') || exit;

use Nucleo\Bindings\RefCounts;
use Nucleo\Content\ModelRepository;
use Nucleo\Runtime\Collection\CollectionQuery;

/**
 * Campi ammessi per sorgente nei bind e nelle condizioni di visibility. Controlla solo ciò che si può verificare:
 * acf, metabox, jetengine, item e param non si verificano qui; nucleo e term non si verificano senza gruppi di campi nel modello.
 */
final class FieldCatalog
{
    /** Campi fissi di ogni sorgente. meta:<chiave>, tax:<taxonomy> e i campi del modello si aggiungono a parte. */
    private const FIXED = [
        'post' => ['id', 'slug', 'title', 'excerpt', 'date', 'date.raw', 'url', 'image', 'image.alt'],
        'site' => ['name', 'description', 'url'],
        'author' => ['name', 'bio', 'url'],
        'user' => ['name', 'firstName', 'lastName', 'email', 'avatar', 'role', 'logoutUrl', 'loginUrl', 'registerUrl', 'lostPasswordUrl'],
        'query' => ['search', 'found', 'page'],
        'woo' => ['price', 'regular_price', 'sale_price', 'sku', 'stock_status', 'rating'],
        'term' => ['name', 'description', 'url', 'slug', 'count'],
    ];

    /** Parte finale ammessa dopo un campo file. */
    private const FILE_PARTS = ['url', 'name', 'size', 'ext'];

    /** Parte finale ammessa dopo un campo immagine. */
    private const IMAGE_PARTS = ['alt'];

    /**
     * Null se il campo è noto alla sorgente o non si può verificare; altrimenti il messaggio con i campi ammessi.
     */
    public static function check(string $source, string $field): ?string
    {
        if ($field === '') {
            return null; // Il campo vuoto lo segnala chi controlla la forma della condizione o del bind.
        }

        return match ($source) {
            'post' => self::post($field),
            'user' => self::user($field),
            'site', 'author', 'query', 'woo' => in_array($field, self::FIXED[$source], true) ? null : self::unknown($source, $field, self::FIXED[$source]),
            'term' => self::term($field),
            'nucleo' => self::nucleo($field),
            default => null,
        };
    }

    private static function post(string $field): ?string
    {
        $allowed = [...self::FIXED['post'], 'meta:<key>', 'tax:<taxonomy>'];
        if (in_array($field, self::FIXED['post'], true) || (str_starts_with($field, 'meta:') && strlen($field) > 5)) {
            return null;
        }
        if (str_starts_with($field, 'tax:') && strlen($field) > 4 && taxonomy_exists(substr($field, 4))) {
            return null;
        }

        return self::unknown('post', $field, $allowed);
    }

    private static function user(string $field): ?string
    {
        $allowed = [...self::FIXED['user'], 'meta:<key>'];
        if (in_array($field, self::FIXED['user'], true) || (str_starts_with($field, 'meta:') && strlen($field) > 5)) {
            return null;
        }

        return self::unknown('user', $field, $allowed);
    }

    private static function term(string $field): ?string
    {
        if (in_array($field, self::FIXED['term'], true)) {
            return null;
        }
        if (str_starts_with($field, 'counts.')) {
            // counts.<tipo>: il tipo deve essere ammesso nelle collezioni; la tassonomia del termine non si conosce qui.
            return CollectionQuery::postTypeAllowed(substr($field, 7)) ? null : self::unknown('term', $field, [...self::FIXED['term'], 'counts.<type>']);
        }
        if (ModelRepository::model()['fieldGroups'] === []) {
            return null;
        }
        $fields = self::fieldsOf('taxonomy');

        return self::inFields($fields, $field, 'term', [...self::FIXED['term'], 'counts.<type>', ...self::keys($fields)]);
    }

    private static function nucleo(string $field): ?string
    {
        if (str_starts_with($field, RefCounts::PREFIX)) {
            return self::refs($field);
        }
        if (ModelRepository::model()['fieldGroups'] === []) {
            return null;
        }
        $fields = self::fieldsOf('postType');

        return self::inFields($fields, $field, 'nucleo', self::keys($fields));
    }

    /**
     * refs:<tipo>.<campo>: il tipo deve essere ammesso e il campo una relation del suo modello, anche senza gruppi
     * di campi nel modello corrente. Il tipo della scheda non si conosce in validazione: non si controlla qui.
     */
    private static function refs(string $field): ?string
    {
        $ref = RefCounts::parse($field);
        if ($ref !== null && CollectionQuery::postTypeAllowed($ref[0]) && self::isRelation($ref[0], $ref[1])) {
            return null;
        }

        return self::unknown('nucleo', $field, [...self::keys(self::fieldsOf('postType')), 'refs:<type>.<field>']);
    }

    /** Il campo è una relation di un gruppo di campi con location sul tipo $postType. */
    /** Vero se $field è una relation di almeno un tipo di contenuto del modello (chiave di via). */
    public static function isAnyRelation(string $field): bool
    {
        foreach (ModelRepository::model()['fieldGroups'] as $group) {
            foreach ($group['fields'] ?? [] as $candidate) {
                if (is_array($candidate) && ($candidate['key'] ?? null) === $field && ($candidate['type'] ?? null) === 'relation') {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isRelation(string $postType, string $field): bool
    {
        foreach (ModelRepository::model()['fieldGroups'] as $group) {
            if (($group['location']['postType'] ?? null) !== $postType) {
                continue;
            }
            foreach ($group['fields'] ?? [] as $candidate) {
                if (is_array($candidate) && ($candidate['key'] ?? null) === $field && ($candidate['type'] ?? null) === 'relation') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Campo del modello: la prima parte è la chiave di un campo; "rip.0.sotto" entra nei fields del ripetitore.
     * Dopo un campo file o immagine è ammessa la parte finale (url, name, size, ext; alt); dopo un ripetitore o una relation, count.
     *
     * @param list<array<string,mixed>> $fields
     * @param list<string> $allowed
     */
    private static function inFields(array $fields, string $field, string $source, array $allowed): ?string
    {
        $parts = explode('.', $field);
        $current = null;
        foreach ($fields as $candidate) {
            if (($candidate['key'] ?? null) === $parts[0]) {
                $current = $candidate;
                break;
            }
        }
        if ($current === null) {
            return self::unknown($source, $field, $allowed);
        }

        $n = count($parts);
        for ($i = 1; $i < $n; $i++) {
            $part = $parts[$i];
            $type = $current['type'] ?? null;
            // <chiave>.count: righe di un ripetitore o elementi pubblicati di una relation.
            if ($i === $n - 1 && $part === 'count' && in_array($type, ['repeater', 'relation'], true)) {
                return null;
            }
            if ($type === 'repeater') {
                if (ctype_digit($part)) {
                    continue; // indice della voce
                }
                $sub = self::subField($current, $part);
                if ($sub === null) {
                    return self::unknown($source, $field, $allowed);
                }
                $current = $sub;
                continue;
            }
            $suffix = match ($type) {
                'file' => self::FILE_PARTS,
                'image' => self::IMAGE_PARTS,
                default => [],
            };
            if ($i === $n - 1 && in_array($part, $suffix, true)) {
                return null;
            }

            return self::unknown($source, $field, $allowed);
        }

        return null;
    }

    /**
     * @param array<string,mixed> $repeater
     * @return array<string,mixed>|null
     */
    private static function subField(array $repeater, string $key): ?array
    {
        foreach ($repeater['fields'] ?? [] as $sub) {
            if (is_array($sub) && ($sub['key'] ?? null) === $key) {
                return $sub;
            }
        }

        return null;
    }

    /**
     * Campi dei gruppi con location di tipo $kind: postType oppure taxonomy.
     *
     * @return list<array<string,mixed>>
     */
    private static function fieldsOf(string $kind): array
    {
        $fields = [];
        foreach (ModelRepository::model()['fieldGroups'] as $group) {
            if (!is_string($group['location'][$kind] ?? null)) {
                continue;
            }
            foreach ($group['fields'] ?? [] as $field) {
                if (is_array($field)) {
                    $fields[] = $field;
                }
            }
        }

        return $fields;
    }

    /**
     * @param list<array<string,mixed>> $fields
     * @return list<string>
     */
    private static function keys(array $fields): array
    {
        return array_map(static fn (array $field): string => (string) ($field['key'] ?? ''), $fields);
    }

    /** @param list<string> $allowed */
    private static function unknown(string $source, string $field, array $allowed): string
    {
        return sprintf(
            /* translators: 1: source name, 2: field name, 3: allowed fields */
            __('unknown field for source %1$s: %2$s. Allowed: %3$s', 'nucleo'),
            $source,
            $field,
            implode(', ', $allowed),
        );
    }
}
