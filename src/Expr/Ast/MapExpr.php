<?php

declare(strict_types=1);

namespace Nucleo\Expr\Ast;

defined('ABSPATH') || exit;

/** Mappa {'chiave': valore}. */
final class MapExpr extends Node
{
    public function __construct(
        /** @var array<string,Node> */
        public readonly array $entries,
        int $start,
        int $end,
    ) {
        parent::__construct($start, $end);
    }
}
