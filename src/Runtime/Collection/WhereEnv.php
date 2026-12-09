<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Runtime\Viewer;

/**
 * Valori della richiesta che un where {expr} legge: today, now e user.id. Tutti nel fuso del sito.
 * today: Y-m-d. now: Y-m-d\TH:i (formato dei campi datetime del modello). nowSql: Y-m-d H:i:s (post_date).
 * userId: 0 per un visitatore anonimo.
 */
final class WhereEnv
{
    public function __construct(
        public readonly string $today,
        public readonly string $now,
        public readonly string $nowSql,
        public readonly int $userId,
    ) {
    }

    public static function fromWordPress(): self
    {
        return new self(current_time('Y-m-d'), current_time('Y-m-d\TH:i'), current_time('mysql'), Viewer::id());
    }
}
