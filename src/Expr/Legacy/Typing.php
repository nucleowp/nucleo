<?php

declare(strict_types=1);

namespace Nucleo\Expr\Legacy;

defined('ABSPATH') || exit;

use Nucleo\Expr\Check\CheckResult;
use Nucleo\Expr\Check\TypeChecker;
use Nucleo\Expr\ExprException;
use Nucleo\Expr\Parse\Parser;
use Nucleo\Expr\Scope;
use Nucleo\Expr\Type;
use Nucleo\Expr\TypeKind;

/**
 * Tipi dello Scope per la traduzione (contratto, «Traduzione delle forme vecchie»): letterali del tipo del campo e
 * controllo finale con Parser e TypeChecker.
 */
final class Typing
{
    public function __construct(private readonly Scope $scope)
    {
    }

    /** Tipo di un'espressione nello Scope; null se non si analizza o ha errori di tipo. */
    public function typeOf(string $expr): ?Type
    {
        try {
            $result = $this->analyze($expr);
        } catch (ExprException) {
            return null;
        }

        return $result->ok() ? $result->type : null;
    }

    /**
     * Lato sinistro di un confronto e tipo dei suoi letterali. Una data (ref->date, o tipo Date/DateTime) si confronta
     * sul testo formattato: ['(expr | date…)', Text].
     *
     * @return array{0:string,1:?Type}
     * @throws Untranslatable
     */
    public function comparable(FieldRef $ref): array
    {
        if ($ref->date === '') {
            return ["({$ref->expr} | date)", Type::of(TypeKind::Text)];
        }
        if ($ref->date !== null) {
            return $this->formatted($ref->expr, $ref->date);
        }

        $type = $this->typeOf($ref->expr);
        if ($type?->kind === TypeKind::Date) {
            return $this->formatted($ref->expr, 'Y-m-d');
        }
        if ($type?->kind === TypeKind::DateTime) {
            return $this->formatted($ref->expr, 'Y-m-d\TH:i');
        }

        return [$ref->expr, $type];
    }

    /**
     * Letterale di $value per un confronto con un valore di tipo $type (per una lista, il tipo degli elementi).
     *
     * @throws Untranslatable
     */
    public function literal(mixed $value, ?Type $type): string
    {
        if ($type?->isList()) {
            $type = $type->item;
        }
        if ($value === null || !is_scalar($value)) {
            throw Untranslatable::invalid('a null, list or object value has no literal');
        }

        if ($type?->kind === TypeKind::Number) {
            if (is_int($value) || is_float($value)) {
                return Lit::scalar($value);
            }
            if (is_string($value) && preg_match('/^-?[0-9]+(\.[0-9]+)?$/D', $value) === 1) {
                return $value;
            }
            throw Untranslatable::invalid('the value is not a number');
        }

        if ($type?->kind === TypeKind::Boolean) {
            if (in_array($value, [true, 1, '1', 'true'], true)) {
                return 'true';
            }
            if (in_array($value, [false, 0, '0', 'false', ''], true)) {
                return 'false';
            }
            throw Untranslatable::invalid('the value is not a boolean');
        }

        if (is_bool($value)) {
            return Lit::string($value ? '1' : '');
        }
        if (is_float($value) && !is_finite($value)) {
            throw Untranslatable::invalid('an infinite or NaN number has no text');
        }

        return Lit::string((string) $value);
    }

    /**
     * $expr se passa Parser e TypeChecker con lo Scope.
     *
     * @throws Untranslatable
     */
    public function verify(string $expr): string
    {
        try {
            $result = $this->analyze($expr);
        } catch (ExprException $e) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
            throw Untranslatable::invalid($e->error->message);
        }
        if (!$result->ok()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
            throw Untranslatable::invalid($result->errors[0]->message);
        }

        return $expr;
    }

    /** @throws ExprException se la sintassi non è valida */
    private function analyze(string $expr): CheckResult
    {
        return (new TypeChecker())->check((new Parser())->parse($expr), $this->scope);
    }

    /** @return array{0:string,1:?Type} */
    private function formatted(string $expr, string $format): array
    {
        return ["($expr | date:" . Lit::string($format) . ')', Type::of(TypeKind::Text)];
    }
}
