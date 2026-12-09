<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/**
 * Un errore di un'espressione, con la posizione nella stringa (offset in byte, end escluso).
 * code: uno dei codici elencati in docs/contracts/expr.md. message in inglese; fix: cosa scrivere.
 */
final class ExprError
{
    public function __construct(
        public readonly string $code,
        public readonly string $message,
        public readonly int $start,
        public readonly int $end,
        public readonly ?string $fix = null,
    ) {
    }
}
