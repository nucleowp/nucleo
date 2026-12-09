<?php

declare(strict_types=1);

namespace Nucleo\Expr\Ast;

defined('ABSPATH') || exit;

/** Letterale: testo, numero, booleano o null. */
final class Literal extends Node
{
    public function __construct(
        public readonly string|int|float|bool|null $value,
        int $start,
        int $end,
    ) {
        parent::__construct($start, $end);
    }
}
