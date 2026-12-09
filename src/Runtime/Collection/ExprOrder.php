<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Expr\ExprException;
use Nucleo\Expr\Parse\Parser;
use Nucleo\Expr\Wp\Destination;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Schema\ValidationError;

/**
 * settings.orderBy di nc/query e nc/collection: [{expr, dir}], al massimo MAX voci. expr è un solo percorso:
 * item.date, item.title, item.menu_order o item.<campo> di tipo number, date, text o select.
 * Accanto restano validi orderby e then. Contratto: docs/contracts/expr-integration.md, decisione 6.
 */
final class ExprOrder
{
    public const MAX = 3;

    /**
     * Errori di settings.orderBy; $path punta a settings/orderBy. Nessun errore se orderBy manca.
     *
     * @param array<string,mixed> $settings settings interi del nodo (servono orderby e then)
     * @param array<string,array<string,mixed>> $fields campi del modello del tipo elencato, per chiave
     * @return list<ValidationError>
     */
    public static function errors(array $settings, string $postType, array $fields, string $path): array
    {
        if (!array_key_exists('orderBy', $settings) || $settings['orderBy'] === null) {
            return [];
        }

        // Il Normalizer riempie i default: orderby "date" e then "" non sono forma vecchia.
        $legacyOrderby = $settings['orderby'] ?? '';
        if (($legacyOrderby !== '' && $legacyOrderby !== 'date') || ($settings['then'] ?? '') !== '') {
            return [new ValidationError(
                $path,
                'settings.orderBy cannot be combined with orderby or then.',
                null,
                [],
                'Use either orderBy or orderby/then, not both.',
                ExprWhere::MIXED,
            )];
        }

        $raw = $settings['orderBy'];
        if (!is_array($raw) || !array_is_list($raw)) {
            return [new ValidationError(
                $path,
                'settings.orderBy must be a list of {expr, dir}.',
                $raw,
                [],
                'Write orderBy as a list of {"expr": "item.<field>", "dir": "asc"} objects.',
                'invalid_orderby',
            )];
        }

        if (count($raw) > self::MAX) {
            return [new ValidationError(
                $path,
                sprintf('settings.orderBy accepts at most %d entries.', self::MAX),
                count($raw),
                [],
                sprintf('Keep at most %d entries in orderBy.', self::MAX),
                'invalid_orderby',
            )];
        }

        $errors = [];
        foreach ($raw as $i => $entry) {
            $entryPath = "$path/$i";
            if (!is_array($entry)) {
                $errors[] = new ValidationError(
                    $entryPath,
                    'Each orderBy entry must be an object {expr, dir}.',
                    $entry,
                    [],
                    'Write the entry as {"expr": "item.<field>", "dir": "asc"}.',
                    'invalid_orderby',
                );
                continue;
            }
            if (array_diff(array_keys($entry), ['expr', 'dir']) !== [] || count($entry) !== 2) {
                $errors[] = new ValidationError(
                    $entryPath,
                    'An orderBy entry has only the keys "expr" and "dir".',
                    array_keys($entry),
                    ['expr', 'dir'],
                    'Write the entry as {"expr": "item.<field>", "dir": "asc"}.',
                    ExprWhere::MIXED,
                );
                continue;
            }

            $dir = $entry['dir'];
            if (!in_array($dir, ['asc', 'desc'], true)) {
                $errors[] = new ValidationError(
                    "$entryPath/dir",
                    'orderBy dir must be "asc" or "desc".',
                    $dir,
                    ['asc', 'desc'],
                    'Use "asc" or "desc".',
                    'invalid_orderby',
                );
            }

            $expr = $entry['expr'];
            if (!is_string($expr) || $expr === '') {
                $errors[] = new ValidationError(
                    "$entryPath/expr",
                    'orderBy expr must be a path such as item.title.',
                    $expr,
                    [],
                    'Write expr as a path such as "item.title" or "item.<field>".',
                    'invalid_orderby',
                );
                continue;
            }

            $exprPath = "$entryPath/expr";
            $found = Expr::service()->check($expr, ItemScope::where($postType), Destination::for('orderBy'), $exprPath);
            if ($found !== []) {
                array_push($errors, ...$found);
                continue;
            }

            if (self::keyOf($expr, $fields) === null) {
                $errors[] = new ValidationError(
                    $exprPath,
                    'orderBy expr must be item.date, item.title, item.menu_order or a number, date, text or select field of item.',
                    $expr,
                    ['item.date', 'item.title', 'item.menu_order'],
                    'Use item.date, item.title, item.menu_order or item.<field> of type number, date, text or select.',
                    'invalid_orderby',
                );
            }
        }

        return $errors;
    }

    /**
     * Voci valide di orderBy nella forma delle chiavi vecchie: key "date", "title", "menu_order" o "field:<chiave>",
     * dir "asc" o "desc". Le voci non valide si scartano; al massimo MAX. [] se orderBy manca o non è una lista.
     *
     * @param array<string,array<string,mixed>> $fields
     * @return list<array{key: string, dir: string}>
     */
    public static function parse(mixed $raw, array $fields): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return [];
        }

        $keys = [];
        foreach ($raw as $entry) {
            if (count($keys) >= self::MAX) {
                break;
            }
            if (!is_array($entry) || array_diff(array_keys($entry), ['expr', 'dir']) !== [] || count($entry) !== 2) {
                continue;
            }
            $dir = $entry['dir'];
            $expr = $entry['expr'];
            if (!in_array($dir, ['asc', 'desc'], true) || !is_string($expr) || $expr === '') {
                continue;
            }
            $key = self::keyOf($expr, $fields);
            if ($key !== null) {
                $keys[] = ['key' => $key, 'dir' => $dir];
            }
        }

        return $keys;
    }

    /**
     * Argomenti di WP_Query per le voci di parse(): orderby come mappa chiave => ASC|DESC, con 'date' => 'DESC'
     * in coda se la data non c'è già; meta: clausole nominate di CollectionQuery::orderMetaClause per i campi.
     *
     * @param list<array{key: string, dir: string}> $keys
     * @param array<string,array<string,mixed>> $fields
     * @return array{orderby: array<string,string>, meta: list<array<int|string,mixed>>}
     */
    public static function args(array $keys, array $fields): array
    {
        $names = ['nc_order', 'nc_then', 'nc_order_2'];
        $orderby = [];
        $meta = [];
        foreach ($keys as $i => $entry) {
            $dir = strtoupper($entry['dir']);
            if (str_starts_with($entry['key'], 'field:')) {
                $name = substr($entry['key'], 6);
                $clause = $names[$i] ?? 'nc_order_' . ($i + 1);
                $orderby[$clause] = $dir;
                $meta[] = CollectionQuery::orderMetaClause($name, $fields[$name] ?? null, $clause);
            } else {
                $orderby[$entry['key']] = $dir;
            }
        }
        if (!array_key_exists('date', $orderby)) {
            $orderby['date'] = 'DESC';
        }

        return ['orderby' => $orderby, 'meta' => $meta];
    }

    /**
     * Chiave delle chiavi vecchie per un'espressione di orderBy, o null se non è un percorso ammesso.
     *
     * @param array<string,array<string,mixed>> $fields
     */
    private static function keyOf(string $expr, array $fields): ?string
    {
        try {
            (new Parser())->parse($expr);
        } catch (ExprException) {
            return null;
        }

        if (preg_match('/^item\.(date|title|menu_order)$/', $expr, $m) === 1) {
            return $m[1];
        }
        $name = null;
        if (preg_match('/^item\.(?:field\.)?([A-Za-z_][A-Za-z0-9_]*)$/', $expr, $m) === 1) {
            $name = $m[1];
        } elseif (preg_match("/^item\\['([A-Za-z_][A-Za-z0-9_]*)'\\]$/", $expr, $m) === 1) {
            $name = $m[1];
        }
        if ($name === null) {
            return null;
        }

        $type = $fields[$name]['type'] ?? null;

        return in_array($type, ['number', 'date', 'text', 'select'], true) ? 'field:' . $name : null;
    }
}
