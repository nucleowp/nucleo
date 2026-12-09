<?php

declare(strict_types=1);

namespace Nucleo\Expr\Check;

use Nucleo\Expr\Type;
use Nucleo\Expr\TypeKind;

defined('ABSPATH') || exit;

/** Compatibilità tra tipi per il controllo delle espressioni. Vedi docs/contracts/expr.md, sezione Tipi. */
final class Types
{
    /** Vero se da from si può scrivere in to. Null e Any passano sempre. */
    public static function assignable(Type $from, Type $to): bool
    {
        if ($from->kind === TypeKind::Null || $from->kind === TypeKind::Any || $to->kind === TypeKind::Any) {
            return true;
        }

        if ($to->isList()) {
            return $from->isList()
                && $from->item !== null
                && $to->item !== null
                && self::assignable($from->item, $to->item);
        }

        if ($from->isList()) {
            return false;
        }

        if ($from->kind === $to->kind) {
            return true;
        }

        return match ($to->kind) {
            TypeKind::Text => in_array(
                $from->kind,
                [TypeKind::Html, TypeKind::Number, TypeKind::Boolean, TypeKind::Date, TypeKind::DateTime, TypeKind::Url, TypeKind::Option, TypeKind::Ref, TypeKind::Term, TypeKind::User, TypeKind::Image, TypeKind::File],
                true,
            ),
            TypeKind::Html => $from->kind === TypeKind::Text,
            TypeKind::Url => in_array($from->kind, [TypeKind::Text, TypeKind::Image, TypeKind::File, TypeKind::Ref], true),
            TypeKind::Image => $from->kind === TypeKind::Url,
            default => false,
        };
    }

    /** Vero se a e b si possono confrontare con == != in. Map e liste non si confrontano mai, salvo Text contro entità o Option. */
    public static function comparable(Type $a, Type $b): bool
    {
        if (self::isWildcard($a) || self::isWildcard($b)) {
            return true;
        }

        if (self::textAgainstEntity($a, $b) || self::textAgainstEntity($b, $a)) {
            return true;
        }

        $family = self::family($a->kind);

        return $family !== null && $family === self::family($b->kind);
    }

    /** Vero se a e b si possono confrontare con < <= > >=: numeri, date e testi, solo tra tipi della stessa classe. Option si ordina solo con Option. */
    public static function ordered(Type $a, Type $b): bool
    {
        if (self::isWildcard($a) || self::isWildcard($b)) {
            return true;
        }

        if ($a->kind === TypeKind::Option || $b->kind === TypeKind::Option) {
            return $a->kind === $b->kind;
        }

        $family = self::family($a->kind);

        return $family !== null
            && $family === self::family($b->kind)
            && in_array($family, ['number', 'date', 'text'], true);
    }

    private static function isWildcard(Type $type): bool
    {
        return $type->kind === TypeKind::Any || $type->kind === TypeKind::Null;
    }

    /** Vero se text è Text e other è Ref, Term, User, Option o una lista di questi. */
    private static function textAgainstEntity(Type $text, Type $other): bool
    {
        if ($text->kind !== TypeKind::Text) {
            return false;
        }

        $item = $other->isList() ? $other->item : $other;

        return $item !== null && in_array($item->kind, [TypeKind::Ref, TypeKind::Term, TypeKind::User, TypeKind::Option], true);
    }

    /** Classe di confronto del tipo; null per Map, liste e i tipi senza confronto. */
    private static function family(TypeKind $kind): ?string
    {
        return match ($kind) {
            TypeKind::Text, TypeKind::Html, TypeKind::Url, TypeKind::Option => 'text',
            TypeKind::Number => 'number',
            TypeKind::Boolean => 'boolean',
            TypeKind::Date, TypeKind::DateTime => 'date',
            TypeKind::Ref, TypeKind::Term, TypeKind::User, TypeKind::Image, TypeKind::File, TypeKind::Row => $kind->value,
            default => null,
        };
    }
}
