<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/**
 * Tipo di un'espressione. item solo per List; schema per Ref, Term, User, Image, File, Row quando è noto.
 * La compatibilità tra tipi sta in Check\Types::assignable.
 */
final class Type
{
    private function __construct(
        public readonly TypeKind $kind,
        public readonly ?Type $item = null,
        public readonly ?EntitySchema $schema = null,
    ) {
    }

    public static function of(TypeKind $kind, ?EntitySchema $schema = null): self
    {
        if ($kind === TypeKind::List) {
            throw new \InvalidArgumentException('Use Type::list() for lists.');
        }

        return new self($kind, null, $schema);
    }

    public static function list(Type $item): self
    {
        return new self(TypeKind::List, $item);
    }

    public function isList(): bool
    {
        return $this->kind === TypeKind::List;
    }

    /** Nome leggibile per i messaggi di errore: "text", "list<ref>". */
    public function name(): string
    {
        return $this->item !== null ? 'list<' . $this->item->name() . '>' : $this->kind->value;
    }
}
