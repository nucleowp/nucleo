<?php

declare(strict_types=1);

namespace Nucleo\Expr\Legacy;

defined('ABSPATH') || exit;

use Nucleo\Expr\Scope;

/**
 * Traduce le forme vecchie (bind, visibility.when, settings.where, when dei campi di nc/native-form, orderby) in una
 * stringa expr equivalente (ADR-012, docs/contracts/expr.md, parte C). Null se la forma non è valida o il linguaggio
 * non la esprime ancora: lastReason() e lastKind() dicono perché.
 *
 * Restano fuori dall'espressione e l'integrazione li passa a parte, come oggi:
 * - fallback del bind: testo della destinazione usato quando il risultato è vuoto ('' o null), dopo le trasformazioni;
 * - escape e token del bind: li decide il compilatore dalla destinazione;
 * - order (asc, desc) e thenOrder di un ordinamento.
 */
final class LegacyTranslator
{
    private ?Untranslatable $last = null;

    private readonly Typing $typing;

    /** Lo Scope del documento: dà i tipi dei campi per i letterali e il controllo finale di ogni stringa. */
    public function __construct(Scope $scope)
    {
        $this->typing = new Typing($scope);
    }

    /** @param array<mixed> $bind */
    public function bind(array $bind): ?string
    {
        return $this->attempt(fn (): string => BindTranslator::translate($bind, $this->typing));
    }

    /**
     * Visibilità: lista di condizioni unite in AND, o una sola condizione.
     *
     * @param array<mixed> $when
     */
    public function when(array $when): ?string
    {
        return $this->attempt(fn (): string => ConditionTranslator::when($when, $this->typing));
    }

    /**
     * settings.where di nc/query e nc/collection.
     *
     * @param array<mixed> $where
     */
    public function where(array $where): ?string
    {
        return $this->attempt(fn (): string => ConditionTranslator::where($where, $this->typing));
    }

    /**
     * when di un campo di nc/native-form.
     *
     * @param array<mixed> $when
     */
    public function fieldCondition(array $when): ?string
    {
        return $this->attempt(fn (): string => ConditionTranslator::fieldCondition($when, $this->typing));
    }

    /** orderby o then di nc/query e nc/collection. */
    public function orderBy(string $orderby): ?string
    {
        return $this->attempt(fn (): string => ConditionTranslator::orderBy($orderby, $this->typing));
    }

    /** Perché l'ultima traduzione ha dato null; null se è riuscita. */
    public function lastReason(): ?string
    {
        return $this->last?->getMessage();
    }

    /** Untranslatable::INVALID o Untranslatable::GAP per l'ultima traduzione fallita; null se è riuscita. */
    public function lastKind(): ?string
    {
        return $this->last?->kind;
    }

    /** @param callable(): string $translate */
    private function attempt(callable $translate): ?string
    {
        $this->last = null;
        try {
            return $this->typing->verify($translate());
        } catch (Untranslatable $e) {
            $this->last = $e;

            return null;
        }
    }
}
