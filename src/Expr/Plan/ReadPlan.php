<?php

declare(strict_types=1);

namespace Nucleo\Expr\Plan;

defined('ABSPATH') || exit;

/**
 * Letture stimate di un'espressione: percorsi letti (unici, nell'ordine di apparizione), hop e costo (vedi Limits).
 * constant: l'espressione non legge dati (nessuna radice, nessuna keyword, nessun refs()).
 * keywords: l'espressione usa today o now, che cambiano da una richiesta all'altra.
 */
final class ReadPlan
{
    /**
     * @param list<string> $paths
     */
    public function __construct(
        public readonly array $paths,
        public readonly int $hops,
        public readonly int $cost,
        public readonly bool $constant,
        public readonly bool $keywords = false,
    ) {
    }

    public function isConstant(): bool
    {
        return $this->constant;
    }
}
