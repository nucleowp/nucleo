<?php

declare(strict_types=1);

namespace Nucleo\Expr\Ast;

defined('ABSPATH') || exit;

/** Negazione: op è sempre not. */
final class Unary extends Node
{
    public function __construct(
        public readonly string $op,
        public readonly Node $operand,
        int $start,
        int $end,
    ) {
        parent::__construct($start, $end);
    }
}
