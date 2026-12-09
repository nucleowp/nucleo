<?php

declare(strict_types=1);

namespace Nucleo\Expr\Ast;

defined('ABSPATH') || exit;

/** Lista [a, b]. */
final class ListExpr extends Node
{
    public function __construct(
        /** @var list<Node> */
        public readonly array $items,
        int $start,
        int $end,
    ) {
        parent::__construct($start, $end);
    }
}
