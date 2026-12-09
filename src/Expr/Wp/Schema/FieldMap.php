<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp\Schema;

defined('ABSPATH') || exit;

use Nucleo\Expr\EntitySchema;
use Nucleo\Expr\FieldInfo;

/** Campi elencati uno per uno. I nomi con punto (field.x, tax.x) si leggono ma non compaiono in fieldNames(). */
final class FieldMap implements EntitySchema
{
    /** @param array<string,FieldInfo> $fields */
    public function __construct(private readonly array $fields)
    {
    }

    public function field(string $name): ?FieldInfo
    {
        return $this->fields[$name] ?? null;
    }

    public function fieldNames(): array
    {
        return array_values(array_filter(
            array_keys($this->fields),
            static fn (int|string $name): bool => !str_contains((string) $name, '.'),
        ));
    }
}
