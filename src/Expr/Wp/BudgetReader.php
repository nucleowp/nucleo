<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp;

defined('ABSPATH') || exit;

use Nucleo\Expr\DataReader;
use Nucleo\Expr\Entity;
use Nucleo\Expr\ExprError;
use Nucleo\Expr\ExprException;
use Nucleo\Expr\Limits;

/** Decoratore di DataReader: conta le letture e si ferma oltre il budget. Il contatore è condiviso da tutte le valutazioni di un'istanza di servizio. */
final class BudgetReader implements DataReader
{
    private const MAX_CALLS = Limits::MAX_READS * 20;

    /** Contatore condiviso (riferimento), incrementato a ogni lettura. */
    private int $calls;

    public function __construct(private readonly DataReader $inner, int &$calls)
    {
        $this->calls = &$calls;
    }

    public function root(string $name): mixed
    {
        $this->tick();

        return $this->inner->root($name);
    }

    public function field(Entity $owner, string $name): mixed
    {
        $this->tick();

        return $this->inner->field($owner, $name);
    }

    public function referrers(Entity $target, string $postType, string $field): array
    {
        $this->tick();

        return $this->inner->referrers($target, $postType, $field);
    }

    public function countReferrers(Entity $target, string $postType, string $field): int
    {
        $this->tick();

        return $this->inner->countReferrers($target, $postType, $field);
    }

    public function now(): \DateTimeImmutable
    {
        $this->tick();

        return $this->inner->now();
    }

    public function param(string $name): ?string
    {
        $this->tick();

        return $this->inner->param($name);
    }

    private function tick(): void
    {
        ++$this->calls;
        if ($this->calls > self::MAX_CALLS) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new ExprException(new ExprError('expr_too_costly', 'The expression reads too much data', 0, 0));
        }
    }
}
