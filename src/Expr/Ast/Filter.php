<?php

declare(strict_types=1);

namespace Nucleo\Expr\Ast;

defined('ABSPATH') || exit;

/** Filtro di Library::FILTERS applicato a subject. args: solo Literal o MapExpr di Literal. */
final class Filter extends Node
{
    public function __construct(
        public readonly Node $subject,
        public readonly string $name,
        /** @var list<Node> */
        public readonly array $args,
        int $start,
        int $end,
    ) {
        parent::__construct($start, $end);
    }
}
