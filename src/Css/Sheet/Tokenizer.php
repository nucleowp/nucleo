<?php

declare(strict_types=1);

namespace Nucleo\Css\Sheet;

defined('ABSPATH') || exit;

/**
 * Tokenizer CSS secondo CSS Syntax Level 3 (§4). Lavora sui byte UTF-8: i byte >= 0x80 sono caratteri di nome, la
 * colonna conta i caratteri (i byte di continuazione non avanzano). Ogni token porta il proprio testo sorgente in raw,
 * quindi la concatenazione dei raw restituisce l'input. Nessun input viene riscritto: NUL compreso.
 */
final class Tokenizer
{
    private const REPLACEMENT = "\xEF\xBF\xBD";

    private const PUNCTUATION = [
        '[' => Token::LBRACKET,
        ']' => Token::RBRACKET,
        '(' => Token::LPAREN,
        ')' => Token::RPAREN,
        '{' => Token::LBRACE,
        '}' => Token::RBRACE,
        ',' => Token::COMMA,
        ':' => Token::COLON,
        ';' => Token::SEMICOLON,
    ];

    private readonly int $len;
    private int $pos = 0;
    private int $line = 1;
    private int $column = 1;
    /** @var list<Token> */
    private array $tokens = [];

    private function __construct(private readonly string $src)
    {
        $this->len = strlen($src);
    }

    /** @return list<Token> */
    public static function tokenize(string $css): array
    {
        $tokenizer = new self($css);
        while ($tokenizer->pos < $tokenizer->len) {
            $tokenizer->consumeToken();
        }
        return $tokenizer->tokens;
    }

    private function consumeToken(): void
    {
        $start = $this->pos;
        $c = $this->at($start);

        if ($this->isWhitespace($c)) {
            while ($this->isWhitespace($this->at($this->pos))) {
                $this->pos++;
            }
            $this->emit(Token::WHITESPACE, $start);
            return;
        }
        if ($c === '"' || $c === "'") {
            $this->consumeString($start, $c);
            return;
        }
        if (isset(self::PUNCTUATION[$c])) {
            $this->pos++;
            $this->emit(self::PUNCTUATION[$c], $start);
            return;
        }
        if ($this->startsNumber($start)) {
            $this->consumeNumeric($start);
            return;
        }
        if ($c === '-' && $this->at($start + 1) === '-' && $this->at($start + 2) === '>') {
            $this->pos += 3;
            $this->emit(Token::CDC, $start);
            return;
        }
        if ($c === '<' && $this->at($start + 1) === '!' && $this->at($start + 2) === '-' && $this->at($start + 3) === '-') {
            $this->pos += 4;
            $this->emit(Token::CDO, $start);
            return;
        }
        if ($c === '/' && $this->at($start + 1) === '*') {
            $this->consumeComment($start);
            return;
        }
        if ($c === '#') {
            $this->pos++;
            if ($this->isName($this->at($this->pos)) || $this->startsEscape($this->pos)) {
                $this->emit(Token::HASH, $start, $this->consumeName());
            } else {
                $this->emit(Token::DELIM, $start);
            }
            return;
        }
        if ($c === '@') {
            $this->pos++;
            if ($this->startsIdent($this->pos)) {
                $this->emit(Token::AT_KEYWORD, $start, $this->consumeName());
            } else {
                $this->emit(Token::DELIM, $start);
            }
            return;
        }
        if ($this->startsIdent($start)) {
            $this->consumeIdentLike($start);
            return;
        }
        $this->pos++;
        $this->emit(Token::DELIM, $start);
    }

    private function consumeIdentLike(int $start): void
    {
        $name = $this->consumeName();
        if ($this->at($this->pos) !== '(') {
            $this->emit(Token::IDENT, $start, $name);
            return;
        }
        $this->pos++;
        if (strtolower($name) === 'url' && !$this->quoteAfterSpaces($this->pos)) {
            $this->consumeUrl($start);
            return;
        }
        $this->emit(Token::FUNCTION, $start, $name);
    }

    /** url( seguito da apice (anche dopo spazi) è una function; il resto è un url. */
    private function quoteAfterSpaces(int $i): bool
    {
        while ($this->isWhitespace($this->at($i))) {
            $i++;
        }
        $c = $this->at($i);
        return $c === '"' || $c === "'";
    }

    /** Il '(' di url( è già consumato. */
    private function consumeUrl(int $start): void
    {
        while ($this->isWhitespace($this->at($this->pos))) {
            $this->pos++;
        }
        $value = '';
        while (true) {
            $c = $this->at($this->pos);
            if ($c === '') {
                $this->emit(Token::URL, $start, $value);
                return;
            }
            if ($c === ')') {
                $this->pos++;
                $this->emit(Token::URL, $start, $value);
                return;
            }
            if ($this->isWhitespace($c)) {
                while ($this->isWhitespace($this->at($this->pos))) {
                    $this->pos++;
                }
                $n = $this->at($this->pos);
                if ($n === ')') {
                    $this->pos++;
                }
                if ($n === '' || $n === ')') {
                    $this->emit(Token::URL, $start, $value);
                    return;
                }
                break;
            }
            if ($c === '"' || $c === "'" || $c === '(' || $this->isNonPrintable($c)) {
                break;
            }
            if ($c === '\\') {
                if (!$this->startsEscape($this->pos)) {
                    break;
                }
                $value .= $this->consumeEscape();
                continue;
            }
            $value .= $c;
            $this->pos++;
        }
        $this->consumeBadUrlRemnants();
        $this->emit(Token::BAD_URL, $start, $value);
    }

    /** Scarta il resto di un url non valido fino a ')' incluso o alla fine. */
    private function consumeBadUrlRemnants(): void
    {
        while (true) {
            $c = $this->at($this->pos);
            if ($c === '') {
                return;
            }
            if ($c === ')') {
                $this->pos++;
                return;
            }
            if ($this->startsEscape($this->pos)) {
                $this->consumeEscape();
                continue;
            }
            $this->pos++;
        }
    }

    private function consumeString(int $start, string $quote): void
    {
        $this->pos++;
        $value = '';
        while (true) {
            $c = $this->at($this->pos);
            if ($c === '') {
                $this->emit(Token::STRING, $start, $value);
                return;
            }
            if ($c === $quote) {
                $this->pos++;
                $this->emit(Token::STRING, $start, $value);
                return;
            }
            if ($this->isNewline($c)) {
                $this->emit(Token::BAD_STRING, $start, $value);
                return;
            }
            if ($c === '\\') {
                $n = $this->at($this->pos + 1);
                if ($n === '') {
                    $this->pos++;
                } elseif ($this->isNewline($n)) {
                    // continuazione di riga: l'a capo (CRLF compreso) non entra nel valore
                    $this->pos += ($n === "\r" && $this->at($this->pos + 2) === "\n") ? 3 : 2;
                } else {
                    $value .= $this->consumeEscape();
                }
                continue;
            }
            $value .= $c;
            $this->pos++;
        }
    }

    private function consumeComment(int $start): void
    {
        $close = strpos($this->src, '*/', $start + 2);
        if ($close === false) {
            $this->pos = $this->len;
            $this->emit(Token::COMMENT, $start, substr($this->src, $start + 2), '', true);
            return;
        }
        $this->pos = $close + 2;
        $this->emit(Token::COMMENT, $start, substr($this->src, $start + 2, $close - $start - 2));
    }

    private function consumeNumeric(int $start): void
    {
        $number = $this->consumeNumber();
        if ($this->startsIdent($this->pos)) {
            $this->emit(Token::DIMENSION, $start, $number, $this->consumeName());
        } elseif ($this->at($this->pos) === '%') {
            $this->pos++;
            $this->emit(Token::PERCENTAGE, $start, $number);
        } else {
            $this->emit(Token::NUMBER, $start, $number);
        }
    }

    /** Consuma un numero (§4.3.12) e ne restituisce il testo sorgente. */
    private function consumeNumber(): string
    {
        $start = $this->pos;
        if ($this->at($this->pos) === '+' || $this->at($this->pos) === '-') {
            $this->pos++;
        }
        $this->skipDigits();
        if ($this->at($this->pos) === '.' && $this->isDigit($this->at($this->pos + 1))) {
            $this->pos += 2;
            $this->skipDigits();
        }
        $e = $this->at($this->pos);
        if ($e === 'e' || $e === 'E') {
            $sign = $this->at($this->pos + 1);
            $skip = ($sign === '+' || $sign === '-') ? 2 : 1;
            if ($this->isDigit($this->at($this->pos + $skip))) {
                $this->pos += $skip;
                $this->skipDigits();
            }
        }
        return substr($this->src, $start, $this->pos - $start);
    }

    private function skipDigits(): void
    {
        while ($this->isDigit($this->at($this->pos))) {
            $this->pos++;
        }
    }

    /** Consuma un nome (§4.3.11) e restituisce il valore con gli escape risolti. */
    private function consumeName(): string
    {
        $name = '';
        while (true) {
            $c = $this->at($this->pos);
            if ($this->isName($c)) {
                $name .= $c;
                $this->pos++;
            } elseif ($this->startsEscape($this->pos)) {
                $name .= $this->consumeEscape();
            } else {
                return $name;
            }
        }
    }

    /**
     * Consuma un escape (§4.3.7). pos punta al backslash; restituisce il carattere decodificato in UTF-8.
     */
    private function consumeEscape(): string
    {
        $this->pos++;
        $c = $this->at($this->pos);
        if ($c === '') {
            return self::REPLACEMENT;
        }
        if (!$this->isHex($c)) {
            $len = $this->charLength($c);
            $char = substr($this->src, $this->pos, $len);
            $this->pos += $len;
            return $char;
        }
        $hex = '';
        while (strlen($hex) < 6 && $this->isHex($this->at($this->pos))) {
            $hex .= $this->at($this->pos);
            $this->pos++;
        }
        if ($this->at($this->pos) === "\r" && $this->at($this->pos + 1) === "\n") {
            $this->pos += 2;
        } elseif ($this->isWhitespace($this->at($this->pos))) {
            $this->pos++;
        }
        $code = (int) hexdec($hex);
        if ($code === 0 || ($code >= 0xD800 && $code <= 0xDFFF) || $code > 0x10FFFF) {
            return self::REPLACEMENT;
        }
        return self::utf8($code);
    }

    private function startsEscape(int $i): bool
    {
        return $this->at($i) === '\\' && !$this->isNewline($this->at($i + 1));
    }

    /** §4.3.10: would start an identifier, a '-' seguito da nome, '--' o escape valido. */
    private function startsIdent(int $i): bool
    {
        $c = $this->at($i);
        if ($c === '-') {
            $n = $this->at($i + 1);
            return $this->isNameStart($n) || $n === '-' || $this->startsEscape($i + 1);
        }
        return $this->isNameStart($c) || $this->startsEscape($i);
    }

    private function startsNumber(int $i): bool
    {
        $c = $this->at($i);
        if ($c === '+' || $c === '-') {
            $n = $this->at($i + 1);
            return $this->isDigit($n) || ($n === '.' && $this->isDigit($this->at($i + 2)));
        }
        if ($c === '.') {
            return $this->isDigit($this->at($i + 1));
        }
        return $this->isDigit($c);
    }

    /** Il byte in posizione i, o '' oltre la fine. */
    private function at(int $i): string
    {
        return $i < $this->len ? $this->src[$i] : '';
    }

    private function isDigit(string $c): bool
    {
        return $c !== '' && ord($c) >= 0x30 && ord($c) <= 0x39;
    }

    private function isHex(string $c): bool
    {
        return $this->isDigit($c) || ($c !== '' && strpos('abcdefABCDEF', $c) !== false);
    }

    private function isNameStart(string $c): bool
    {
        if ($c === '') {
            return false;
        }
        $o = ord($c);
        return ($o >= 0x41 && $o <= 0x5A) || ($o >= 0x61 && $o <= 0x7A) || $o === 0x5F || $o >= 0x80;
    }

    private function isName(string $c): bool
    {
        return $this->isNameStart($c) || $this->isDigit($c) || $c === '-';
    }

    private function isNewline(string $c): bool
    {
        return $c === "\n" || $c === "\r" || $c === "\f";
    }

    private function isWhitespace(string $c): bool
    {
        return $c === ' ' || $c === "\t" || $this->isNewline($c);
    }

    private function isNonPrintable(string $c): bool
    {
        if ($c === '') {
            return false;
        }
        $o = ord($c);
        return $o <= 0x08 || $o === 0x0B || ($o >= 0x0E && $o <= 0x1F) || $o === 0x7F;
    }

    private function charLength(string $c): int
    {
        $o = ord($c);
        if ($o < 0x80) {
            return 1;
        }
        if ($o < 0xE0) {
            return 2;
        }
        return $o < 0xF0 ? 3 : 4;
    }

    private static function utf8(int $code): string
    {
        // ogni byte è mascherato con & 0xFF: il valore non cambia per i code point validi, e i tipi restano 0..255
        if ($code < 0x80) {
            return chr($code & 0xFF);
        }
        if ($code < 0x800) {
            return chr((0xC0 | ($code >> 6)) & 0xFF) . chr((0x80 | ($code & 0x3F)) & 0xFF);
        }
        if ($code < 0x10000) {
            return chr((0xE0 | ($code >> 12)) & 0xFF) . chr((0x80 | (($code >> 6) & 0x3F)) & 0xFF)
                . chr((0x80 | ($code & 0x3F)) & 0xFF);
        }
        return chr((0xF0 | ($code >> 18)) & 0xFF) . chr((0x80 | (($code >> 12) & 0x3F)) & 0xFF)
            . chr((0x80 | (($code >> 6) & 0x3F)) & 0xFF) . chr((0x80 | ($code & 0x3F)) & 0xFF);
    }

    /**
     * Aggiunge il token che va da start a pos. value null vale il raw. Poi avanza line e column sul raw.
     */
    private function emit(string $type, int $start, ?string $value = null, string $unit = '', bool $unterminated = false): void
    {
        $raw = substr($this->src, $start, $this->pos - $start);
        $this->tokens[] = new Token($type, $value ?? $raw, $raw, $this->line, $this->column, $unit, $unterminated);
        $this->advance($raw);
    }

    /** \r\n conta come un solo a capo; \r, \n e \f vanno a capo. */
    private function advance(string $raw): void
    {
        $len = strlen($raw);
        for ($i = 0; $i < $len; $i++) {
            $c = $raw[$i];
            if ($c === "\n" || $c === "\f" || ($c === "\r" && ($raw[$i + 1] ?? '') !== "\n")) {
                $this->line++;
                $this->column = 1;
            } elseif ($c !== "\r" && (ord($c) & 0xC0) !== 0x80) {
                $this->column++;
            }
        }
    }
}
