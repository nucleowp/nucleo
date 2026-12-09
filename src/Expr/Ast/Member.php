<?php

declare(strict_types=1);

namespace Nucleo\Expr\Ast;

defined('ABSPATH') || exit;

/** Membro: object.name. */
final class Member extends Node
{
    public function __construct(
        public readonly Node $object,
        public readonly string $name,
        int $start,
        int $end,
    ) {
        parent::__construct($start, $end);
    }
}
