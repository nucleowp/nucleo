<?php

declare(strict_types=1);

namespace Nucleo\Expr\Legacy;

defined('ABSPATH') || exit;

/** Letterali e nomi della grammatica di docs/contracts/expr.md, scritti in modo che la stringa non cambi senso. */
final class Lit
{
    /** Parole riservate: non possono essere un nome dopo il punto. */
    public const KEYWORDS = ['and', 'or', 'not', 'in', 'true', 'false', 'null', 'today', 'now'];

    /** Testo tra apici singoli; \ diventa \\ e ' diventa \'. */
    public static function string(string $value): string
    {
        return "'" . strtr($value, ['\\' => '\\\\', "'" => "\\'"]) . "'";
    }

    /** Letterale di uno scalare o null. @throws Untranslatable INVALID per un float non finito o con esponente */
    public static function scalar(string|int|float|bool|null $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_string($value)) {
            return self::string($value);
        }
        if (!is_finite($value)) {
            throw Untranslatable::invalid('an infinite or NaN number has no literal');
        }

        // json_encode dà la forma più corta che torna uguale (2.0 resta con la frazione, cioè float). Con esponente (1.0e+25) non è un letterale.
        $text = (string) wp_json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
        if (str_contains($text, 'e')) {
            throw Untranslatable::invalid('a float with an exponent has no literal');
        }

        return $text;
    }

    /**
     * ['a', 1, true].
     *
     * @param array<mixed> $items valori in ordine, chiavi ignorate
     * @throws Untranslatable INVALID se un elemento non è scalare
     */
    public static function list(array $items): string
    {
        $parts = [];
        foreach ($items as $item) {
            if ($item !== null && !is_scalar($item)) {
                throw Untranslatable::invalid('a list item is not a scalar');
            }
            $parts[] = self::scalar($item);
        }

        return '[' . implode(', ', $parts) . ']';
    }

    /**
     * {'k': 'v', '1': 2}; ogni chiave diventa testo.
     *
     * @param array<mixed> $map
     * @throws Untranslatable INVALID se un valore non è scalare o null
     */
    public static function map(array $map): string
    {
        $parts = [];
        foreach ($map as $key => $value) {
            if ($value !== null && !is_scalar($value)) {
                throw Untranslatable::invalid('a map value is not a scalar');
            }
            $parts[] = self::string((string) $key) . ': ' . self::scalar($value);
        }

        return '{' . implode(', ', $parts) . '}';
    }

    /** true se il nome è un IDENT ([a-z_][a-z0-9_]*) e non una parola riservata. */
    public static function ident(string $name): bool
    {
        return preg_match('/^[a-z_][a-z0-9_]*$/D', $name) === 1 && !in_array($name, self::KEYWORDS, true);
    }
}
