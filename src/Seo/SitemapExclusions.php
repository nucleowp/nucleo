<?php

declare(strict_types=1);

namespace Nucleo\Seo;

defined('ABSPATH') || exit;

use Nucleo\Integrations\SeoBridge;

/**
 * Tassonomie, tipi di contenuto e autori tolti dalla sitemap di WordPress. Non aggiunge noindex. Spento se Yoast o
 * Rank Math sono attivi, perché gestiscono già la sitemap.
 */
final class SitemapExclusions
{
    public const OPTION = 'nucleo_sitemap_exclude';

    /**
     * Esclusioni salvate: liste di slug senza doppioni e authors. Opzione assente o malformata → liste vuote e false.
     *
     * @return array{taxonomies:list<string>,postTypes:list<string>,authors:bool}
     */
    public static function settings(): array
    {
        $stored = get_option(self::OPTION, null);
        $stored = is_array($stored) ? $stored : [];

        return [
            'taxonomies' => self::slugs($stored['taxonomies'] ?? null),
            'postTypes' => self::slugs($stored['postTypes'] ?? null),
            'authors' => ($stored['authors'] ?? false) === true,
        ];
    }

    /**
     * Scrive solo le chiavi presenti: una chiave assente resta com'è. Chiamata solo dopo validate().
     *
     * @param array<string,mixed> $partial
     */
    public static function save(array $partial): void
    {
        $current = self::settings();
        if (array_key_exists('taxonomies', $partial)) {
            $current['taxonomies'] = self::slugs($partial['taxonomies']);
        }
        if (array_key_exists('postTypes', $partial)) {
            $current['postTypes'] = self::slugs($partial['postTypes']);
        }
        if (array_key_exists('authors', $partial)) {
            $current['authors'] = $partial['authors'] === true;
        }

        update_option(self::OPTION, $current, false);
    }

    /** Registra i filtri della sitemap, se nessun plugin SEO gestisce la sitemap. */
    public static function register(): void
    {
        if (SeoBridge::active() !== null) {
            return;
        }
        add_filter('wp_sitemaps_taxonomies', [self::class, 'taxonomies']);
        add_filter('wp_sitemaps_post_types', [self::class, 'postTypes']);
        add_filter('wp_sitemaps_add_provider', [self::class, 'provider'], 10, 2);
    }

    /**
     * @param array<string,mixed> $items
     * @return array<string,mixed>
     */
    public static function taxonomies(array $items): array
    {
        return array_diff_key($items, array_flip(self::settings()['taxonomies']));
    }

    /**
     * @param array<string,mixed> $items
     * @return array<string,mixed>
     */
    public static function postTypes(array $items): array
    {
        return array_diff_key($items, array_flip(self::settings()['postTypes']));
    }

    /** false tiene fuori il provider degli autori quando è escluso. */
    public static function provider(mixed $provider, string $name): mixed
    {
        if ($name === 'users' && self::settings()['authors']) {
            return false;
        }

        return $provider;
    }

    /**
     * @param mixed $list
     * @return list<string>
     */
    private static function slugs(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }

        return array_values(array_unique(array_filter($list, 'is_string')));
    }
}
