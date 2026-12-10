<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Expr\Ast\Binary;
use Nucleo\Expr\Ast\Call;
use Nucleo\Expr\Ast\Filter;
use Nucleo\Expr\Ast\Index;
use Nucleo\Expr\Ast\Keyword;
use Nucleo\Expr\Ast\ListExpr;
use Nucleo\Expr\Ast\Literal;
use Nucleo\Expr\Ast\Member;
use Nucleo\Expr\Ast\Node;
use Nucleo\Expr\Ast\Root;
use Nucleo\Expr\Ast\Spread;
use Nucleo\Expr\Ast\Unary;
use Nucleo\Expr\Parse\Parser;
use Nucleo\Expr\ExprError;
use Nucleo\Expr\ExprException;
use Nucleo\Expr\Wp\Destination;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Schema\ValidationError;

/**
 * settings.where di nc/query e nc/collection nella forma {expr}: un'espressione booleana su item tradotta in argomenti
 * di WP_Query (meta_query, tax_query, date_query, author__in/__not_in, nc_title), non un filtro dopo la query:
 * paginazione e conteggi restano giusti. Ciò che non si traduce è expr_where_unsupported al salvataggio.
 * Contratto: docs/contracts/expr-integration.md, decisione 5.
 */
final class ExprWhere
{
    public const UNSUPPORTED = 'expr_where_unsupported';
    public const MIXED = 'expr_mixed_form';

    private const CODE = 'UNSUPPORTED';
    private const DAY = '/^\d{4}-\d{2}-\d{2}$/';
    private const TIME = '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::(\d{2}))?$/';
    private const NO_VALUE_TYPES = ['repeater', 'image', 'file', 'richtext', 'relation'];
    private const ORDERED_TYPES = ['number', 'date', 'datetime', 'time'];
    private const ORDERED_OPS = ['lt', 'lte', 'gt', 'gte'];
    /** Operatori interni (eq, neq, in, not_in, lt...) per gli operatori del linguaggio. */
    private const COMPARE = ['==' => 'eq', '!=' => 'neq', '<' => 'lt', '<=' => 'lte', '>' => 'gt', '>=' => 'gte', 'in' => 'in', 'not in' => 'not_in'];
    /** Operatore con i lati scambiati (literal a sinistra). in e not_in non cambiano. */
    private const MIRROR = ['lt' => 'gt', 'lte' => 'gte', 'gt' => 'lt', 'gte' => 'lte'];
    /** Negazione spinta in giù (De Morgan sugli atomi). */
    private const OPPOSITE = ['eq' => 'neq', 'neq' => 'eq', 'in' => 'not_in', 'not_in' => 'in', 'lt' => 'gte', 'gte' => 'lt', 'lte' => 'gt', 'gt' => 'lte'];
    private const ITEM_KINDS = ['field', 'day', 'date', 'title', 'author', 'tax', 'meta', 'id', 'slug'];
    /**
     * Join in più che gli or di tutta la where possono chiedere. Sotto un OR il database non filtra tra una join e
     * l'altra: ogni join in più moltiplica le righe di un post per le sue meta (12 meta, 100 post su MariaDB: 0,4 s
     * con una in più, 5 s con due, oltre 10 s con tre).
     */
    public const MAX_EXTRA_JOINS = 1;
    /** Confronti che WP_Meta_Query fa condividere a clausole sorelle sotto OR (find_compatible_table_alias). */
    private const SHARED_UNDER_OR = ['=', 'IN', 'BETWEEN', 'LIKE', 'REGEXP', 'RLIKE', '>', '>=', '<', '<='];
    /** Confronti che WP_Meta_Query fa condividere sotto AND, solo sulla stessa chiave. */
    private const SHARED_UNDER_AND = ['!=', 'NOT IN', 'NOT LIKE'];

    /** $where è la forma nuova: un array con la chiave "expr". */
    public static function isExpr(mixed $where): bool
    {
        return is_array($where) && array_key_exists('expr', $where);
    }

    /** Testo di expr se $where è la forma nuova e expr è una stringa non vuota; altrimenti null. */
    public static function source(mixed $where): ?string
    {
        if (!self::isExpr($where) || !is_array($where) || !is_string($where['expr']) || trim($where['expr']) === '') {
            return null;
        }

        return $where['expr'];
    }

    /**
     * Errori della forma {expr}; $path punta a settings/where.
     *
     * @param array<string,array<string,mixed>> $fields campi del modello del tipo elencato, per chiave
     * @return list<ValidationError>
     */
    public static function errors(mixed $where, string $postType, array $fields, string $path): array
    {
        if (!is_array($where) || !self::isExpr($where)) {
            return [new ValidationError($path, 'where must be a list of conditions or an object with expr', null, [], null, 'invalid_where')];
        }
        if (array_diff(array_keys($where), ['expr']) !== []) {
            return [new ValidationError($path, 'expr cannot be mixed with other keys: keep only expr', null, [], 'remove the other keys', self::MIXED)];
        }
        $source = self::source($where);
        if ($source === null) {
            return [new ValidationError("$path/expr", 'expr must be a boolean expression on item', $where['expr'], [], 'write a boolean expression on item', 'invalid_where')];
        }

        $errors = Expr::service()->check($source, ItemScope::where($postType), Destination::for('where'), "$path/expr");
        if ($errors !== []) {
            return $errors;
        }

        $out = [];
        foreach (self::unsupported($source, $fields) as $error) {
            $out[] = new ValidationError("$path/expr", $error->message, null, [], $error->fix, self::UNSUPPORTED, [$error->start, $error->end]);
        }

        return $out;
    }

    /**
     * Nodi fuori dal sottoinsieme traducibile. Solo Parser e $fields, senza WordPress. Una sorgente che non passa il
     * parser dà []: l'errore di sintassi lo riporta Expr::service()->check.
     *
     * @param array<string,array<string,mixed>> $fields
     * @return list<ExprError> code UNSUPPORTED, intervallo del nodo, fix
     */
    public static function unsupported(string $source, array $fields): array
    {
        $node = self::parse($source);
        if ($node === null) {
            return [];
        }

        $errors = [];
        // Ambiente neutro: la traduzione non legge i valori, solo la forma dei nodi. Utente collegato: user.id dà la
        // clausola più ampia, quella che conta per il costo; da anonimo il confronto diventa una costante.
        $cond = self::translate($node, false, $fields, new WhereEnv('1970-01-01', '1970-01-01T00:00', '1970-01-01 00:00:00', 1), $errors);
        if ($cond !== null && $errors === [] && ($extra = self::extraJoins($cond)) > self::MAX_EXTRA_JOINS) {
            self::fail(
                $node,
                $errors,
                sprintf('the conditions joined by or are too slow for the database: they need %d separate joins of the meta table beyond one per or, at most %d. Under or, !=, not in, filled(), empty() and groups joined with and each take their own join', $extra, self::MAX_EXTRA_JOINS),
                "under or prefer ==, in, <, <=, >, >=, which share one join; write the values a field must not have as item.<field> not in ['a', 'b']; move the other conditions out of the or with and",
            );
        }

        return $errors;
    }

    /**
     * Argomenti di WP_Query da unire con merge(). [] nessun vincolo; ['post__in' => [0]] nessun risultato;
     * null se la sorgente non passa il parser o esce dal sottoinsieme (il chiamante non mostra nulla).
     *
     * @param array<string,array<string,mixed>> $fields
     * @return array<string,mixed>|null
     */
    public static function args(string $source, array $fields, WhereEnv $env): ?array
    {
        $node = self::parse($source);
        if ($node === null) {
            return null;
        }

        $errors = [];
        $cond = self::translate($node, false, $fields, $env, $errors);
        if ($cond === null || $errors !== [] || self::extraJoins($cond) > self::MAX_EXTRA_JOINS) {
            return null;
        }

        $args = self::finish($cond);
        if (isset($args['nc_title']) && !has_filter('posts_where', [self::class, 'titleWhere'])) {
            add_filter('posts_where', [self::class, 'titleWhere'], 10, 2);
        }

        return $args;
    }

    /**
     * $fragment in AND con $args: meta_query, tax_query e date_query annidate con relation AND; post__in e author__in
     * intersecati ([0] se l'intersezione è vuota); post__not_in e author__not_in uniti; nc_title concatenati.
     *
     * @param array<string,mixed> $args
     * @param array<string,mixed> $fragment
     * @return array<string,mixed>
     */
    public static function merge(array $args, array $fragment): array
    {
        foreach (['meta_query', 'tax_query', 'date_query'] as $key) {
            if (empty($fragment[$key])) {
                continue;
            }
            $args[$key] = empty($args[$key]) ? $fragment[$key] : ['relation' => 'AND', $args[$key], $fragment[$key]];
        }
        foreach (['post__in', 'author__in'] as $key) {
            if (!isset($fragment[$key])) {
                continue;
            }
            if (!isset($args[$key])) {
                $args[$key] = $fragment[$key];
                continue;
            }
            $common = array_values(array_intersect($args[$key], $fragment[$key]));
            $args[$key] = $common === [] ? [0] : $common;
        }
        foreach (['post__not_in', 'author__not_in'] as $key) {
            if (isset($fragment[$key])) {
                $args[$key] = array_values(array_unique([...($args[$key] ?? []), ...$fragment[$key]]));
            }
        }
        if (isset($fragment['post_name__in'])) {
            if (!isset($args['post_name__in'])) {
                $args['post_name__in'] = $fragment['post_name__in'];
            } else {
                $common = array_values(array_intersect($args['post_name__in'], $fragment['post_name__in']));
                if ($common === []) {
                    // Nessuno slug in comune: nessun risultato, con lo stesso [0] di post__in.
                    unset($args['post_name__in']);
                    $args['post__in'] = [0];
                } else {
                    $args['post_name__in'] = $common;
                }
            }
        }
        // Ordine della lista di id o slug: solo se la query non ha già un ordinamento proprio (il default date).
        if (isset($fragment['orderby']) && ($args['orderby'] ?? 'date') === 'date') {
            $args['orderby'] = $fragment['orderby'];
            $args['order'] = $fragment['order'];
        }
        if (isset($fragment['nc_title'])) {
            $args['nc_title'] = [...($args['nc_title'] ?? []), ...$fragment['nc_title']];
        }

        return $args;
    }

    /**
     * Cosa legge l'espressione oltre a item: today, now, user. Sorgente non valida: tutto false.
     *
     * @return array{today: bool, now: bool, user: bool}
     */
    public static function reads(string $source): array
    {
        $out = ['today' => false, 'now' => false, 'user' => false];
        $node = self::parse($source);
        if ($node !== null) {
            self::scan($node, $out);
        }

        return $out;
    }

    /**
     * Filtro posts_where per l'argomento nc_title (lista di {op, value}): condizioni sulla colonna post_title,
     * preparate con $wpdb->prepare. Registrato da args() quando serve.
     */
    public static function titleWhere(string $where, \WP_Query $query): string
    {
        global $wpdb;

        $conds = [];
        $values = [];
        foreach ((array) $query->get('nc_title') as $c) {
            if (!is_array($c)) {
                continue;
            }
            $op = $c['op'] ?? '';
            $value = $c['value'] ?? null;
            if (in_array($op, ['in', 'not_in'], true)) {
                if (!is_array($value) || $value === [] || !self::allStrings($value)) {
                    continue;
                }
                $marks = implode(',', array_fill(0, count($value), '%s'));
                $conds[] = 'post_title ' . ($op === 'in' ? 'IN' : 'NOT IN') . " ($marks)";
                array_push($values, ...array_values($value));
                continue;
            }
            $sql = match ($op) {
                'eq' => '=', 'neq' => '!=', 'lt' => '<', 'lte' => '<=', 'gt' => '>', 'gte' => '>=',
                default => null,
            };
            if ($sql === null || !is_string($value)) {
                continue;
            }
            $conds[] = "post_title $sql %s";
            $values[] = $value;
        }
        if ($conds === []) {
            return $where;
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- operatori da una mappa fissa, valori con %s
        return $where . ' AND (' . $wpdb->prepare(implode(' AND ', $conds), ...$values) . ')';
    }

    private static function parse(string $source): ?Node
    {
        try {
            return (new Parser())->parse($source);
        } catch (ExprException) {
            return null;
        }
    }

    /**
     * Traduce un nodo in una condizione: ['k' => 'const'|'meta'|'tax'|'date'|'title'|'author'|'and', ...].
     * Un nodo fuori dal sottoinsieme aggiunge un ExprError e dà null.
     *
     * @param array<string,array<string,mixed>> $fields
     * @param list<ExprError> $errors
     * @param-out list<ExprError> $errors
     * @return array<string,mixed>|null
     */
    private static function translate(Node $node, bool $neg, array $fields, WhereEnv $env, array &$errors): ?array
    {
        if ($node instanceof Unary && $node->op === 'not') {
            return self::translate($node->operand, !$neg, $fields, $env, $errors);
        }
        if ($node instanceof Binary && ($node->op === 'and' || $node->op === 'or')) {
            // Negazione: De Morgan, and e or si scambiano.
            $op = $neg ? ($node->op === 'and' ? 'or' : 'and') : $node->op;
            $left = self::translate($node->left, $neg, $fields, $env, $errors);
            $right = self::translate($node->right, $neg, $fields, $env, $errors);
            if ($left === null || $right === null) {
                return null;
            }

            return $op === 'and' ? self::conjunction([$left, $right]) : self::disjunction($node, [$left, $right], $errors);
        }
        if ($node instanceof Literal && is_bool($node->value)) {
            return ['k' => 'const', 'v' => $node->value !== $neg];
        }
        if ($node instanceof Call && count($node->args) === 1 && ($node->name === 'filled' || $node->name === 'empty')) {
            return self::presence($node, $neg, $fields, $errors);
        }
        if ($node instanceof Binary && isset(self::COMPARE[$node->op])) {
            return self::comparison($node, $neg, $fields, $env, $errors);
        }

        return self::fail($node, $errors, 'this part of the condition cannot be written as a WordPress query', 'use item fields compared with a value, and, or, not, filled() or empty()');
    }

    /**
     * Registra l'errore UNSUPPORTED sul nodo e dà sempre null.
     *
     * @param list<ExprError> $errors
     * @param-out list<ExprError> $errors
     */
    private static function fail(Node $node, array &$errors, string $message, string $fix): null
    {
        $errors[] = new ExprError(self::CODE, $message, $node->start, $node->end, $fix);

        return null;
    }

    /**
     * @param list<array<string,mixed>> $parts
     * @return array<string,mixed>
     */
    private static function conjunction(array $parts): array
    {
        $items = [];
        foreach ($parts as $part) {
            if ($part['k'] === 'const') {
                if ($part['v'] === false) {
                    return ['k' => 'const', 'v' => false];
                }
                continue;
            }
            foreach ($part['k'] === 'and' ? $part['items'] : [$part] as $item) {
                $items[] = $item;
            }
        }
        if ($items === []) {
            return ['k' => 'const', 'v' => true];
        }

        return count($items) === 1 ? $items[0] : ['k' => 'and', 'items' => $items];
    }

    /**
     * Or: tutti i figli devono stare in una sola famiglia (meta, tax, date); title e author non entrano.
     *
     * @param list<array<string,mixed>> $parts
     * @param list<ExprError> $errors
     * @param-out list<ExprError> $errors
     * @return array<string,mixed>|null
     */
    private static function disjunction(Node $node, array $parts, array &$errors): ?array
    {
        $items = [];
        foreach ($parts as $part) {
            if ($part['k'] === 'const') {
                if ($part['v'] === true) {
                    return ['k' => 'const', 'v' => true];
                }
                continue;
            }
            $items[] = $part;
        }
        if ($items === []) {
            return ['k' => 'const', 'v' => false];
        }
        if (count($items) === 1) {
            return $items[0];
        }

        $family = self::familyOf($items[0]);
        foreach ($items as $item) {
            if ($family === null || self::familyOf($item) !== $family) {
                return self::fail($node, $errors, 'or joins conditions of different kinds (meta, tax, date, title, author)', 'split it into separate conditions joined by and, or use one kind only');
            }
        }

        $clauses = [];
        foreach ($items as $item) {
            $clause = self::clauseOf($item);
            // Or dentro or: un gruppo solo, così le clausole positive sorelle condividono una join.
            if (($clause['relation'] ?? null) === 'OR') {
                unset($clause['relation']);
                array_push($clauses, ...array_values($clause));
                continue;
            }
            $clauses[] = $clause;
        }

        return ['k' => $family, 'q' => ['relation' => 'OR', ...$clauses]];
    }

    /**
     * Join in più chieste dagli or della condizione tradotta: per ogni gruppo OR di meta o tax, le join che apre meno
     * una (un gruppo su una join sola si filtra riga per riga).
     *
     * @param array<string,mixed> $cond
     */
    private static function extraJoins(array $cond): int
    {
        if ($cond['k'] === 'and') {
            return (int) array_sum(array_map(self::extraJoins(...), $cond['items']));
        }
        if (!in_array($cond['k'], ['meta', 'tax'], true) || ($cond['q']['relation'] ?? null) !== 'OR') {
            return 0;
        }

        return max(0, self::joins($cond['q'], (string) $cond['k']) - 1);
    }

    /**
     * Join della tabella delle meta (o delle relazioni dei termini) che WordPress apre per il gruppo $q, con le regole
     * di find_compatible_table_alias: sotto OR le clausole positive sorelle condividono una join, sotto AND i confronti
     * negativi sulla stessa chiave. NOT EXISTS ha la chiave nella ON (una riga al più) e non conta; per tax contano
     * solo gli IN, gli altri operatori sono sottoquery.
     *
     * @param array<int|string,mixed> $q
     */
    private static function joins(array $q, string $family): int
    {
        $or = strtoupper((string) ($q['relation'] ?? 'AND')) === 'OR';
        $count = 0;
        $open = [];
        foreach ($q as $name => $clause) {
            if ($name === 'relation' || !is_array($clause)) {
                continue;
            }
            if (isset($clause['relation']) || (!isset($clause['key']) && !isset($clause['taxonomy']))) {
                $count += self::joins($clause, $family);
                continue;
            }
            if ($family === 'tax') {
                if (strtoupper((string) ($clause['operator'] ?? 'IN')) === 'IN') {
                    $count += $or && $open !== [] ? 0 : 1;
                    $open[] = ['IN', ''];
                }
                continue;
            }
            $compare = strtoupper((string) ($clause['compare'] ?? (is_array($clause['value'] ?? null) ? 'IN' : '=')));
            if ($compare === 'NOT EXISTS') {
                continue;
            }
            $key = (string) ($clause['key'] ?? '');
            $shared = false;
            foreach ($open as [$otherCompare, $otherKey]) {
                $compatible = $or ? self::SHARED_UNDER_OR : ($otherKey === $key ? self::SHARED_UNDER_AND : []);
                if (in_array($compare, $compatible, true) && in_array($otherCompare, $compatible, true)) {
                    $shared = true;
                    break;
                }
            }
            $count += $shared ? 0 : 1;
            $open[] = [$compare, $key];
        }

        return $count;
    }

    /** @param array<string,mixed> $cond */
    private static function familyOf(array $cond): ?string
    {
        if (in_array($cond['k'], ['meta', 'tax', 'date'], true)) {
            return $cond['k'];
        }
        if ($cond['k'] !== 'and') {
            return null;
        }
        $family = self::familyOf($cond['items'][0]);
        foreach ($cond['items'] as $item) {
            if (self::familyOf($item) !== $family) {
                return null;
            }
        }

        return $family;
    }

    /**
     * @param array<string,mixed> $cond
     * @return array<int|string,mixed>
     */
    private static function clauseOf(array $cond): array
    {
        if ($cond['k'] !== 'and') {
            return $cond['q'];
        }

        return ['relation' => 'AND', ...array_map(self::clauseOf(...), $cond['items'])];
    }

    /**
     * Argomenti di WP_Query di una condizione del livello alto (AND di atomi).
     *
     * @param array<string,mixed> $cond
     * @return array<string,mixed>
     */
    private static function finish(array $cond): array
    {
        if ($cond['k'] === 'const') {
            return $cond['v'] ? [] : ['post__in' => [0]];
        }
        $args = [];
        foreach ($cond['k'] === 'and' ? $cond['items'] : [$cond] as $item) {
            $args = self::merge($args, self::atomArgs($item));
        }
        // Lista di id o slug: WP_Query la ordina come la lista. merge() lo applica solo se l'ordine non è già scelto.
        if (isset($args['post__in']) || isset($args['post_name__in'])) {
            $args['orderby'] = isset($args['post__in']) ? 'post__in' : 'post_name__in';
            $args['order'] = 'ASC';
        }

        return $args;
    }

    /**
     * @param array<string,mixed> $atom
     * @return array<string,mixed>
     */
    private static function atomArgs(array $atom): array
    {
        return match ($atom['k']) {
            'meta' => ['meta_query' => self::group($atom['q'])],
            'tax' => ['tax_query' => self::group($atom['q'])],
            'date' => ['date_query' => self::group($atom['q'])],
            'title' => ['nc_title' => [$atom['q']]],
            'id' => $atom['op'] === 'in' ? ['post__in' => $atom['ids']] : ['post__not_in' => $atom['ids']],
            'slug' => ['post_name__in' => array_map('sanitize_title', $atom['slugs'])],
            default => $atom['op'] === 'in' ? ['author__in' => $atom['ids']] : ['author__not_in' => $atom['ids']],
        };
    }

    /**
     * WP_Meta_Query, WP_Tax_Query e WP_Date_Query leggono solo un gruppo o una lista di clausole: un clausola singola
     * diventa ['relation' => 'AND', clausola]; un gruppo (ha già 'relation') resta com'è.
     *
     * @param array<int|string,mixed> $q
     * @return array<int|string,mixed>
     */
    private static function group(array $q): array
    {
        return isset($q['relation']) ? $q : ['relation' => 'AND', $q];
    }

    /**
     * Confronto: item.<campo>, item.field.<campo>, item.title, item.date, item.author(.id), item.tax.<t>, meta(item, 'k')
     * con literal, liste, today, now o user.id.
     *
     * @param array<string,array<string,mixed>> $fields
     * @param list<ExprError> $errors
     * @param-out list<ExprError> $errors
     * @return array<string,mixed>|null
     */
    private static function comparison(Binary $b, bool $neg, array $fields, WhereEnv $env, array &$errors): ?array
    {
        $cop = self::COMPARE[$b->op];
        $left = self::operand($b->left, $fields);
        $right = self::operand($b->right, $fields);
        if ($left === null || $right === null) {
            return self::fail($b, $errors, 'this comparison cannot be written as a WordPress query', 'compare an item field, item.title, item.date, item.author.id or item.tax.<name> with a value, today, now or user.id');
        }
        if ($left['kind'] === 'user_other' || $right['kind'] === 'user_other') {
            return self::fail($b, $errors, 'only user.id can be read from user', 'write user.id');
        }
        // user.id in item.<campo>: solo se il campo è di tipo user; lista di utenti nel campo, user a sinistra.
        if ($cop === 'in' && $left['kind'] === 'user' && in_array($right['kind'], ['field', 'meta'], true)) {
            if ($right['kind'] !== 'field' || ($fields[$right['key']]['type'] ?? '') !== 'user') {
                return self::fail($b, $errors, 'user.id in item.<field> works only on fields of type user', 'use a user field, or compare with ==');
            }

            return self::userAtom($b, (string) $right['key'], $neg, $env, $errors);
        }
        $swapped = false;
        if (!self::isItem($left) && self::isItem($right)) {
            [$left, $right] = [$right, $left];
            $cop = self::MIRROR[$cop] ?? $cop;
            $swapped = true;
        }
        if (!self::isItem($left)) {
            return self::fail($b, $errors, 'a comparison needs an item field on one side', 'compare an item field with a value, today, now or user.id');
        }

        if ($left['kind'] === 'tax') {
            // Solo '<slug>' in item.tax.<t> e not in: il valore a sinistra.
            if (!$swapped || !in_array($cop, ['in', 'not_in'], true) || $right['kind'] !== 'lit' || !is_string($right['value']) || $right['value'] === '') {
                return self::fail($b, $errors, 'a taxonomy condition must be a slug tested with in or not in', "write '<slug>' in item.tax.<name>");
            }

            return ['k' => 'tax', 'q' => [
                'taxonomy' => $left['key'],
                'field' => 'slug',
                'terms' => [$right['value']],
                'operator' => ($cop === 'in') !== $neg ? 'IN' : 'NOT IN',
            ]];
        }
        if ($right['kind'] === 'user') {
            if ($left['kind'] === 'author') {
                return self::authorAtom($b, $cop, $right, $neg, $env, $errors);
            }
            if ($cop === 'eq' && in_array($left['kind'], ['field', 'meta'], true)) {
                return self::userAtom($b, (string) $left['key'], $neg, $env, $errors);
            }

            return self::fail($b, $errors, 'user.id compares only with == on a field, or with item.author.id', 'write item.<field> == user.id');
        }
        if ($left['kind'] === 'title') {
            return self::titleAtom($b, $cop, $right, $neg, $errors);
        }
        if ($left['kind'] === 'author') {
            return self::authorAtom($b, $cop, $right, $neg, $env, $errors);
        }
        if ($left['kind'] === 'id' || $left['kind'] === 'slug') {
            return self::idAtom($b, $left['kind'], $cop, $right, $neg, $errors);
        }
        if ($left['kind'] === 'date') {
            return self::dateAtom($b, $cop, $right, $neg, $env, $errors);
        }
        if ($left['kind'] === 'meta') {
            return self::fail($b, $errors, 'meta(item, key) compares only with user.id', 'write meta(item, key) == user.id');
        }

        $key = (string) $left['key'];
        if (!isset($fields[$key])) {
            return self::fail($b, $errors, "unknown field of the content model: $key", 'use a field of the model of this list');
        }
        if (!empty($left['time']) && ($fields[$key]['type'] ?? '') === 'date') {
            return self::fail($b, $errors, "the time filter works only on datetime fields: $key", "compare item.$key|date:'Y-m-d' on a date field");
        }

        return self::fieldAtom($b, $cop, $left['kind'] === 'day', $key, $fields[$key], $right, $neg, $env, $errors);
    }

    /**
     * @param array<string,mixed> $def
     * @param array<string,mixed> $right
     * @param list<ExprError> $errors
     * @param-out list<ExprError> $errors
     * @return array<string,mixed>|null
     */
    private static function fieldAtom(Binary $b, string $cop, bool $day, string $key, array $def, array $right, bool $neg, WhereEnv $env, array &$errors): ?array
    {
        $type = (string) ($def['type'] ?? '');
        if ($day && !in_array($type, ['date', 'datetime'], true)) {
            return self::fail($b, $errors, "the date filter works only on date and datetime fields: $key", 'compare the date or datetime field itself');
        }
        if (in_array($type, self::NO_VALUE_TYPES, true)) {
            return self::fail($b, $errors, "a $type field accepts only filled() and empty()", "write filled(item.$key) or empty(item.$key)");
        }
        if ($type === 'boolean') {
            return self::boolAtom($b, $cop, $key, $def, $right, $neg, $errors);
        }
        $isList = in_array($cop, ['in', 'not_in'], true);
        if ($type === 'select' && !empty($def['multiple'])) {
            if (!$isList || $right['kind'] !== 'lit' || !is_string($right['value'])) {
                return self::fail($b, $errors, 'a multiple select accepts only: value in item.field', "write 'value' in item.$key");
            }

            return ['k' => 'meta', 'q' => Where::fieldClause($key, ($cop === 'in') !== $neg ? 'eq' : 'neq', $right['value'], $def)];
        }
        if ($isList) {
            if ($day || $type === 'datetime' || $right['kind'] !== 'list') {
                return self::fail($b, $errors, 'in and not in need a list of values, not on datetime fields', 'write item.' . $key . " in ['a', 'b']");
            }
            $eff = $neg ? self::OPPOSITE[$cop] : $cop;

            return ['k' => 'meta', 'q' => Where::fieldClause($key, $eff, $right['value'], $def)];
        }

        $ordered = in_array($cop, self::ORDERED_OPS, true);
        if ($ordered && !in_array($type, self::ORDERED_TYPES, true)) {
            return self::fail($b, $errors, "$cop needs a number, date, datetime or time field", 'use == or != on this field');
        }
        $eff = $neg ? self::OPPOSITE[$cop] : $cop;
        $dayRef = $day || $right['kind'] === 'today' || ($right['kind'] === 'lit' && is_string($right['value']) && preg_match(self::DAY, $right['value']) === 1);

        if ($day && !$dayRef) {
            return self::fail($b, $errors, 'the day of a datetime field compares with a date or today', "write item.$key|date:'Y-m-d' == today");
        }
        if ($type === 'datetime' && $dayRef) {
            $day = $right['kind'] === 'today' ? $env->today : (string) $right['value'];
            $clause = Where::dayRange($key, $eff, $day);
        } elseif ($type === 'datetime') {
            if ($right['kind'] === 'now') {
                $value = $env->now;
            } elseif ($right['kind'] === 'lit' && is_string($right['value']) && ($t = self::timeParts($right['value'])) !== null) {
                $value = $t['date'] . 'T' . $t['hm'];
            } else {
                return self::fail($b, $errors, 'a datetime field compares with a date, a time, today or now', 'write a date, today or now');
            }
            $clause = Where::fieldClause($key, $eff, $value, $def);
        } elseif ($type === 'date') {
            if ($right['kind'] === 'today' || $right['kind'] === 'now') {
                $value = $env->today;
            } elseif ($right['kind'] === 'lit' && is_string($right['value']) && preg_match(self::DAY, $right['value']) === 1) {
                $value = $right['value'];
            } else {
                return self::fail($b, $errors, 'a date field compares with a date (Y-m-d), today or now', 'write a date (Y-m-d) or today');
            }
            $clause = Where::fieldClause($key, $eff, $value, $def);
        } else {
            if ($right['kind'] !== 'lit' || $right['value'] === null) {
                return self::fail($b, $errors, 'compare the field with a literal value', 'write a text, number or boolean value');
            }
            $clause = Where::fieldClause($key, $eff, $right['value'], $def);
        }

        if ($neg && $ordered) {
            // Un valore mancante non supera nessun confronto d'ordine: il negato lo include.
            $clause = ['relation' => 'OR', $clause, ['key' => $key, 'compare' => 'NOT EXISTS']];
        }

        return ['k' => 'meta', 'q' => $clause];
    }

    /**
     * @param array<string,mixed> $def
     * @param array<string,mixed> $right
     * @param list<ExprError> $errors
     * @param-out list<ExprError> $errors
     * @return array<string,mixed>|null
     */
    private static function boolAtom(Binary $b, string $cop, string $key, array $def, array $right, bool $neg, array &$errors): ?array
    {
        if (!in_array($cop, ['eq', 'neq'], true) || $right['kind'] !== 'lit' || !is_bool($right['value'])) {
            return self::fail($b, $errors, 'a boolean field compares only with true or false', 'write item.field == true or item.field != false');
        }
        $eff = $neg ? self::OPPOSITE[$cop] : $cop;
        if ($right['value']) {
            return ['k' => 'meta', 'q' => Where::fieldClause($key, $eff, true, $def)];
        }
        if ($eff === 'eq') {
            return ['k' => 'meta', 'q' => ['key' => $key, 'value' => '0', 'compare' => '=']];
        }

        return ['k' => 'meta', 'q' => ['relation' => 'OR', ['key' => $key, 'value' => '0', 'compare' => '!='], ['key' => $key, 'compare' => 'NOT EXISTS']]];
    }

    /**
     * Utente collegato su un campo: stessa clausola di Where::currentUserClause, con l'id dell'ambiente.
     * Negato: non tradotto. userId 0: falso.
     *
     * @param list<ExprError> $errors
     * @param-out list<ExprError> $errors
     * @return array<string,mixed>|null
     */
    private static function userAtom(Binary $b, string $key, bool $neg, WhereEnv $env, array &$errors): ?array
    {
        if ($neg) {
            return self::fail($b, $errors, 'not on user.id is not supported', 'write the positive condition: item.field == user.id');
        }
        if ($env->userId === 0) {
            return ['k' => 'const', 'v' => false];
        }

        return ['k' => 'meta', 'q' => Where::currentUserClause($key, $env->userId)];
    }

    /**
     * @param array<string,mixed> $right
     * @param list<ExprError> $errors
     * @param-out list<ExprError> $errors
     * @return array<string,mixed>|null
     */
    private static function authorAtom(Binary $b, string $cop, array $right, bool $neg, WhereEnv $env, array &$errors): ?array
    {
        if (!in_array($cop, ['eq', 'neq', 'in', 'not_in'], true)) {
            return self::fail($b, $errors, 'item.author.id accepts only == != in and not in', 'write item.author.id == user.id');
        }
        $isList = in_array($cop, ['in', 'not_in'], true);
        $isIn = in_array($cop, ['eq', 'in'], true);
        if ($right['kind'] === 'user') {
            if ($isList) {
                return self::fail($b, $errors, 'user.id is a single value', 'write item.author.id == user.id');
            }
            if ($env->userId === 0) {
                // Utente anonimo: user.id è null, il confronto è sempre falso (== e in) o vero (!= e not in).
                return ['k' => 'const', 'v' => (!$isIn) !== $neg];
            }
            $ids = [$env->userId];
        } elseif ($right['kind'] === 'lit' && !$isList && is_int($right['value'])) {
            $ids = [$right['value']];
        } elseif ($right['kind'] === 'list' && $isList && array_filter($right['value'], 'is_int') === $right['value']) {
            $ids = $right['value'];
        } else {
            return self::fail($b, $errors, 'item.author.id compares with a user id or a list of ids', 'write item.author.id == user.id');
        }

        return ['k' => 'author', 'op' => ($isIn !== $neg) ? 'in' : 'not_in', 'ids' => array_values($ids)];
    }

    /**
     * item.id: == != in not in con interi positivi, post__in o post__not_in. item.slug: solo == e in, post_name__in;
     * negato non tradotto.
     *
     * @param array<string,mixed> $right
     * @param list<ExprError> $errors
     * @param-out list<ExprError> $errors
     * @return array<string,mixed>|null
     */
    private static function idAtom(Binary $b, string $kind, string $cop, array $right, bool $neg, array &$errors): ?array
    {
        $isList = in_array($cop, ['in', 'not_in'], true);
        $isIn = in_array($cop, ['eq', 'in'], true);
        if ($kind === 'slug') {
            if ($neg || !$isIn) {
                return self::fail($b, $errors, 'item.slug accepts only == and in, not negated', "write item.slug == 'text' or item.slug in ['a', 'b']");
            }
            $ok = $isList ? $right['kind'] === 'list' && self::allStrings($right['value']) : $right['kind'] === 'lit' && is_string($right['value']) && $right['value'] !== '';
            if (!$ok) {
                return self::fail($b, $errors, 'item.slug compares with a text or a list of texts', "write item.slug == 'text'");
            }

            return ['k' => 'slug', 'slugs' => $isList ? array_values($right['value']) : [$right['value']]];
        }

        $ok = $isList
            ? $right['kind'] === 'list' && $right['value'] !== [] && array_filter($right['value'], 'is_int') === $right['value'] && min($right['value']) > 0
            : $right['kind'] === 'lit' && is_int($right['value']) && $right['value'] > 0;
        if (!$ok) {
            return self::fail($b, $errors, 'item.id compares with a positive whole number or a list of them', 'write item.id == 12 or item.id in [12, 15]');
        }
        $ids = $isList ? $right['value'] : [$right['value']];

        return ['k' => 'id', 'op' => ($isIn !== $neg) ? 'in' : 'not_in', 'ids' => array_values(array_unique($ids))];
    }

    /**
     * @param array<string,mixed> $right
     * @param list<ExprError> $errors
     * @param-out list<ExprError> $errors
     * @return array<string,mixed>|null
     */
    private static function titleAtom(Binary $b, string $cop, array $right, bool $neg, array &$errors): ?array
    {
        $isList = in_array($cop, ['in', 'not_in'], true);
        if ($isList) {
            $ok = $right['kind'] === 'list' && self::allStrings($right['value']);
        } else {
            $ok = $right['kind'] === 'lit' && is_string($right['value']);
        }
        if (!$ok) {
            return self::fail($b, $errors, 'item.title compares with a text or a list of texts', "write item.title == 'text'");
        }

        return ['k' => 'title', 'q' => ['op' => $neg ? self::OPPOSITE[$cop] : $cop, 'value' => $right['value']]];
    }

    /**
     * @param array<string,mixed> $right
     * @param list<ExprError> $errors
     * @param-out list<ExprError> $errors
     * @return array<string,mixed>|null
     */
    private static function dateAtom(Binary $b, string $cop, array $right, bool $neg, WhereEnv $env, array &$errors): ?array
    {
        if (!in_array($cop, ['eq', 'neq', 'lt', 'lte', 'gt', 'gte'], true)) {
            return self::fail($b, $errors, 'item.date accepts only == != < <= > >=', 'compare item.date with a date, today or now');
        }
        $day = null;
        $sec = null;
        if ($right['kind'] === 'today') {
            $day = $env->today;
        } elseif ($right['kind'] === 'now') {
            $sec = $env->nowSql;
        } elseif ($right['kind'] === 'lit' && is_string($right['value'])) {
            if (preg_match(self::DAY, $right['value']) === 1) {
                $day = $right['value'];
            } elseif (($t = self::timeParts($right['value'])) !== null) {
                $sec = $t['date'] . ' ' . $t['hm'] . ':' . $t['ss'];
            }
        }
        if ($day === null && $sec === null) {
            return self::fail($b, $errors, 'item.date compares with a date (Y-m-d), a date and time, today or now', 'write a date (Y-m-d) or today');
        }
        $eff = $neg ? self::OPPOSITE[$cop] : $cop;
        $lo = $day !== null ? "$day 00:00:00" : (string) $sec;
        $hi = $day !== null ? "$day 23:59:59" : (string) $sec;

        return ['k' => 'date', 'q' => self::dateClause($eff, $lo, $hi)];
    }

    /**
     * Clausola di date_query su post_date: $lo e $hi sono l'inizio e la fine del giorno, o lo stesso secondo.
     *
     * @return array<int|string,mixed>
     */
    private static function dateClause(string $op, string $lo, string $hi): array
    {
        return match ($op) {
            'eq' => ['after' => $lo, 'before' => $hi, 'inclusive' => true, 'column' => 'post_date'],
            'neq' => ['relation' => 'OR', ['before' => $lo, 'column' => 'post_date'], ['after' => $hi, 'column' => 'post_date']],
            'lt' => ['before' => $lo, 'column' => 'post_date'],
            'lte' => ['before' => $hi, 'inclusive' => true, 'column' => 'post_date'],
            'gt' => ['after' => $hi, 'column' => 'post_date'],
            default => ['after' => $lo, 'inclusive' => true, 'column' => 'post_date'],
        };
    }

    /**
     * filled(item.field), empty(item.field), filled(item.tax.<t>), empty(item.tax.<t>).
     *
     * @param array<string,array<string,mixed>> $fields
     * @param list<ExprError> $errors
     * @param-out list<ExprError> $errors
     * @return array<string,mixed>|null
     */
    private static function presence(Call $call, bool $neg, array $fields, array &$errors): ?array
    {
        $filled = ($call->name === 'filled') !== $neg;
        $arg = self::operand($call->args[0], $fields);
        if ($arg !== null && $arg['kind'] === 'tax') {
            return ['k' => 'tax', 'q' => ['taxonomy' => $arg['key'], 'operator' => $filled ? 'EXISTS' : 'NOT EXISTS']];
        }
        if ($arg === null || $arg['kind'] !== 'field' || !isset($fields[$arg['key']])) {
            return self::fail($call, $errors, 'filled() and empty() take one field of the model or item.tax.<name>', 'write filled(item.field)');
        }

        return ['k' => 'meta', 'q' => Where::fieldClause((string) $arg['key'], $filled ? 'filled' : 'empty', null, $fields[$arg['key']])];
    }

    /**
     * Operando riconosciuto: field, day, date, title, author, tax, meta, user, user_other, today, now, lit, list.
     * Null se altro. Un campo con nome puntato (item.a.b) è un campo se "a.b" è una chiave di $fields.
     *
     * @param array<string,array<string,mixed>> $fields
     * @return array<string,mixed>|null
     */
    private static function operand(Node $n, array $fields): ?array
    {
        if ($n instanceof Keyword) {
            return in_array($n->name, ['today', 'now'], true) ? ['kind' => $n->name] : null;
        }
        if ($n instanceof Literal) {
            return $n->value === null ? null : ['kind' => 'lit', 'value' => $n->value];
        }
        if ($n instanceof ListExpr) {
            $values = [];
            foreach ($n->items as $item) {
                if (!$item instanceof Literal || $item->value === null) {
                    return null;
                }
                $values[] = $item->value;
            }

            return ['kind' => 'list', 'value' => $values];
        }
        if ($n instanceof Filter && $n->name === 'date' && count($n->args) === 1 && $n->args[0] instanceof Literal) {
            $inner = self::operand($n->subject, $fields);
            $format = $n->args[0]->value;
            if ($inner === null || $inner['kind'] !== 'field') {
                return null;
            }
            if ($format === 'Y-m-d') {
                return ['kind' => 'day', 'key' => $inner['key']];
            }

            // 'Y-m-d\TH:i' sul campo datetime è il campo stesso; sul campo date è rifiutato in comparison().
            return $format === 'Y-m-d\TH:i' ? $inner + ['time' => true] : null;
        }
        if ($n instanceof Call && $n->name === 'meta' && count($n->args) === 2) {
            $object = $n->args[0];
            $key = $n->args[1];
            if ($object instanceof Root && $object->name === 'item' && $key instanceof Literal && is_string($key->value) && $key->value !== '') {
                return ['kind' => 'meta', 'key' => $key->value];
            }

            return null;
        }
        if (!$n instanceof Member) {
            return null;
        }
        $object = $n->object;
        if ($object instanceof Root && $object->name === 'user') {
            return ['kind' => $n->name === 'id' ? 'user' : 'user_other'];
        }
        if ($object instanceof Root && $object->name === 'item') {
            return match ($n->name) {
                'title' => ['kind' => 'title'],
                'date' => ['kind' => 'date'],
                'author' => ['kind' => 'author'],
                'id' => ['kind' => 'id'],
                'slug' => ['kind' => 'slug'],
                default => ['kind' => 'field', 'key' => $n->name],
            };
        }
        if ($object instanceof Member && $object->object instanceof Root && $object->object->name === 'item') {
            return match ($object->name) {
                'author' => $n->name === 'id' ? ['kind' => 'author'] : null,
                'tax' => ['kind' => 'tax', 'key' => $n->name],
                'field' => ['kind' => 'field', 'key' => $n->name],
                default => isset($fields[$object->name . '.' . $n->name]) ? ['kind' => 'field', 'key' => $object->name . '.' . $n->name] : null,
            };
        }

        return null;
    }

    /** @param array<string,mixed> $operand */
    private static function isItem(array $operand): bool
    {
        return in_array($operand['kind'], self::ITEM_KINDS, true);
    }

    /** @return array{date: string, hm: string, ss: string}|null data e ora (con o senza secondi) del formato Y-m-d H:i[:s] o Y-m-d\TH:i. */
    private static function timeParts(string $value): ?array
    {
        if (preg_match(self::TIME, $value, $m) !== 1) {
            return null;
        }

        return ['date' => $m[1], 'hm' => $m[2], 'ss' => $m[3] ?? '00'];
    }

    /** @param array<mixed> $values */
    private static function allStrings(array $values): bool
    {
        return $values !== [] && array_filter($values, 'is_string') === $values;
    }

    /** @param array{today: bool, now: bool, user: bool} $out */
    private static function scan(Node $n, array &$out): void
    {
        if ($n instanceof Keyword && ($n->name === 'today' || $n->name === 'now')) {
            $out[$n->name] = true;
        }
        if ($n instanceof Root && $n->name === 'user') {
            $out['user'] = true;
        }
        if ($n instanceof Binary) {
            self::scan($n->left, $out);
            self::scan($n->right, $out);
        } elseif ($n instanceof Unary) {
            self::scan($n->operand, $out);
        } elseif ($n instanceof Member || $n instanceof Index || $n instanceof Spread) {
            self::scan($n->object, $out);
        } elseif ($n instanceof Filter) {
            self::scan($n->subject, $out);
            foreach ($n->args as $arg) {
                self::scan($arg, $out);
            }
        } elseif ($n instanceof Call) {
            foreach ($n->args as $arg) {
                self::scan($arg, $out);
            }
        } elseif ($n instanceof ListExpr) {
            foreach ($n->items as $item) {
                self::scan($item, $out);
            }
        }
    }
}
