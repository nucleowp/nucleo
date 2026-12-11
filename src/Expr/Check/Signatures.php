<?php

declare(strict_types=1);

namespace Nucleo\Expr\Check;

use Nucleo\Expr\Ast\Literal;
use Nucleo\Expr\Ast\MapExpr;
use Nucleo\Expr\Ast\Node;
use Nucleo\Expr\ExprError;
use Nucleo\Expr\Type;
use Nucleo\Expr\TypeKind;

defined('ABSPATH') || exit;

/** Controllo di una funzione o di un filtro sulle sue firme in Library. Vedi docs/contracts/expr.md, sezione Funzioni e filtri. */
final class Signatures
{
    /**
     * Tipo di ritorno ed errori della chiamata. Per un filtro args[0] è il soggetto, che non conta nell'arità.
     * nameStart è l'offset del nome nell'espressione: l'errore di arità lo copre per intero.
     *
     * @param array{args:list<string>,returns:string} $sig
     * @param list<Node> $args
     * @param list<Type> $types
     * @return array{0: Type, 1: list<ExprError>}
     */
    public static function check(string $name, array $sig, Node $at, array $args, array $types, string $what, int $nameStart): array
    {
        $isFilter = $what === 'filter';
        $params = $sig['args'];
        $subject = $isFilter ? 1 : 0;
        $required = count(array_filter($params, static fn (string $p): bool => !str_ends_with($p, '?')));
        $min = $required - $subject;
        $max = count($params) - $subject;
        $given = count($args) - $subject;
        $usage = self::usage($name, $params, $isFilter);

        if ($given < $min || $given > $max) {
            $message = sprintf('%s takes %s, %d given', $isFilter ? $name : $name . '()', self::range($min, $max), $given);
            if ($isFilter && $given > $max) {
                $message .= sprintf("; wrap the expression before the pipe in parentheses, e.g. (x | %s)", $usage);
            }

            return [
                self::returnType($sig['returns'], null),
                [new ExprError('expr_arity', $message, $nameStart, $nameStart + strlen($name), $usage)],
            ];
        }

        $errors = [];
        $bound = null;
        foreach ($args as $i => $arg) {
            $spec = rtrim($params[$i] ?? '', '?');
            $type = $types[$i];

            if (str_starts_with($spec, 'literal:')) {
                $kind = substr($spec, 8);
                if (!self::literalMatches($kind, $arg)) {
                    $errors[] = new ExprError(
                        'expr_filter_arg',
                        sprintf('%s expects %s, not %s', $name, self::literalWanted($name, $kind), self::literalFound($arg)),
                        $arg->start,
                        $arg->end,
                        self::example($spec),
                    );
                }

                continue;
            }

            $matched = false;
            $newBound = null;
            foreach (explode('|', $spec) as $alternative) {
                [$accepted, $bind] = self::accepts($alternative, $type);
                if ($accepted) {
                    $matched = true;
                    $newBound = $bind;
                    break;
                }
            }

            if ($matched) {
                if ($newBound !== null) {
                    $bound = $newBound;
                }

                continue;
            }

            $errors[] = new ExprError(
                'expr_type',
                sprintf('%s expects %s, got %s', $name, $spec, $type->name()),
                $arg->start,
                $arg->end,
                self::typeFix($spec, $type),
            );
        }

        return [self::returnType($sig['returns'], $bound), $errors];
    }

    /** Tipo dichiarato in Library; 'T' vale il tipo legato, o Any se non legato. */
    public static function toType(string $s): Type
    {
        if (str_starts_with($s, 'list<') && str_ends_with($s, '>')) {
            return Type::list(self::toType(substr($s, 5, -1)));
        }

        $kind = TypeKind::tryFrom($s);
        if ($kind === null || $kind === TypeKind::List) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new \InvalidArgumentException(sprintf('Unknown signature type: %s', $s));
        }

        return Type::of($kind);
    }

    private static function returnType(string $returns, ?Type $bound): Type
    {
        if ($returns === 'T') {
            return $bound ?? Type::of(TypeKind::Any);
        }

        // list<T>: lista degli stessi elementi del primo argomento; senza legame, lista di Any.
        if ($returns === 'list<T>') {
            return Type::list($bound ?? Type::of(TypeKind::Any));
        }

        return self::toType($returns);
    }

    /**
     * Vero se il tipo è accettato dalla singola alternativa; il secondo valore è il tipo legato a T, se c'è.
     *
     * @return array{bool, ?Type}
     */
    private static function accepts(string $alternative, Type $type): array
    {
        if ($alternative === 'T') {
            return [true, $type];
        }

        if (str_starts_with($alternative, 'list<')) {
            $inner = substr($alternative, 5, -1);

            if ($type->kind === TypeKind::Any || $type->kind === TypeKind::Null) {
                return [true, $inner === 'T' ? Type::of(TypeKind::Any) : null];
            }

            if (!$type->isList() || $type->item === null) {
                return [false, null];
            }

            if ($inner === 'T') {
                return [true, $type->item];
            }
        }

        return [Types::assignable($type, self::toType($alternative)), null];
    }

    /** 'number' vuol dire intero da 1 in su (truncate:<n>): decimali, zero e negativi non passano. */
    private static function literalMatches(string $kind, Node $arg): bool
    {
        return match ($kind) {
            'text' => $arg instanceof Literal && is_string($arg->value),
            'number' => $arg instanceof Literal && is_int($arg->value) && $arg->value >= 1,
            'int' => $arg instanceof Literal && is_int($arg->value),
            'map' => $arg instanceof MapExpr && self::onlyLiterals($arg),
            default => false,
        };
    }

    private static function onlyLiterals(MapExpr $map): bool
    {
        foreach ($map->entries as $entry) {
            if (!$entry instanceof Literal) {
                return false;
            }
        }

        return true;
    }

    /** Cosa si aspetta il filtro o la funzione al posto di un letterale 'literal:<tipo>'. */
    private static function literalWanted(string $name, string $kind): string
    {
        return match ($kind) {
            'text' => $name === 'date' ? 'a format string in quotes' : 'a quoted text',
            'number' => 'a whole number from 1',
            'int' => 'a whole number',
            'map' => 'a map with literal values',
            default => 'a literal ' . $kind,
        };
    }

    /** Come si presenta l'argomento sbagliato, per il messaggio. */
    private static function literalFound(Node $arg): string
    {
        if ($arg instanceof MapExpr) {
            return 'a map';
        }

        if (!$arg instanceof Literal) {
            return 'an expression';
        }

        return match (true) {
            is_string($arg->value) => "'" . $arg->value . "'",
            is_bool($arg->value) => $arg->value ? 'true' : 'false',
            $arg->value === null => 'null',
            default => (string) $arg->value,
        };
    }

    /** Esempio di letterale per la firma 'literal:<tipo>'. */
    private static function example(string $spec): string
    {
        return match (substr($spec, 8)) {
            'number' => '10',
            'int' => '0',
            'map' => "{'a': 'A'}",
            default => "'text'",
        };
    }

    /** @param list<string> $params */
    private static function usage(string $name, array $params, bool $isFilter): string
    {
        $examples = [];
        foreach (array_slice($params, $isFilter ? 1 : 0) as $param) {
            if (str_ends_with($param, '?')) {
                continue;
            }

            $examples[] = str_starts_with($param, 'literal:') ? self::example($param) : 'post.x';
        }

        if ($isFilter) {
            return $examples === [] ? $name : $name . ':' . implode(',', $examples);
        }

        return $name . '(' . implode(', ', $examples) . ')';
    }

    private static function range(int $min, int $max): string
    {
        if ($min === $max) {
            return $min === 1 ? '1 argument' : $min . ' arguments';
        }

        return $min . ' or ' . $max . ' arguments';
    }

    /** Suggerimento per un tipo sbagliato: first o join per una lista attesa come valore, [x] per un valore atteso come lista. */
    private static function typeFix(string $spec, Type $type): ?string
    {
        $expectsList = str_contains($spec, 'list<');

        if ($type->isList() && !$expectsList) {
            return 'first(...) or join(...)';
        }

        if ($expectsList && !$type->isList()) {
            return '[x]';
        }

        return null;
    }
}
