<?php

declare(strict_types=1);

namespace Nucleo\Expr\Parse;

defined('ABSPATH') || exit;

use Nucleo\Expr\ExprError;
use Nucleo\Expr\ExprException;

/** Divide un'espressione in token. Lavora sui byte: nessuna regex sull'input. */
final class Lexer
{
    private const KEYWORDS = ['and', 'or', 'not', 'in', 'true', 'false', 'null', 'today', 'now'];
    /** @var list<string> */
    private const TWO_CHAR_OPS = ['==', '!=', '<=', '>=', '??'];
    /** @var list<string> */
    private const ONE_CHAR_OPS = ['|', '(', ')', '[', ']', '{', '}', ',', ':', '.', '*', '<', '>'];

    /**
     * @return list<Token>
     */
    public static function tokenize(string $source): array
    {
        $tokens = [];
        $length = strlen($source);
        $i = 0;
        while (true) {
            while ($i < $length && self::isSpace(ord($source[$i]))) {
                $i++;
            }
            if ($i >= $length) {
                $tokens[] = new Token('eof', null, $length, $length);

                return $tokens;
            }

            $char = $source[$i];
            $code = ord($char);

            if (self::isWordStart($code)) {
                $end = $i;
                while ($end < $length && self::isWordChar(ord($source[$end]))) {
                    $end++;
                }
                $word = substr($source, $i, $end - $i);
                if ($code === 95) {
                    self::fail("Names cannot start with '_': protected data cannot be read", $i, $end);
                }
                $lower = strtolower($word);
                if ($word !== $lower) {
                    self::fail("Identifier '$word' must be lowercase: write '$lower'", $i, $end, $lower);
                }
                $kind = in_array($word, self::KEYWORDS, true) ? 'keyword' : 'ident';
                $tokens[] = new Token($kind, $word, $i, $end);
                $i = $end;
                continue;
            }

            if (self::isDigit($code) || ($code === 45 && $i + 1 < $length && self::isDigit(ord($source[$i + 1])))) {
                $start = $i;
                $negative = $code === 45;
                if ($negative) {
                    $i++;
                }
                $digitsStart = $i;
                while ($i < $length && self::isDigit(ord($source[$i]))) {
                    $i++;
                }
                $digits = substr($source, $digitsStart, $i - $digitsStart);
                if ($i + 1 < $length && $source[$i] === '.' && self::isDigit(ord($source[$i + 1]))) {
                    $i++;
                    while ($i < $length && self::isDigit(ord($source[$i]))) {
                        $i++;
                    }
                    $value = (float) substr($source, $start, $i - $start);
                    if (!is_finite($value)) {
                        self::fail(
                            "Number '" . self::shortText(substr($source, $start, $i - $start)) . "' is too large: the limit is about 1.8e308",
                            $start,
                            $i,
                        );
                    }
                    $tokens[] = new Token('number', $value, $start, $i);
                    continue;
                }
                if (self::exceedsInt($digits, $negative)) {
                    self::fail(
                        "Number '" . self::shortText(substr($source, $start, $i - $start)) . "' is too large: the limit is " . PHP_INT_MAX,
                        $start,
                        $i,
                    );
                }
                $tokens[] = new Token('number', (int) substr($source, $start, $i - $start), $start, $i);
                continue;
            }

            if ($code === 45) {
                self::fail("There is no subtraction: '-' must be directly followed by a number", $i, $i + 1);
            }

            if ($code === 39 || $code === 34) {
                $start = $i;
                $value = '';
                $i++;
                while (true) {
                    if ($i >= $length) {
                        self::fail("The string is not closed: add a closing $char", $start, $length);
                    }
                    $c = $source[$i];
                    if ($c === $char) {
                        break;
                    }
                    if ($c === '\\' && $i + 1 < $length) {
                        $next = $source[$i + 1];
                        if ($next !== "'" && $next !== '"' && $next !== '\\') {
                            self::fail(
                                'Unknown escape in the string: only \' \" and \\ are allowed',
                                $start,
                                min($length, $i + 2),
                            );
                        }
                        $value .= $next;
                        $i += 2;
                        continue;
                    }
                    $value .= $c;
                    $i++;
                }
                $i++;
                $tokens[] = new Token('string', $value, $start, $i);
                continue;
            }

            $pair = substr($source, $i, 2);
            if (in_array($pair, self::TWO_CHAR_OPS, true)) {
                $tokens[] = new Token('op', $pair, $i, $i + 2);
                $i += 2;
                continue;
            }
            if ($pair === '||') {
                self::fail("'||' is not an operator: write 'or'", $i, $i + 2, 'or');
            }
            if ($pair === '&&') {
                self::fail("'&&' is not an operator: write 'and'", $i, $i + 2, 'and');
            }
            if ($char === '=') {
                self::fail("'=' is not a comparison: write '=='", $i, $i + 1, '==');
            }
            if ($char === '!') {
                self::fail("'!' is not an operator: write 'not'", $i, $i + 1, 'not');
            }
            if (in_array($char, self::ONE_CHAR_OPS, true)) {
                $tokens[] = new Token('op', $char, $i, $i + 1);
                $i++;
                continue;
            }

            $size = self::charSize($code);
            self::fail("Unexpected character '" . substr($source, $i, $size) . "'", $i, $i + $size);
        }
    }

    private static function fail(string $message, int $start, int $end, ?string $fix = null): never
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
        throw new ExprException(new ExprError('expr_syntax', $message, $start, $end, $fix));
    }

    private static function isSpace(int $code): bool
    {
        return $code === 32 || $code === 9 || $code === 10 || $code === 13;
    }

    private static function isDigit(int $code): bool
    {
        return $code >= 48 && $code <= 57;
    }

    private static function isWordStart(int $code): bool
    {
        return ($code >= 97 && $code <= 122) || ($code >= 65 && $code <= 90) || $code === 95;
    }

    private static function isWordChar(int $code): bool
    {
        return self::isWordStart($code) || self::isDigit($code);
    }

    /** Lunghezza in byte del carattere UTF-8 che inizia con $code. */
    private static function charSize(int $code): int
    {
        if ($code >= 0xF0) {
            return 4;
        }
        if ($code >= 0xE0) {
            return 3;
        }
        if ($code >= 0xC0) {
            return 2;
        }

        return 1;
    }

    /** Testo di un numero nei messaggi: al massimo 20 byte, poi '…'. */
    private static function shortText(string $text): string
    {
        return strlen($text) > 20 ? substr($text, 0, 20) . '…' : $text;
    }

    /** Il limite negativo è una cifra più alta: -9223372036854775808 è PHP_INT_MIN. */
    private static function exceedsInt(string $digits, bool $negative): bool
    {
        $significant = ltrim($digits, '0');
        $max = $negative ? '9223372036854775808' : (string) PHP_INT_MAX;

        return strlen($significant) > strlen($max)
            || (strlen($significant) === strlen($max) && strcmp($significant, $max) > 0);
    }
}
