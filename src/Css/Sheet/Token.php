<?php

declare(strict_types=1);

namespace Nucleo\Css\Sheet;

defined('ABSPATH') || exit;

/**
 * Token del CSS secondo CSS Syntax Level 3 (§4). value è il valore decodificato (escape risolti): nome per ident,
 * function (senza "("), at-keyword (senza "@"), hash (senza "#"); testo per string e url; il carattere per delim;
 * il numero come stringa per number, percentage e dimension. unit solo per dimension, decodificata.
 * raw è il testo sorgente esatto del token. line e column partono da 1 (colonna in caratteri UTF-8).
 */
final class Token
{
    public const IDENT = 'ident';
    public const FUNCTION = 'function';
    public const AT_KEYWORD = 'at-keyword';
    public const HASH = 'hash';
    public const STRING = 'string';
    public const BAD_STRING = 'bad-string';
    public const URL = 'url';
    public const BAD_URL = 'bad-url';
    public const DELIM = 'delim';
    public const NUMBER = 'number';
    public const PERCENTAGE = 'percentage';
    public const DIMENSION = 'dimension';
    public const WHITESPACE = 'whitespace';
    public const CDO = 'cdo';
    public const CDC = 'cdc';
    public const COLON = 'colon';
    public const SEMICOLON = 'semicolon';
    public const COMMA = 'comma';
    public const LBRACKET = '[';
    public const RBRACKET = ']';
    public const LPAREN = '(';
    public const RPAREN = ')';
    public const LBRACE = '{';
    public const RBRACE = '}';
    /** Commento completo; unterminated true se manca la chiusura. */
    public const COMMENT = 'comment';

    public function __construct(
        public readonly string $type,
        public readonly string $value,
        public readonly string $raw,
        public readonly int $line,
        public readonly int $column,
        public readonly string $unit = '',
        public readonly bool $unterminated = false,
    ) {
    }
}
