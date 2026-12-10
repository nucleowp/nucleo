<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp\Schema;

defined('ABSPATH') || exit;

use Nucleo\Expr\EntitySchema;
use Nucleo\Expr\FieldInfo;
use Nucleo\Expr\Type;
use Nucleo\Expr\TypeKind;
use Nucleo\Runtime\Collection\CollectionIndex;

/** Radice collection: collection.<prefix> è la riga {found, pages, page} della nc/collection con quel prefisso (#268). */
final class CollectionsSchema implements EntitySchema
{
    public function field(string $name): ?FieldInfo
    {
        if (preg_match(CollectionIndex::PREFIX_RE, $name) !== 1) {
            return null;
        }
        $number = new FieldInfo(Type::of(TypeKind::Number));

        return new FieldInfo(Type::of(TypeKind::Row, new FieldMap(['found' => $number, 'pages' => $number, 'page' => $number])));
    }

    public function fieldNames(): array
    {
        return [];
    }
}
