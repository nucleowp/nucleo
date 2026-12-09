<?php

declare(strict_types=1);

namespace Nucleo\Expr\Check;

use Nucleo\Expr\ExprError;
use Nucleo\Expr\Type;

defined('ABSPATH') || exit;

/** Esito del controllo dei tipi: tipo inferito ed errori, nell'ordine in cui compaiono nella stringa. */
final class CheckResult
{
    /** @param list<ExprError> $errors */
    public function __construct(
        public readonly Type $type,
        public readonly array $errors = [],
    ) {
    }

    public function ok(): bool
    {
        return $this->errors === [];
    }
}
