<?php

declare(strict_types=1);

namespace Nucleo\Expr\Ast;

defined('ABSPATH') || exit;

/** Nodo dell'albero di un'espressione. start ed end: offset in byte nella stringa, end escluso. Vedi docs/contracts/expr.md. */
abstract class Node
{
    public function __construct(public readonly int $start, public readonly int $end)
    {
    }
}
