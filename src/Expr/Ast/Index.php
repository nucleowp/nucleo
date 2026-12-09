<?php

declare(strict_types=1);

namespace Nucleo\Expr\Ast;

defined('ABSPATH') || exit;

/** Indice: object[index], index >= 0. */
final class Index extends Node
{
    public function __construct(
        public readonly Node $object,
        public readonly int $index,
        int $start,
        int $end,
    ) {
        parent::__construct($start, $end);
    }
}
