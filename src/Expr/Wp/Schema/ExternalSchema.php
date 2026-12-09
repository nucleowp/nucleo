<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp\Schema;

defined('ABSPATH') || exit;

use Nucleo\Expr\EntitySchema;
use Nucleo\Expr\FieldInfo;
use Nucleo\Expr\Type;
use Nucleo\Expr\TypeKind;

/** Campi di una fonte esterna (acf, metabox, jetengine, componente): ogni nome valido è di tipo any, nessuno si elenca. */
final class ExternalSchema implements EntitySchema
{
    public function field(string $name): ?FieldInfo
    {
        return preg_match('/^[a-z][a-z0-9_]*$/', $name) === 1 ? new FieldInfo(Type::of(TypeKind::Any)) : null;
    }

    public function fieldNames(): array
    {
        return [];
    }
}
