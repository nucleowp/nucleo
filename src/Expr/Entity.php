<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/**
 * Valore a runtime di un contenuto, termine, utente, media o riga di ripetitore.
 * kind: 'post'|'term'|'user'|'media'|'row'|'site'. id: 0 per row e site. row: valori grezzi della riga (solo kind row).
 */
final class Entity
{
    /** @param array<string,mixed> $row */
    public function __construct(
        public readonly string $kind,
        public readonly int $id,
        public readonly array $row = [],
    ) {
    }
}
