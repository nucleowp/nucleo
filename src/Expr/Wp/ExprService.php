<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp;

defined('ABSPATH') || exit;

use Nucleo\Expr\ExprException;
use Nucleo\Schema\ValidationError;

/**
 * Facciata del linguaggio per il resto del plugin. Implementazione: WpExprService (E1),
 * istanza da Expr::service(). Contratto: docs/contracts/expr-integration.md.
 */
interface ExprService
{
    /**
     * Analizza e controlla i tipi con lo Scope del punto; verifica che il tipo vada bene per la destinazione.
     * $path è il JSON Pointer della chiave expr: diventa il path di ogni ValidationError (con span).
     *
     * @return list<ValidationError>
     */
    public function check(string $source, ScopeContext $scope, Destination $dest, string $path): array;

    /**
     * Come check, poi pianifica le letture e, se costante, calcola il valore.
     *
     * @throws ExprException se l'espressione non è valida (il primo errore)
     */
    public function compile(string $source, ScopeContext $scope, Destination $dest): CompiledExpr;

    /**
     * Traduce una forma vecchia con LegacyTranslator.
     * kind: bind, when, where, fieldCondition, orderBy.
     *
     * @return array{expr:?string,kind:string,reason:?string} kind: ok, gap, invalid
     */
    public function translate(string $kind, mixed $legacy, ScopeContext $scope): array;

    /**
     * Valuta un albero salvato (Codec::fromArray). Non lancia: un errore dà null.
     *
     * @param array<string,mixed> $ast
     */
    public function evaluate(array $ast, RuntimeContext $ctx): mixed;

    /**
     * Valuta e converte in testo, senza escape: lo fa chi stampa il testo. Non lancia: un errore dà ''.
     *
     * @param array<string,mixed> $ast
     */
    public function text(array $ast, RuntimeContext $ctx): string;

    /**
     * Valuta e vero solo se il risultato è true. Non lancia: un errore dà false.
     *
     * @param array<string,mixed> $ast
     */
    public function holds(array $ast, RuntimeContext $ctx): bool;

    /**
     * Valuta, converte in testo e fa l'escape secondo $dest->escape. Non lancia: un errore dà ''.
     *
     * @param array<string,mixed> $ast
     */
    public function render(array $ast, RuntimeContext $ctx, Destination $dest): string;
}
