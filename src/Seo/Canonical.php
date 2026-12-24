<?php

declare(strict_types=1);

namespace Nucleo\Seo;

defined('ABSPATH') || exit;

use Nucleo\Integrations\SeoBridge;
use Nucleo\Runtime\Collection\CollectionIndex;

/**
 * Link canonical degli archivi di termine, tipo di contenuto e autore e della pagina degli articoli: WordPress lo stampa
 * solo sui contenuti singoli. Restano la pagina dell'archivio e quella delle collection; filtri, ordinamento e altri
 * parametri no. Spento con Yoast o Rank Math, e se un altro plugin ha tolto rel_canonical per stampare il proprio.
 */
final class Canonical
{
    public static function register(): void
    {
        if (SeoBridge::active() === null) {
            add_action('wp_head', [self::class, 'output']);
        }
    }

    public static function output(): void
    {
        if (has_action('wp_head', 'rel_canonical') === false) {
            return;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro di WordPress.
        $robots = apply_filters('wp_robots', []);
        if (is_array($robots) && !empty($robots['noindex'])) {
            return;
        }
        $url = self::url();
        if ($url !== '') {
            printf('<link rel="canonical" href="%s">' . "\n", esc_url($url));
        }
    }

    /** Indirizzo canonico dell'archivio della richiesta; vuoto su contenuti singoli, ricerca, 404 e archivi per data. */
    public static function url(): string
    {
        if (is_singular() || is_search() || is_404() || is_date()) {
            return '';
        }
        $url = HeadMeta::target()['url'];
        if ($url === '') {
            return '';
        }
        $page = (int) get_query_var('paged');
        if ($page >= 2) {
            $url = self::paged($url, $page);
        }
        $url = add_query_arg(CollectionIndex::pageParams(), $url);

        /**
         * Canonical degli archivi. Una stringa vuota lo toglie dalla pagina.
         *
         * @param string $url indirizzo senza filtri né ordinamento
         */
        $filtered = apply_filters('nucleo/canonical', $url);

        return is_string($filtered) ? $filtered : '';
    }

    /** Pagina N dell'archivio, come get_pagenum_link() ma senza i parametri della richiesta. */
    private static function paged(string $url, int $page): string
    {
        global $wp_rewrite;
        if (!$wp_rewrite->using_permalinks()) {
            return add_query_arg('paged', $page, $url);
        }
        // La lingua può stare nella query (?lang=it): la pagina va prima.
        [$path, $query] = [...explode('?', $url, 2), ''];
        $path = trailingslashit($path) . user_trailingslashit($wp_rewrite->pagination_base . '/' . $page, 'paged');

        return $query === '' ? $path : $path . '?' . $query;
    }
}
