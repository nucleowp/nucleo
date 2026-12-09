<?php

declare(strict_types=1);

namespace Nucleo\Expr\Ast;

defined('ABSPATH') || exit;

/** Chiamata di una funzione di Library::FUNCTIONS. */
final class Call extends Node
{
    public function __construct(
        public readonly string $name,
        /** @var list<Node> */
        public readonly array $args,
        int $start,
        int $end,
    ) {
        parent::__construct($start, $end);
    }
}
