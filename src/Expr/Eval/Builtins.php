<?php

declare(strict_types=1);

namespace Nucleo\Expr\Eval;

use Nucleo\Expr\DataReader;
use Nucleo\Expr\Entity;
use Nucleo\Expr\Library;
use Nucleo\Expr\Limits;
use Nucleo\Expr\Option;

defined('ABSPATH') || exit;

/**
 * Implementazione di Library::FUNCTIONS e Library::FILTERS (docs/contracts/expr.md, «Funzioni e filtri»).
 * Dati inattesi diventano null, mai eccezioni. \LogicException solo per nomi sconosciuti, numero di argomenti sbagliato
 * o argomenti letterali non validi.
 */
final class Builtins
{
    /** @param list<mixed> $args */
    public static function call(string $name, array $args, DataReader $r): mixed
    {
        if (!isset(Library::FUNCTIONS[$name])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
            throw new \LogicException(sprintf('Expr: unknown function "%s".', $name));
        }
        self::checkArity($name, Library::FUNCTIONS[$name]['args'], count($args));

        // L'ultimo ramo è refs: i nomi sono già stati controllati contro Library::FUNCTIONS.
        return match ($name) {
            'count' => self::countItems($args[0]),
            'sum' => self::sumItems($args[0]),
            'filled' => self::filled($args[0]),
            'empty' => !self::filled($args[0]),
            'join' => self::joinTexts($args[0], self::literal($args[1] ?? ', '), $r),
            'first' => self::firstItem($args[0]),
            'matching' => self::matchingItems($args[0], $args[1], $r),
            // Condizione vera se piena, come and/or; senza terzo argomento il ramo falso è null.
            'if' => self::filled($args[0]) ? $args[1] : ($args[2] ?? null),
            'meta' => self::meta($args[0], self::literal($args[1]), $r),
            'param' => self::param($args[0], $r),
            default => self::refsTo($args[0], array_slice($args, 1), $r),
        };
    }

    /** param('nome'): il parametro GET della richiesta; il nome è lettera minuscola, cifra, '_' o '-', fino a 40 caratteri. */
    private static function param(mixed $name, DataReader $r): ?string
    {
        if (!is_string($name) || preg_match('/^[a-z0-9_-]{1,40}$/', $name) !== 1) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
            throw new \LogicException('Expr: "param" takes a name of 1 to 40 lowercase letters, digits, "_" or "-".');
        }

        return $r->param($name);
    }

    /** @param list<mixed> $args argomenti senza il soggetto */
    public static function filter(string $name, mixed $subject, array $args, DataReader $r): mixed
    {
        if (!isset(Library::FILTERS[$name])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
            throw new \LogicException(sprintf('Expr: unknown filter "%s".', $name));
        }
        self::checkArity($name, array_slice(Library::FILTERS[$name]['args'], 1), count($args));
        self::checkLiterals($name, $args);

        // Soggetto vuoto restituito com'è, tranne che per default.
        if ($name !== 'default' && ($subject === null || $subject === '')) {
            return $subject;
        }

        // L'ultimo ramo è default: i nomi sono già stati controllati contro Library::FILTERS.
        return match ($name) {
            'date' => self::date($subject, $args),
            'lower', 'upper', 'capitalize', 'template', 'truncate', 'slice', 'urlencode' => self::textFilter($name, $subject, $args, $r),
            'map' => self::map($subject, $args[0], $r),
            'plural' => self::plural($subject, $args),
            default => self::blank($subject) ? self::literal($args[0]) : $subject,
        };
    }

    /**
     * Numero dei contenuti pubblicati che puntano al contenuto indicato o, senza secondo argomento, a quello corrente,
     * senza il tetto di refs() (count(refs(...))). Argomento non valido o contenuto assente: 0.
     *
     * @param mixed ...$rest il secondo argomento di refs(), se c'è
     */
    public static function countRefs(mixed $arg, DataReader $r, mixed ...$rest): int
    {
        $parts = self::refsParts($arg);
        if ($parts === null) {
            return 0;
        }
        $target = self::refsTarget($rest, $r);
        if (!$target instanceof Entity) {
            return 0;
        }

        return $r->countReferrers($target, $parts[0], $parts[1]);
    }

    /** Null, testo vuoto o di soli spazi, lista vuota: la stessa regola per filled, ?? e default. */
    public static function blank(mixed $v): bool
    {
        return $v === null || $v === [] || (is_string($v) && trim($v) === '');
    }

    /** Non vuoto e diverso da false. */
    public static function filled(mixed $v): bool
    {
        return !self::blank($v) && $v !== false;
    }

    /**
     * @param list<mixed> $sig firma degli argomenti da Library: il suffisso '?' rende facoltativo
     */
    private static function checkArity(string $name, array $sig, int $count): void
    {
        $max = count($sig);
        $min = count(array_filter($sig, static fn (string $type): bool => !str_ends_with($type, '?')));
        if ($count < $min || $count > $max) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
            throw new \LogicException(sprintf('Expr: "%s" takes %d to %d arguments, got %d.', $name, $min, $max, $count));
        }
    }

    /**
     * Gli argomenti letterali del filtro sono scalari; la mappa di map è un array; il numero di truncate è un intero da 1.
     *
     * @param list<mixed> $args
     */
    private static function checkLiterals(string $name, array $args): void
    {
        if ($name === 'map') {
            if (!is_array($args[0])) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
                throw new \LogicException('Expr: "map" takes a literal map.');
            }

            return;
        }
        if ($name === 'truncate' && (!is_int($args[0]) || $args[0] < 1)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
            throw new \LogicException('Expr: "truncate" takes a whole number from 1.');
        }
        foreach ($args as $arg) {
            self::literal($arg);
        }
    }

    /** Argomento letterale come stringa; valori non scalari sono un errore. */
    private static function literal(mixed $v): string
    {
        if (!is_scalar($v)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
            throw new \LogicException('Expr: literal argument must be a scalar.');
        }

        return (string) $v;
    }

    /** sum([a, b]): somma dei numeri della lista; i valori nulli valgono 0 (es. una collection assente). */
    private static function sumItems(mixed $v): int|float|null
    {
        if ($v === null) {
            return 0;
        }
        if (!is_array($v) || !array_is_list($v)) {
            return null;
        }
        $total = 0;
        foreach ($v as $item) {
            if (is_int($item) || is_float($item)) {
                $total += $item;
            } elseif ($item !== null) {
                return null;
            }
        }

        return $total;
    }

    private static function countItems(mixed $v): ?int
    {
        if ($v === null) {
            return 0;
        }
        if (is_array($v) && array_is_list($v)) {
            return count($v);
        }

        return null;
    }

    private static function joinTexts(mixed $v, string $separator, DataReader $r): ?string
    {
        if (!is_array($v) || !array_is_list($v)) {
            return null;
        }
        $texts = [];
        $length = 0;
        $spread = 0;
        foreach ($v as $item) {
            // Gli scalari della lista restano tutti; le entità si leggono solo fino a MAX_SPREAD.
            if ($item instanceof Entity && ++$spread > Limits::MAX_SPREAD) {
                continue;
            }
            $text = Stringify::text($item, $r);
            if ($text === '') {
                continue;
            }
            $length += strlen($text) + ($texts === [] ? 0 : strlen($separator));
            if ($length > Stringify::MAX_TEXT) {
                return null;
            }
            $texts[] = $text;
        }

        return implode($separator, $texts);
    }

    private static function firstItem(mixed $v): mixed
    {
        if (!is_array($v) || !array_is_list($v)) {
            return null;
        }

        return $v[0] ?? null;
    }

    /**
     * Elementi della lista il cui testo contiene almeno una parola del testo cercato (2+ caratteri), senza maiuscole né
     * accenti. Testo senza parole: nessun elemento. Lista assente o non lista: null.
     *
     * @return list<mixed>|null
     */
    private static function matchingItems(mixed $v, mixed $query, DataReader $r): ?array
    {
        if (!is_array($v) || !array_is_list($v)) {
            return null;
        }
        $words = self::searchWords(is_string($query) ? $query : '');
        if ($words === []) {
            return [];
        }

        $matches = [];
        $spread = 0;
        foreach ($v as $item) {
            // Come joinTexts: le entità si leggono solo fino a MAX_SPREAD.
            if ($item instanceof Entity && ++$spread > Limits::MAX_SPREAD) {
                continue;
            }
            $text = self::foldText(Stringify::text($item, $r));
            foreach ($words as $word) {
                if (str_contains($text, $word)) {
                    $matches[] = $item;
                    break;
                }
            }
        }

        return $matches;
    }

    /**
     * Parole di 2+ caratteri del testo cercato, senza maiuscole né accenti.
     * @return list<string>
     */
    private static function searchWords(string $query): array
    {
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', self::foldText($query), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strlen($word, 'UTF-8') >= 2) {
                $words[] = $word;
            }
        }

        return $words;
    }

    /** Minuscole e senza accenti: remove_accents di WordPress, altrimenti una tabella di lettere accentate latine. */
    private static function foldText(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        if (function_exists('remove_accents')) {
            return remove_accents($lower);
        }

        // Lettere accentate latine scritte come escape: il sorgente resta ASCII.
        return strtr($lower, [
            "\u{e0}" => 'a', "\u{e1}" => 'a', "\u{e2}" => 'a', "\u{e3}" => 'a', "\u{e4}" => 'a', "\u{e5}" => 'a',
            "\u{e8}" => 'e', "\u{e9}" => 'e', "\u{ea}" => 'e', "\u{eb}" => 'e',
            "\u{ec}" => 'i', "\u{ed}" => 'i', "\u{ee}" => 'i', "\u{ef}" => 'i',
            "\u{f2}" => 'o', "\u{f3}" => 'o', "\u{f4}" => 'o', "\u{f5}" => 'o', "\u{f6}" => 'o',
            "\u{f9}" => 'u', "\u{fa}" => 'u', "\u{fb}" => 'u', "\u{fc}" => 'u',
            "\u{e7}" => 'c',
            "\u{f1}" => 'n',
            "\u{fd}" => 'y', "\u{ff}" => 'y',
        ]);
    }

    /**
     * @param array<mixed> $rest
     * @return list<Entity>
     */
    private static function refsTo(mixed $arg, array $rest, DataReader $r): array
    {
        $parts = self::refsParts($arg);
        if ($parts === null) {
            return [];
        }
        $target = self::refsTarget($rest, $r);
        if (!$target instanceof Entity) {
            return [];
        }

        return array_slice($r->referrers($target, $parts[0], $parts[1]), 0, Limits::MAX_SPREAD);
    }

    /** meta(proprietario, 'chiave'): il campo 'meta:chiave' di un contenuto o di un utente; con altro proprietario null. */
    private static function meta(mixed $owner, string $key, DataReader $r): mixed
    {
        if (!$owner instanceof Entity) {
            return null;
        }

        return $r->field($owner, 'meta:' . $key);
    }

    /** Il contenuto di cui leggere i riferimenti: il secondo argomento di refs() se c'è, anche null; altrimenti quello corrente. */
    /** @param array<mixed> $rest */
    private static function refsTarget(array $rest, DataReader $r): mixed
    {
        return $rest === [] ? $r->root('post') : $rest[0];
    }

    /**
     * Tipo e campo di un argomento 'tipo.campo' di refs(): esattamente due parti non vuote.
     * Null se l'argomento non è una stringa valida.
     *
     * @return array{string,string}|null
     */
    private static function refsParts(mixed $arg): ?array
    {
        if (!is_string($arg)) {
            return null;
        }
        $parts = explode('.', $arg);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        return [$parts[0], $parts[1]];
    }

    /** @param list<mixed> $args */
    private static function date(mixed $subject, array $args): ?string
    {
        $tz = wp_timezone();
        $date = Compare::date($subject, $tz);
        if ($date === null) {
            return null;
        }
        $format = (string) ($args[0] ?? '');
        if ($format === '') {
            $format = (string) get_option('date_format');
        }
        $text = wp_date($format, $date->getTimestamp(), $tz);

        return $text === false ? null : $text;
    }

    /** @param list<mixed> $args */
    private static function textFilter(string $name, mixed $subject, array $args, DataReader $r): ?string
    {
        // Una lista non è testo; ogni altro valore diventa testo come in Stringify, senza tag HTML.
        if (is_array($subject) && array_is_list($subject)) {
            return null;
        }
        $source = Stringify::text($subject, $r);
        // Oltre il tetto il risultato sarebbe null comunque: si evita di ripulire un testo enorme.
        if (strlen($source) > Stringify::MAX_TEXT) {
            return null;
        }
        $text = Stringify::plain($source);

        return match ($name) {
            'lower' => mb_strtolower($text, 'UTF-8'),
            'upper' => mb_strtoupper($text, 'UTF-8'),
            'capitalize' => mb_strtoupper(mb_substr($text, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($text, 1, null, 'UTF-8'),
            'template' => self::fill((string) $args[0], $text),
            'truncate' => self::truncate($text, (int) $args[0]),
            'slice' => mb_substr($text, (int) $args[0], isset($args[1]) ? (int) $args[1] : null, 'UTF-8'),
            'urlencode' => rawurlencode($text),
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
            default => throw new \LogicException(sprintf('Expr: text filter "%s" is not implemented.', $name)),
        };
    }

    /** Sostituisce {value} nel modello; null se il risultato supererebbe Stringify::MAX_TEXT byte. */
    /**
     * Template di un parametro dell'URL: ogni {value} segue "?chiave=" o "&chiave=" (page:ricerca?p_q={value}).
     * Lì il valore va codificato con urlencode: un & o uno spazio del valore romperebbe la query.
     */
    public static function queryTemplate(string $form): bool
    {
        $count = substr_count($form, '{value}');

        return $count > 0 && preg_match_all('/[?&][A-Za-z0-9_.~%-]+=\{value\}/', $form) === $count;
    }

    private static function fill(string $form, string $value): ?string
    {
        $count = substr_count($form, '{value}');
        $length = strlen($form) - $count * strlen('{value}') + $count * strlen($value);
        if ($length > Stringify::MAX_TEXT) {
            return null;
        }

        return str_replace('{value}', $value, $form);
    }

    /** Al più $n caratteri, $n compreso il '…' finale; il testo più corto di $n resta com'è. */
    private static function truncate(string $text, int $n): string
    {
        if (mb_strlen($text, 'UTF-8') <= $n) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $n - 1, 'UTF-8')) . '…';
    }

    /** @param array<string,mixed> $map */
    private static function map(mixed $subject, array $map, DataReader $r): mixed
    {
        $keys = match (true) {
            is_bool($subject) => [$subject ? 'true' : 'false'],
            $subject instanceof Option => [$subject->value, $subject->label],
            default => [Stringify::text($subject, $r)],
        };
        foreach ($keys as $key) {
            if (array_key_exists($key, $map)) {
                return $map[$key];
            }
        }

        return null;
    }

    /** @param list<mixed> $args uno, altri, zero facoltativo */
    private static function plural(mixed $subject, array $args): ?string
    {
        $n = self::number($subject);
        if ($n === null) {
            return null;
        }
        $form = match (true) {
            $n == 0 => $args[2] ?? $args[1],
            abs($n) == 1 => $args[0],
            default => $args[1],
        };

        return self::fill(self::literal($form), Stringify::text($n));
    }

    /** Numero da un valore: int, float o stringa numerica. */
    private static function number(mixed $v): int|float|null
    {
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        if (is_string($v) && is_numeric($v)) {
            return $v + 0;
        }

        return null;
    }
}
