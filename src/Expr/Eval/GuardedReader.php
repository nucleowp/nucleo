<?php

declare(strict_types=1);

namespace Nucleo\Expr\Eval;

use Nucleo\Expr\DataReader;
use Nucleo\Expr\Entity;
use Nucleo\Expr\ExprError;
use Nucleo\Expr\ExprException;
use Nucleo\Expr\Limits;

defined('ABSPATH') || exit;

/**
 * Involucro del DataReader per una valutazione: conta le chiamate (oltre Limits::MAX_READS lancia
 * expr_too_costly) e risponde da sé ai nomi con '_' iniziale in qualunque segmento, senza chiamare il lettore.
 */
final class GuardedReader implements DataReader
{
    private int $calls = 0;

    public function __construct(private readonly DataReader $inner)
    {
    }

    /** Il lettore già protetto resta lo stesso: un solo conteggio per valutazione. */
    public static function wrap(DataReader $reader): self
    {
        return $reader instanceof self ? $reader : new self($reader);
    }

    public function calls(): int
    {
        return $this->calls;
    }

    /** Vero se un segmento del nome, separato da '.', inizia con '_'. */
    public static function isProtected(string $name): bool
    {
        foreach (explode('.', $name) as $segment) {
            if (str_starts_with($segment, '_')) {
                return true;
            }
        }

        return false;
    }

    public function root(string $name): mixed
    {
        if (self::isProtected($name)) {
            return null;
        }
        $this->tick();

        return $this->inner->root($name);
    }

    public function field(Entity $owner, string $name): mixed
    {
        if (self::isProtected($name)) {
            return null;
        }
        $this->tick();

        return $this->inner->field($owner, $name);
    }

    public function referrers(Entity $target, string $postType, string $field): array
    {
        if (self::isProtected($postType) || self::isProtected($field)) {
            return [];
        }
        $this->tick();

        return array_slice($this->inner->referrers($target, $postType, $field), 0, Limits::MAX_SPREAD);
    }

    public function countReferrers(Entity $target, string $postType, string $field): int
    {
        if (self::isProtected($postType) || self::isProtected($field)) {
            return 0;
        }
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
        if (self::isProtected($name)) {
            return null;
        }
        $this->tick();

        return $this->inner->param($name);
    }

    private function tick(): void
    {
        ++$this->calls;
        if ($this->calls > Limits::MAX_READS) {
            $error = new ExprError(
                'expr_too_costly',
                sprintf('The expression reads data more than %d times. Use [n] instead of [*], or fewer relations.', Limits::MAX_READS),
                0,
                0
            );
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
            throw new ExprException($error);
        }
    }
}
