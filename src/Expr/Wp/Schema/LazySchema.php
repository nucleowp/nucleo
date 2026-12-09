<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp\Schema;

defined('ABSPATH') || exit;

use Nucleo\Expr\EntitySchema;
use Nucleo\Expr\FieldInfo;

/** Schema costruito alla prima lettura: una relazione non costruisce il tipo collegato finché non lo si legge. */
final class LazySchema implements EntitySchema
{
    private ?EntitySchema $schema = null;

    /** @param \Closure(): EntitySchema $build */
    public function __construct(private readonly \Closure $build)
    {
    }

    public function field(string $name): ?FieldInfo
    {
        return $this->resolve()->field($name);
    }

    public function fieldNames(): array
    {
        return $this->resolve()->fieldNames();
    }

    private function resolve(): EntitySchema
    {
        return $this->schema ??= ($this->build)();
    }
}
