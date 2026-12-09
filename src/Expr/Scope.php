<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/** Cosa può leggere un'espressione in un punto del documento. Implementata dall'integrazione (parte E). */
interface Scope
{
    /** @return list<string> radici disponibili qui, sottoinsieme di Library::ROOTS */
    public function roots(): array;

    /** Tipo della radice, o null se la radice non è disponibile qui. */
    public function root(string $name): ?Type;

    /** Schema dei contenuti di un tipo di post, per refs('<tipo>.<campo>'); null se il tipo non esiste. */
    public function postType(string $postType): ?EntitySchema;
}
