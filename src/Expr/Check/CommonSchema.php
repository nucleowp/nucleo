<?php

declare(strict_types=1);

namespace Nucleo\Expr\Check;

use Nucleo\Expr\EntitySchema;
use Nucleo\Expr\FieldInfo;

defined('ABSPATH') || exit;

/** Schema comune a più schemi di entità, per una lista letterale di entità diverse: solo i campi presenti in tutti, dello stesso tipo. Il salto è la somma logica di tutti, il costo il massimo. */
final class CommonSchema implements EntitySchema
{
    /** @param list<EntitySchema> $schemas */
    public function __construct(private readonly array $schemas)
    {
    }

    public function field(string $name): ?FieldInfo
    {
        $first = null;
        $hop = false;
        $cost = 0;
        foreach ($this->schemas as $schema) {
            $info = $schema->field($name);
            if ($info === null) {
                return null;
            }

            if ($first === null) {
                $first = $info;
            } elseif ($info->type->name() !== $first->type->name()) {
                return null;
            }

            $hop = $hop || $info->hop;
            $cost = max($cost, $info->cost);
        }

        if ($first === null) {
            return null;
        }

        return new FieldInfo($first->type, $hop, $cost);
    }

    /** @return list<string> */
    public function fieldNames(): array
    {
        $first = $this->schemas[0] ?? null;
        if ($first === null) {
            return [];
        }

        $names = [];
        foreach ($first->fieldNames() as $name) {
            if ($this->field($name) !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
