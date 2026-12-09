<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp\Schema;

defined('ABSPATH') || exit;

use Nucleo\Expr\EntitySchema;
use Nucleo\Expr\Scope;
use Nucleo\Expr\Type;

/** Scope di un punto del documento: radici già scelte da ScopeFactory, tipi di contenuto risolti on demand. */
final class RootScope implements Scope
{
    /**
     * @param array<string,Type>                  $roots
     * @param \Closure(string): ?EntitySchema     $postTypes
     */
    public function __construct(private readonly array $roots, private readonly \Closure $postTypes)
    {
    }

    public function roots(): array
    {
        return array_keys($this->roots);
    }

    public function root(string $name): ?Type
    {
        return $this->roots[$name] ?? null;
    }

    public function postType(string $postType): ?EntitySchema
    {
        return ($this->postTypes)($postType);
    }
}
