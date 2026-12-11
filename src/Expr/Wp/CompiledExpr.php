<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp;

defined('ABSPATH') || exit;

/**
 * Un'espressione controllata e compilata al salvataggio. Contratto: docs/contracts/expr-integration.md.
 * ast: Codec::toArray. type: Type::name(). deps: chiavi di _nucleo_dep (bind:<sorgente>:<campo>).
 * constant: non legge dati; value è il valore già calcolato (solo se constant).
 * pageOnly: legge solo il contenuto stesso (post, author, acf, metabox, jetengine) e il sito, senza relazioni, refs(), today o now. Su una
 * pagina il valore cambia solo quando cambia la pagina: il compilatore lo scrive al salvataggio (P1 dell'ADR-012).
 * live: legge param() o la radice collection; il valore cambia a ogni richiesta, quindi il compilatore lo marca (@live).
 */
final class CompiledExpr
{
    /**
     * @param array<string,mixed> $ast
     * @param list<string>        $deps
     */
    public function __construct(
        public readonly string $source,
        public readonly array $ast,
        public readonly string $type,
        public readonly int $cost,
        public readonly array $deps,
        public readonly bool $constant = false,
        public readonly mixed $value = null,
        public readonly bool $pageOnly = false,
        public readonly bool $live = false,
    ) {
    }
}
