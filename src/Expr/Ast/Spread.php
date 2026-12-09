<?php

declare(strict_types=1);

namespace Nucleo\Expr\Ast;

defined('ABSPATH') || exit;

/** object[*]: i membri seguenti si applicano a ogni elemento. */
final class Spread extends Node
{
    public function __construct(
        public readonly Node $object,
        int $start,
        int $end,
    ) {
        parent::__construct($start, $end);
    }
}
