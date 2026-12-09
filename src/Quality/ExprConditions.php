<?php

declare(strict_types=1);

namespace Nucleo\Quality;

defined('ABSPATH') || exit;

use Nucleo\Expr\Ast\Binary;
use Nucleo\Expr\Ast\Call;
use Nucleo\Expr\Ast\Literal;
use Nucleo\Expr\Ast\Member;
use Nucleo\Expr\Ast\Node;
use Nucleo\Expr\Ast\Root;
use Nucleo\Expr\Ast\Unary;
use Nucleo\Expr\ExprException;
use Nucleo\Expr\Parse\Parser;

/**
 * Traduce una condizione expr di visibilità nei codici "is" che le regole legacy leggono
 * (logged_in, logged_out, role:x, not_role:x, expr).
 */
final class ExprConditions
{
    /**
     * @return list<string> codici senza duplicati, nell'ordine delle congiunzioni; ['expr'] se la sorgente non si legge
     */
    public static function codes(string $source): array
    {
        try {
            $node = (new Parser())->parse($source);
        } catch (ExprException) {
            return ['expr'];
        }

        $out = [];
        foreach (self::conjuncts($node) as $conjunct) {
            $out[] = self::code($conjunct);
        }

        return array_values(array_unique($out));
    }

    /**
     * @return list<Node>
     */
    private static function conjuncts(Node $node): array
    {
        if ($node instanceof Binary && $node->op === 'and') {
            return [...self::conjuncts($node->left), ...self::conjuncts($node->right)];
        }

        return [$node];
    }

    private static function code(Node $node): string
    {
        if (self::isUserCall($node, 'filled')) {
            return 'logged_in';
        }
        if (self::isUserCall($node, 'empty')) {
            return 'logged_out';
        }

        $role = self::role($node, 'in');
        if ($role !== null) {
            return 'role:' . $role;
        }
        $role = self::role($node, 'not in');
        if ($role !== null) {
            return 'not_role:' . $role;
        }

        if ($node instanceof Unary && $node->op === 'not') {
            $operand = $node->operand;
            if (self::isUserCall($operand, 'filled')) {
                return 'logged_out';
            }
            if (self::isUserCall($operand, 'empty')) {
                return 'logged_in';
            }
            $role = self::role($operand, 'in');
            if ($role !== null) {
                return 'not_role:' . $role;
            }
        }

        return 'expr';
    }

    /** Chiamata di filled(user) o empty(user). */
    private static function isUserCall(Node $node, string $name): bool
    {
        return $node instanceof Call
            && $node->name === $name
            && count($node->args) === 1
            && $node->args[0] instanceof Root
            && $node->args[0]->name === 'user';
    }

    /** Ruolo di 'x' in user.roles (op 'in') o 'x' not in user.roles (op 'not in'); null se la forma è un'altra. */
    private static function role(Node $node, string $op): ?string
    {
        if (!$node instanceof Binary || $node->op !== $op) {
            return null;
        }
        if (!$node->left instanceof Literal || !is_string($node->left->value)) {
            return null;
        }
        $right = $node->right;
        $isRoles = $right instanceof Member
            && $right->name === 'roles'
            && $right->object instanceof Root
            && $right->object->name === 'user';

        return $isRoles ? $node->left->value : null;
    }
}
