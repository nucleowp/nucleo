<?php

declare(strict_types=1);

namespace Nucleo\Bindings;

defined('ABSPATH') || exit;

/**
 * Values that are fixed for one document, read at compile time.
 * Null means the value depends on the request: the compiler emits an nc/bind slot.
 */
interface BindingSource
{
    public function staticValue(string $source, string $field): ?string;

    /**
     * Id del contenuto quando il documento è una pagina: le espressioni che leggono solo la pagina e il sito
     * (CompiledExpr::pageOnly) si calcolano al salvataggio. Null per layout, sezioni, documenti senza contenuto e
     * contenuti con password.
     */
    public function pageId(): ?int;
}
