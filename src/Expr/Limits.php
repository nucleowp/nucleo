<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/** Limiti del linguaggio. Il parser applica i primi tre, il controllo dei tipi MAX_HOPS, il valutatore MAX_SPREAD, MAX_READS e di nuovo MAX_DEPTH. */
final class Limits
{
    /** Lunghezza massima della stringa, in byte. */
    public const MAX_LENGTH = 500;
    /** Nodi massimi dell'albero. */
    public const MAX_NODES = 120;
    /** Profondità massima di annidamento dell'albero. */
    public const MAX_DEPTH = 24;
    /** Salti massimi tra relazioni (Ref, refs()) in un'espressione. */
    public const MAX_HOPS = 2;
    /** Elementi massimi letti da [*] e da refs(). */
    public const MAX_SPREAD = 30;
    /** Chiamate massime a DataReader in una valutazione (oltre: expr_too_costly). */
    public const MAX_READS = 300;
    /** Costo di pagina oltre il quale il motore qualità segnala un avviso (Plan\ReadPlan::cost). */
    public const PAGE_COST_WARN = 200;
}
