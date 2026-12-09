<?php

declare(strict_types=1);

namespace Nucleo\Expr\Ast;

defined('ABSPATH') || exit;

/** today o now. */
final class Keyword extends Node
{
    public function __construct(
        public readonly string $name,
        int $start,
        int $end,
    ) {
        parent::__construct($start, $end);
    }
}
