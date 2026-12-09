<?php

declare(strict_types=1);

namespace Nucleo\Expr\Eval;

use Nucleo\Expr\Ast\Binary;
use Nucleo\Expr\Ast\Call;
use Nucleo\Expr\Ast\Filter;
use Nucleo\Expr\Ast\Index;
use Nucleo\Expr\Ast\Keyword;
use Nucleo\Expr\Ast\ListExpr;
use Nucleo\Expr\Ast\Literal;
use Nucleo\Expr\Ast\MapExpr;
use Nucleo\Expr\Ast\Member;
use Nucleo\Expr\Ast\Node;
use Nucleo\Expr\Ast\Root;
use Nucleo\Expr\Ast\Spread;
use Nucleo\Expr\Ast\Unary;
use Nucleo\Expr\DataReader;
use Nucleo\Expr\Day;
use Nucleo\Expr\Entity;
use Nucleo\Expr\ExprError;
use Nucleo\Expr\ExprException;
use Nucleo\Expr\Library;
use Nucleo\Expr\Limits;

defined('ABSPATH') || exit;

/** Valuta un albero Ast a runtime. I dati si leggono solo tramite DataReader. */
final class Evaluator
{
    /** Livelli di annidamento in corso: il limite vale anche per le catene con [*], che rientrano qui. */
    private static int $depth = 0;

    public static function evaluate(Node $node, DataReader $reader): mixed
    {
        $r = GuardedReader::wrap($reader);
        self::enter($node);
        try {
            return match (true) {
                $node instanceof Literal => $node->value,
                $node instanceof Keyword => self::keyword($node, $r),
                $node instanceof Root => self::root($node, $r),
                $node instanceof ListExpr => self::all($node->items, $r),
                $node instanceof MapExpr => self::map($node, $r),
                $node instanceof Member => self::member($node, $r),
                $node instanceof Index => self::index($node, $r),
                $node instanceof Spread => self::spread($node, $r),
                $node instanceof Unary => self::unary($node, $r),
                $node instanceof Binary => self::binary($node, $r),
                $node instanceof Call => self::call($node, $r),
                $node instanceof Filter => self::filter($node, $r),
                default => throw new \LogicException(sprintf('Expr: unknown node "%s".', $node::class)),
            };
        } finally {
            --self::$depth;
        }
    }

    /** Conta un livello di annidamento; oltre Limits::MAX_DEPTH lancia expr_too_deep sul nodo. */
    private static function enter(Node $node): void
    {
        if (self::$depth >= Limits::MAX_DEPTH) {
            $message = sprintf('The expression nests more than %d levels. Split it into simpler parts.', Limits::MAX_DEPTH);
            $error = new ExprError('expr_too_deep', $message, $node->start, $node->end);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
            throw new ExprException($error);
        }
        ++self::$depth;
    }

    /** Una radice fuori da Library::ROOTS è null, senza leggere nulla. */
    private static function root(Root $node, DataReader $r): mixed
    {
        if (!in_array($node->name, Library::ROOTS, true)) {
            return null;
        }

        return $r->root($node->name);
    }

    /** Gli argomenti di un filtro sono solo letterali (anche in una mappa): si controllano prima di leggere nulla. */
    private static function filter(Filter $node, DataReader $r): mixed
    {
        foreach ($node->args as $arg) {
            self::assertFilterArg($arg);
        }

        return Builtins::filter(
            $node->name,
            self::evaluate($node->subject, $r),
            self::all($node->args, $r),
            $r,
        );
    }

    private static function assertFilterArg(Node $arg): void
    {
        if ($arg instanceof Literal) {
            return;
        }
        if ($arg instanceof MapExpr) {
            foreach ($arg->entries as $entry) {
                if (!$entry instanceof Literal) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
                    throw new \LogicException('Expr: filter map arguments must be literals.');
                }
            }

            return;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
        throw new \LogicException(sprintf('Expr: filter arguments must be literals, got "%s".', $arg::class));
    }

    private static function call(Call $node, DataReader $r): mixed
    {
        // refs riceve un nome di relazione come testo letterale: con un altro argomento è lista vuota, senza valutarlo.
        if ($node->name === 'refs') {
            $name = self::refsName($node);

            return $name === null ? [] : Builtins::call('refs', [$name, ...self::all(array_slice($node->args, 1), $r)], $r);
        }
        // count(refs(...)): un solo conteggio con countReferrers, senza caricare la lista.
        $first = $node->args[0] ?? null;
        if ($node->name === 'count' && $first instanceof Call && $first->name === 'refs') {
            $name = self::refsName($first);

            return $name === null ? 0 : Builtins::countRefs($name, $r, ...self::all(array_slice($first->args, 1), $r));
        }

        return Builtins::call($node->name, self::all($node->args, $r), $r);
    }

    /** Nome della relazione di refs() se l'argomento è un testo letterale, altrimenti null. */
    private static function refsName(Call $node): ?string
    {
        $arg = $node->args[0] ?? null;

        return $arg instanceof Literal && is_string($arg->value) ? $arg->value : null;
    }

    private static function keyword(Keyword $node, DataReader $r): mixed
    {
        return match ($node->name) {
            'today' => Day::createFromInterface($r->now())->setTime(0, 0),
            'now' => $r->now(),
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
            default => throw new \LogicException(sprintf('Expr: unknown keyword "%s".', $node->name)),
        };
    }

    /**
     * @param list<Node> $nodes
     * @return list<mixed>
     */
    private static function all(array $nodes, DataReader $r): array
    {
        $values = [];
        foreach ($nodes as $node) {
            $values[] = self::evaluate($node, $r);
        }

        return $values;
    }

    /**
     * @param MapExpr $node
     * @return array<string,mixed>
     */
    private static function map(MapExpr $node, DataReader $r): array
    {
        $values = [];
        foreach ($node->entries as $key => $entry) {
            $values[$key] = self::evaluate($entry, $r);
        }

        return $values;
    }

    private static function member(Member $node, DataReader $r): mixed
    {
        if (self::hasSpread($node)) {
            return self::flatten(self::items($node, $r));
        }

        $marker = self::namespaceOf($node);
        if ($marker !== null) {
            return self::namespaced(self::evaluate($marker->object, $r), $marker->name, $node->name, $r);
        }

        return self::field(self::evaluate($node->object, $r), $node->name, $r);
    }

    /**
     * Il membro 'field' o 'tax' da cui $node legge un campo (post.field.x): lo spazio di nomi si applica una
     * volta sola, quindi null se anche il membro sotto è uno spazio di nomi (post.field.tax.x).
     */
    private static function namespaceOf(Member $node): ?Member
    {
        $marker = $node->object;
        if (!$marker instanceof Member || !in_array($marker->name, ['field', 'tax'], true)) {
            return null;
        }
        $inner = $marker->object;
        if ($inner instanceof Member && in_array($inner->name, ['field', 'tax'], true)) {
            return null;
        }

        return $marker;
    }

    /** Su un post, lo spazio di nomi legge un solo campo; altrove è il campo dello spazio di nomi, poi il nome. */
    private static function namespaced(mixed $owner, string $ns, string $name, DataReader $r): mixed
    {
        if ($owner instanceof Entity && $owner->kind === 'post') {
            return $r->field($owner, $ns . '.' . $name);
        }

        return self::field(self::field($owner, $ns, $r), $name, $r);
    }

    /** Un campo di un'entità; la chiave di una mappa letterale; null per ogni altro valore, liste comprese. */
    private static function field(mixed $owner, string $name, DataReader $r): mixed
    {
        if ($owner instanceof Entity) {
            return $r->field($owner, $name);
        }
        if (is_array($owner) && !array_is_list($owner)) {
            return $owner[$name] ?? null;
        }

        return null;
    }

    private static function index(Index $node, DataReader $r): mixed
    {
        if (self::hasSpread($node)) {
            return self::flatten(self::items($node, $r));
        }

        return self::element(self::evaluate($node->object, $r), $node->index);
    }

    private static function element(mixed $list, int $index): mixed
    {
        if (!is_array($list) || !array_is_list($list)) {
            return null;
        }

        return $list[$index] ?? null;
    }

    /** Lista di una radice o di un campo, al massimo MAX_SPREAD elementi. Un valore assente è lista vuota. */
    private static function spread(Spread $node, DataReader $r): mixed
    {
        if (self::hasSpread($node->object)) {
            return self::flatten(self::items($node->object, $r));
        }
        $list = self::evaluate($node->object, $r);
        if ($list === null) {
            return [];
        }
        if (!is_array($list) || !array_is_list($list)) {
            return null;
        }

        return array_slice($list, 0, Limits::MAX_SPREAD);
    }

    /**
     * Valori di una catena con [*], uno per elemento: i passi dopo lo spread si applicano a ogni elemento,
     * i nulli si scartano e le liste restano intatte (si appiattiscono alla fine, in flatten).
     *
     * @return list<mixed>
     */
    private static function items(Node $node, DataReader $r): array
    {
        self::enter($node);
        try {
            if ($node instanceof Spread) {
                $list = self::spread($node, $r);

                return is_array($list) ? array_values($list) : [];
            }
            if ($node instanceof Member) {
                return self::memberItems($node, $r);
            }
            if ($node instanceof Index) {
                return self::stepItems(
                    $node->object,
                    $r,
                    static fn (mixed $item): mixed => self::element($item, $node->index),
                );
            }

            return [];
        } finally {
            --self::$depth;
        }
    }

    /** @return list<mixed> */
    private static function memberItems(Member $node, DataReader $r): array
    {
        $marker = self::namespaceOf($node);
        if ($marker !== null) {
            $ns = $marker->name;

            return self::stepItems(
                $marker->object,
                $r,
                static fn (mixed $item): mixed => self::namespaced($item, $ns, $node->name, $r),
            );
        }

        return self::stepItems(
            $node->object,
            $r,
            static fn (mixed $item): mixed => self::field($item, $node->name, $r),
        );
    }

    /**
     * Valori di partenza di un passo: quelli di una catena con [*], altrimenti il valore del nodo stesso.
     *
     * @return list<mixed>
     */
    private static function sourceItems(Node $object, DataReader $r): array
    {
        return self::hasSpread($object) ? self::items($object, $r) : [self::evaluate($object, $r)];
    }

    /**
     * Applica $step a ogni valore di $object (una catena con [*]) e scarta i nulli.
     *
     * @param \Closure(mixed): mixed $step
     * @return list<mixed>
     */
    private static function stepItems(Node $object, DataReader $r, \Closure $step): array
    {
        $values = [];
        foreach (self::sourceItems($object, $r) as $item) {
            $value = $step($item);
            if ($value !== null) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * Appiattisce di un livello i valori di una catena con [*]: ogni lista contribuisce al massimo MAX_SPREAD
     * elementi, i nulli si scartano, il risultato resta una lista di al massimo MAX_SPREAD elementi.
     *
     * @param list<mixed> $items
     * @return list<mixed>
     */
    private static function flatten(array $items): array
    {
        $values = [];
        foreach ($items as $item) {
            if (is_array($item) && array_is_list($item)) {
                foreach (array_slice($item, 0, Limits::MAX_SPREAD) as $inner) {
                    if ($inner !== null) {
                        $values[] = $inner;
                    }
                }
            } elseif ($item !== null) {
                $values[] = $item;
            }
        }

        return array_slice($values, 0, Limits::MAX_SPREAD);
    }

    /** Vero se la catena di Member e Index poggia su uno Spread. */
    private static function hasSpread(Node $node): bool
    {
        if ($node instanceof Spread) {
            return true;
        }
        if ($node instanceof Member || $node instanceof Index) {
            return self::hasSpread($node->object);
        }

        return false;
    }

    private static function unary(Unary $node, DataReader $r): bool
    {
        return match ($node->op) {
            'not' => !Builtins::filled(self::evaluate($node->operand, $r)),
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
            default => throw new \LogicException(sprintf('Expr: unknown operator "%s".', $node->op)),
        };
    }

    private static function binary(Binary $node, DataReader $r): mixed
    {
        return match ($node->op) {
            '??' => self::coalesce($node, $r),
            'and' => Builtins::filled(self::evaluate($node->left, $r))
                && Builtins::filled(self::evaluate($node->right, $r)),
            'or' => Builtins::filled(self::evaluate($node->left, $r))
                || Builtins::filled(self::evaluate($node->right, $r)),
            '==' => Compare::equals(self::evaluate($node->left, $r), self::evaluate($node->right, $r), $r),
            '!=' => !Compare::equals(self::evaluate($node->left, $r), self::evaluate($node->right, $r), $r),
            '<' => self::ordered($node, $r, static fn (int $c): bool => $c < 0),
            '<=' => self::ordered($node, $r, static fn (int $c): bool => $c <= 0),
            '>' => self::ordered($node, $r, static fn (int $c): bool => $c > 0),
            '>=' => self::ordered($node, $r, static fn (int $c): bool => $c >= 0),
            'in' => self::contains($node, $r),
            'not in' => !self::contains($node, $r),
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per sviluppatori, mai stampato in HTML.
            default => throw new \LogicException(sprintf('Expr: unknown operator "%s".', $node->op)),
        };
    }

    private static function coalesce(Binary $node, DataReader $r): mixed
    {
        $left = self::evaluate($node->left, $r);
        if (!Builtins::blank($left)) {
            return $left;
        }

        return self::evaluate($node->right, $r);
    }

    /** @param \Closure(int): bool $test */
    private static function ordered(Binary $node, DataReader $r, \Closure $test): bool
    {
        $order = Compare::order(self::evaluate($node->left, $r), self::evaluate($node->right, $r));

        return $order !== null && $test($order);
    }

    private static function contains(Binary $node, DataReader $r): bool
    {
        $needle = self::evaluate($node->left, $r);
        $list = self::evaluate($node->right, $r);

        return is_array($list) && array_is_list($list) && Compare::contains($needle, $list, $r);
    }
}
