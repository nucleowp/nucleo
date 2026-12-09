<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/** Campi di un'entità (contenuto, termine, utente, media, riga di ripetitore). Implementata dall'integrazione sul modello. */
interface EntitySchema
{
    public function field(string $name): ?FieldInfo;

    /** @return list<string> per i messaggi "did you mean" */
    public function fieldNames(): array;
}
