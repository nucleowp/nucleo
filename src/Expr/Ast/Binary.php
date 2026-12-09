<?php

declare(strict_types=1);

namespace Nucleo\Expr\Ast;

defined('ABSPATH') || exit;

/** Operatore binario: == != < <= > >= in, not in, and, or, ??. */
final class Binary extends Node
{
    public function __construct(
        public readonly string $op,
        public readonly Node $left,
        public readonly Node $right,
        int $start,
        int $end,
    ) {
        parent::__construct($start, $end);
    }
}
