<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/** Valore di un campo select: confronti e map provano prima value, poi label; come testo vale label. */
final class Option
{
    public function __construct(
        public readonly string $value,
        public readonly string $label,
    ) {
    }
}
