<?php

declare(strict_types=1);

namespace Nucleo\Expr\Parse;

defined('ABSPATH') || exit;

/**
 * Token di un'espressione. kind: ident, keyword, string, number, op, eof.
 * start ed end: offset in byte nella stringa, end escluso.
 */
final class Token
{
    public function __construct(
        public readonly string $kind,
        public readonly string|int|float|null $value,
        public readonly int $start,
        public readonly int $end,
    ) {
    }
}
