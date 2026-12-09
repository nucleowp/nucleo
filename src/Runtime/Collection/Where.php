<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Runtime\Viewer;

/**
 * Filtro fisso settings.where di nc/query e nc/collection: [{field, op, value}] su campi del modello, uniti in AND.
 * value "today" vale la data del sito (Y-m-d) per i campi date e datetime.
 */
final class Where
{
    public const OPS = ['eq', 'neq', 'in', 'not_in', 'gt', 'gte', 'lt', 'lte', 'filled', 'empty'];
    private const MAX = 10;
    private const ORDERED = ['number', 'date', 'datetime', 'time'];
    private const NO_VALUE = ['repeater', 'image', 'file', 'richtext'];
    /** Campo "tax:<tassonomia>": condizione sui termini (slug) della tassonomia, non su un campo del modello. */
    private const TAX_PREFIX = 'tax:';
    private const TAX_OPS = ['eq', 'neq', 'in', 'not_in'];
    /** Campo "meta:<chiave>" con is "current_user": meta dell'utente collegato, solo in nc/query. */
    private const META_PREFIX = 'meta:';

    /**
     * Clausole valide ed errori leggibili. $fields: chiave → definizione del campo del modello (type, multiple).
     * $currentUser: ammette le condizioni is "current_user" (solo nc/query, che le esegue a runtime).
     *
     * @param array<string,array<string,mixed>> $fields
     * @return array{0: list<array{field: string, op: string, value: mixed}>, 1: list<string>}
     */
    public static function parse(mixed $raw, array $fields, bool $currentUser = false): array
    {
        if ($raw === null || $raw === []) {
            return [[], []];
        }
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::MAX) {
            return [[], [sprintf('where is a list of at most %d conditions {field, op, value}', self::MAX)]];
        }
        $out = [];
        $errors = [];
        foreach ($raw as $i => $c) {
            if (is_array($c) && array_key_exists('is', $c)) {
                // Forma {field, is: "current_user"}: normalizzata come op "is".
                $c = ['field' => $c['field'] ?? null, 'op' => 'is', 'value' => $c['is']];
            }
            $error = self::check($c, $fields, $currentUser);
            if ($error !== null) {
                $errors[] = "where/$i: $error";
                continue;
            }
            /** @var array{field: string, op: string, value?: mixed} $c */
            $out[] = ['field' => $c['field'], 'op' => $c['op'], 'value' => $c['value'] ?? null];
        }

        return [$out, $errors];
    }

    /** @param array<string,array<string,mixed>> $fields */
    private static function check(mixed $c, array $fields, bool $currentUser = false): ?string
    {
        if (is_array($c) && ($c['op'] ?? null) === 'is') {
            return self::checkCurrentUser($c, $currentUser);
        }
        if (!is_array($c) || !is_string($c['field'] ?? null) || !in_array($c['op'] ?? null, self::OPS, true)) {
            return 'needs field and op (' . implode(', ', self::OPS) . ')';
        }
        if (str_starts_with($c['field'], self::TAX_PREFIX)) {
            return self::checkTax($c);
        }
        $def = $fields[$c['field']] ?? null;
        if ($def === null) {
            return sprintf('unknown field of the content model: %s (known: %s)', $c['field'], implode(', ', array_keys($fields)));
        }
        $type = (string) ($def['type'] ?? '');
        $op = $c['op'];
        if ($op === 'filled' || $op === 'empty') {
            return null;
        }
        if (in_array($type, self::NO_VALUE, true) || ($type === 'relation' && !empty($def['multiple']))) {
            return "a $type field accepts only filled and empty";
        }
        if (in_array($op, ['gt', 'gte', 'lt', 'lte'], true) && !in_array($type, self::ORDERED, true)) {
            return "$op needs a number, date, datetime or time field";
        }
        $value = $c['value'] ?? null;
        if ($op === 'in' || $op === 'not_in') {
            return is_array($value) && $value !== [] && array_is_list($value) && array_filter($value, 'is_scalar') === $value
                ? null : "$op needs value: a list with at least one item";
        }
        if ($value === 'today' && !in_array($type, ['date', 'datetime'], true)) {
            return '"today" needs a date or datetime field';
        }

        return is_scalar($value) ? null : "$op needs value: text, number or boolean";
    }

    /** Condizione {field: "meta:<chiave>", is: "current_user"}: solo se ammessa (nc/query), meta con chiave valida. */
    /** @param array<string,mixed> $c */
    private static function checkCurrentUser(array $c, bool $allowed): ?string
    {
        if (!$allowed) {
            return 'is current_user works only in nc/query: use nc/query for lists of the logged-in user';
        }
        $field = $c['field'] ?? null;
        if (!is_string($field) || !str_starts_with($field, self::META_PREFIX) || ($c['value'] ?? null) !== 'current_user') {
            return 'is accepts only current_user, on a field meta:<key>';
        }
        $key = substr($field, strlen(self::META_PREFIX));

        return $key !== '' && sanitize_key($key) === $key ? null : 'meta:<key> needs a valid meta key';
    }

    /** Condizione "tax:<tassonomia>": tassonomia registrata, op eq/neq/in/not_in, value uno slug o una lista di slug. */
    /** @param array<string,mixed> $c */
    private static function checkTax(array $c): ?string
    {
        $taxonomy = substr($c['field'], strlen(self::TAX_PREFIX));
        if ($taxonomy === '' || !taxonomy_exists($taxonomy)) {
            return sprintf('unknown taxonomy: %s', $taxonomy);
        }
        $op = $c['op'];
        if (!in_array($op, self::TAX_OPS, true)) {
            return 'a tax: field accepts only eq, neq, in and not_in';
        }
        $value = $c['value'] ?? null;
        $slugs = static fn (mixed $v): bool => is_string($v) && $v !== '';
        if ($op === 'in' || $op === 'not_in') {
            return is_array($value) && $value !== [] && array_is_list($value) && array_filter($value, $slugs) === $value
                ? null : "$op needs value: a list of slugs";
        }

        return $slugs($value) ? null : "$op needs value: a slug";
    }

    /**
     * Clausole di tax_query (AND) per le condizioni "tax:<tassonomia>" valide. Le altre sono saltate.
     *
     * @param list<array{field: string, op: string, value: mixed}> $where
     * @return list<array<string,mixed>>
     */
    public static function taxQuery(array $where): array
    {
        $out = [];
        foreach ($where as $c) {
            if (!str_starts_with($c['field'], self::TAX_PREFIX) || self::check($c, []) !== null) {
                continue;
            }
            $in = $c['op'] === 'eq' || $c['op'] === 'in';
            $out[] = [
                'taxonomy' => substr($c['field'], strlen(self::TAX_PREFIX)),
                'field' => 'slug',
                'terms' => is_array($c['value']) ? array_values($c['value']) : [$c['value']],
                'operator' => $in ? 'IN' : 'NOT IN',
            ];
        }

        return $out;
    }

    /**
     * true se una clausola usa "today": il risultato cambia a mezzanotte.
     *
     * @param array<mixed> $where clausole anche non validate (settings del nodo)
     */
    public static function usesToday(array $where): bool
    {
        foreach ($where as $c) {
            if (is_array($c) && ($c['value'] ?? null) === 'today') {
                return true;
            }
        }

        return false;
    }

    /**
     * true se una clausola è sull'utente collegato: la lista dipende da chi la guarda.
     *
     * @param array<mixed> $where clausole anche non validate (settings del nodo)
     */
    public static function usesCurrentUser(array $where): bool
    {
        foreach ($where as $c) {
            if (is_array($c) && ($c['is'] ?? null) === 'current_user') {
                return true;
            }
        }

        return false;
    }

    /**
     * Clausole di meta_query (relation AND) per WP_Query. Campo sconosciuto o clausola non valida: saltata.
     *
     * @param list<array{field: string, op: string, value: mixed}> $where
     * @param array<string,array<string,mixed>> $fields
     * @return list<array<int|string,mixed>>
     */
    public static function metaQuery(array $where, array $fields): array
    {
        $out = [];
        foreach ($where as $c) {
            if ($c['op'] === 'is') {
                $out[] = self::currentUserClause(substr($c['field'], strlen(self::META_PREFIX)));
                continue;
            }
            $def = $fields[$c['field']] ?? null;
            if ($def !== null && self::check($c, $fields) === null) {
                $out[] = self::fieldClause($c['field'], $c['op'], $c['value'], $def);
            }
        }

        return $out;
    }

    /**
     * Meta uguale all'ID dell'utente collegato, o lista serializzata che lo contiene. Chi non è collegato non arriva qui.
     *
     * @return array<int|string,mixed>
     */
    public static function currentUserClause(string $key, ?int $id = null): array
    {
        $id = (string) ($id ?? Viewer::id());

        return [
            'relation' => 'OR',
            ['key' => $key, 'value' => $id, 'compare' => '='],
            ['key' => $key, 'value' => '"' . $id . '"', 'compare' => 'LIKE'],
            self::serializedListClause($key, $id),
        ];
    }

    /**
     * Valore intero dentro una lista PHP serializzata (a:N:{i:0;i:5;i:1;i:7;}). Un LIKE su "i:<id>;" troverebbe anche
     * le chiavi della lista: l'espressione avanza a coppie chiave;valore e confronta solo i valori.
     * @return array{key:string,value:string,compare:string}
     */
    public static function serializedListClause(string $key, string $id): array
    {
        return ['key' => $key, 'value' => '^a:[0-9]+:[{](i:[0-9]+;[^;]*;)*i:[0-9]+;i:' . $id . ';', 'compare' => 'REGEXP'];
    }

    /**
     * @param array<string,mixed> $def
     * @return array<int|string,mixed>
     */
    public static function fieldClause(string $key, string $op, mixed $value, array $def): array
    {
        $type = (string) ($def['type'] ?? '');
        if ($op === 'filled' || $op === 'empty') {
            // Un valore vuoto cancella la meta; il booleano falso resta '0'.
            $filled = $type === 'boolean'
                ? ['key' => $key, 'value' => '1']
                : ['key' => $key, 'compare' => 'EXISTS'];

            return $op === 'filled' ? $filled : ['relation' => 'OR', ['key' => $key, 'compare' => 'NOT EXISTS'], $type === 'boolean' ? ['key' => $key, 'value' => '1', 'compare' => '!='] : ['key' => $key, 'value' => '']];
        }
        if ($type === 'datetime' && $value === 'today' && !in_array($op, ['in', 'not_in'], true)) {
            return self::dayRange($key, $op, current_time('Y-m-d'));
        }
        $values = array_map(static fn ($v): string => self::stored($v, $type), is_array($value) ? $value : [$value]);
        if ($type === 'boolean' && ($op === 'eq' || $op === 'neq') && $values[0] === '0') {
            // Falso = non vero: comprende anche i contenuti senza il campo.
            [$op, $values] = [$op === 'eq' ? 'neq' : 'eq', ['1']];
        }
        $negate = $op === 'neq' || $op === 'not_in';
        if ($type === 'select' && !empty($def['multiple'])) {
            // Select multiplo: array serializzato, ogni valore è "valore" tra virgolette.
            global $wpdb;
            $like = array_map(static fn (string $v): array => ['key' => $key, 'value' => '"' . $wpdb->esc_like($v) . '"', 'compare' => $negate ? 'NOT LIKE' : 'LIKE'], $values);
            if (!$negate) {
                return ['relation' => 'OR', ...$like];
            }

            // Diverso da: vale anche per i contenuti senza il campo, come per gli altri tipi.
            return ['relation' => 'OR', ['relation' => 'AND', ...$like], ['key' => $key, 'compare' => 'NOT EXISTS']];
        }
        $compare = match ($op) {
            'eq' => '=', 'neq' => '!=', 'in' => 'IN', 'not_in' => 'NOT IN',
            'gt' => '>', 'gte' => '>=', 'lt' => '<', default => '<=',
        };
        $clause = [
            'key' => $key,
            'value' => $op === 'in' || $op === 'not_in' ? $values : $values[0],
            'compare' => $compare,
            'type' => match ($type) {
                'number' => 'NUMERIC',
                'date' => 'DATE',
                default => 'CHAR',
            },
        ];

        // Diverso da: vale anche per i contenuti senza il campo.
        return $negate ? ['relation' => 'OR', $clause, ['key' => $key, 'compare' => 'NOT EXISTS']] : $clause;
    }

    /**
     * Data e ora (Y-m-d\TH:i) confrontata con "today": la giornata intera, da 00:00 a 23:59, in confronto testuale.
     *
     * @return array<int|string,mixed>
     */
    public static function dayRange(string $key, string $op, string $day): array
    {
        [$start, $end] = [$day . 'T00:00', $day . 'T23:59'];
        $clause = match ($op) {
            'gt' => ['key' => $key, 'value' => $end, 'compare' => '>'],
            'gte' => ['key' => $key, 'value' => $start, 'compare' => '>='],
            'lt' => ['key' => $key, 'value' => $start, 'compare' => '<'],
            'lte' => ['key' => $key, 'value' => $end, 'compare' => '<='],
            'neq' => ['key' => $key, 'value' => [$start, $end], 'compare' => 'NOT BETWEEN'],
            default => ['key' => $key, 'value' => [$start, $end], 'compare' => 'BETWEEN'],
        };

        return $op === 'neq' ? ['relation' => 'OR', $clause, ['key' => $key, 'compare' => 'NOT EXISTS']] : $clause;
    }

    private static function stored(mixed $value, string $type): string
    {
        if ($value === 'today') {
            return current_time('Y-m-d');
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return $type === 'boolean' ? (in_array($value, [1, '1', 'true'], true) ? '1' : '0') : (string) $value;
    }
}
