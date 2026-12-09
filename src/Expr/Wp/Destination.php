<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp;

defined('ABSPATH') || exit;

/**
 * Tipo atteso ed escape di una chiave del documento in cui finisce un'espressione.
 * kind: text, html, url, boolean, lang, css, where, order. escape: text, html, url, none.
 * Contratto: docs/contracts/expr-integration.md.
 */
final class Destination
{
    public const KINDS = ['text', 'html', 'url', 'boolean', 'lang', 'css', 'where', 'order'];

    private function __construct(
        public readonly string $key,
        public readonly string $kind,
        public readonly string $escape,
    ) {
    }

    /**
     * Chiavi: "content.text", "settings.href", "style.color", "visible", "where", "orderBy", "form.when".
     * Una chiave che finisce in src, url, href o poster è un url; settings.lang è un codice di lingua.
     */
    public static function for(string $key): self
    {
        if ($key === 'visible' || $key === 'visibility.when' || $key === 'form.when') {
            return new self($key, 'boolean', 'none');
        }
        if ($key === 'where') {
            return new self($key, 'where', 'none');
        }
        if ($key === 'orderBy') {
            return new self($key, 'order', 'none');
        }
        if (str_starts_with($key, 'style.')) {
            return new self($key, 'css', 'none');
        }
        if ($key === 'content.html') {
            return new self($key, 'html', 'html');
        }
        if ($key === 'settings.lang') {
            return new self($key, 'lang', 'text');
        }
        $last = strtolower((string) preg_replace('/^.*\./', '', $key));
        foreach (['src', 'url', 'href', 'poster'] as $suffix) {
            if (str_ends_with($last, $suffix)) {
                return new self($key, 'url', 'url');
            }
        }

        return new self($key, 'text', 'text');
    }
}
