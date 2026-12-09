<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp\Schema;

defined('ABSPATH') || exit;

use Nucleo\Expr\EntitySchema;
use Nucleo\Expr\FieldInfo;
use Nucleo\Expr\Type;
use Nucleo\Expr\TypeKind;

/**
 * Schema di un contenuto che accetta anche le chiavi meta non registrate e non protette. Vale per due punti:
 * - la radice post fuori dalle schede: il contenuto della pagina, come il bind vecchio {source: post, field: meta:<chiave>};
 * - item nel where di nc/query e nc/collection, che diventa una meta_query e non stampa il valore.
 * Nelle schede, nelle relazioni e per gli utenti valgono solo le meta registrate con show_in_rest.
 * WpDataReader ripete il controllo a runtime (is_protected_meta).
 */
final class PageMetaSchema implements EntitySchema
{
    public function __construct(private readonly EntitySchema $post)
    {
    }

    public function field(string $name): ?FieldInfo
    {
        $info = $this->post->field($name);
        if ($info !== null || preg_match('/^meta:[A-Za-z0-9][A-Za-z0-9_-]*$/D', $name) !== 1) {
            return $info;
        }

        return new FieldInfo(Type::of(TypeKind::Any));
    }

    public function fieldNames(): array
    {
        return $this->post->fieldNames();
    }
}
