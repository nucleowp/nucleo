<?php

declare(strict_types=1);

namespace Nucleo\Bindings;

defined('ABSPATH') || exit;

/**
 * Valori fissi di un documento WordPress, letti in compilazione.
 * Solo le pagine hanno valori statici: layout e sezioni dipendono dal contesto di rendering.
 */
final class WpBindingSource implements BindingSource
{
    /** Sorgenti che dipendono dalla richiesta: non si leggono in compilazione. */
    private const RUNTIME_SOURCES = ['user', 'query', 'woo', 'term', 'item'];

    public function __construct(
        private readonly int $postId,
        private readonly string $kind,
    ) {
    }

    public function pageId(): ?int
    {
        if ($this->kind !== 'page' || $this->postId <= 0) {
            return null;
        }
        // Con la password i campi si vedono solo dopo averla inserita: si leggono a ogni richiesta.
        $post = get_post($this->postId);

        return $post instanceof \WP_Post && $post->post_password === '' ? $this->postId : null;
    }

    public function staticValue(string $source, string $field): ?string
    {
        // Il conteggio cambia con altri contenuti: non si congela in compilazione.
        if ($source === 'nucleo' && str_starts_with($field, RefCounts::PREFIX)) {
            return null;
        }
        if ($this->kind !== 'page' || in_array($source, self::RUNTIME_SOURCES, true)) {
            return null;
        }

        return BindingResolver::value($source, $field, $this->postId);
    }
}
