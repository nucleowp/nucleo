<?php

declare(strict_types=1);

namespace Nucleo\Expr\Legacy;

defined('ABSPATH') || exit;

/**
 * Una forma vecchia non diventa un'espressione. INVALID: la forma non è valida (il validatore la rifiuta o il runtime
 * la ignora). GAP: la forma è valida ma il linguaggio non la esprime ancora (docs/contracts/expr-legacy-gap.md).
 * Il messaggio è in inglese e dice cosa manca.
 */
final class Untranslatable extends \RuntimeException
{
    public const INVALID = 'invalid';
    public const GAP = 'gap';

    /** @param self::INVALID|self::GAP $kind */
    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }

    public static function invalid(string $message): self
    {
        return new self(self::INVALID, $message);
    }

    public static function gap(string $message): self
    {
        return new self(self::GAP, $message);
    }
}
