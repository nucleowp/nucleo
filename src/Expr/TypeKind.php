<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/** Tipi del linguaggio di espressioni. Vedi docs/contracts/expr.md, sezione Tipi. */
enum TypeKind: string
{
    case Text = 'text';
    case Html = 'html';
    case Number = 'number';
    case Boolean = 'boolean';
    case Date = 'date';
    case DateTime = 'datetime';
    case Url = 'url';
    case Image = 'image';
    case File = 'file';
    case Ref = 'ref';
    case Term = 'term';
    case User = 'user';
    case Option = 'option';
    case Row = 'row';
    case Map = 'map';
    case Null = 'null';
    case Any = 'any';
    case List = 'list';
}
