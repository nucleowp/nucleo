<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/** Lanciata dal parser per un errore di sintassi o un limite superato. */
final class ExprException extends \RuntimeException
{
    public function __construct(public readonly ExprError $error)
    {
        parent::__construct($error->message);
    }
}
