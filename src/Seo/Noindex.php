<?php

declare(strict_types=1);

namespace Nucleo\Seo;

defined('ABSPATH') || exit;

use Nucleo\Compiler\ExprScopes;
use Nucleo\Expr\ExprException;
use Nucleo\Expr\Wp\Destination;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Expr\Wp\RuntimeContext;
use Nucleo\Integrations\SeoBridge;
use Nucleo\Layout\LayoutResolver;
use Nucleo\Runtime\Collection\ContentVersion;
use Nucleo\Storage\ArtifactStoreFactory;

/**
 * meta.seo.noindex del documento: true, oppure {expr} valutata a ogni richiesta. Spento se Yoast o Rank Math sono
 * attivi, perché gestiscono già il robots. Le voci dei termini escluse dalla sitemap si calcolano dalle aree archivio.
 */
final class Noindex
{
    private const TERM_LIMIT = 5000;
    private const CACHE_TTL = 12 * HOUR_IN_SECONDS;

    private static bool $added = false;

    /**
     * true, il valore costante dell'espressione, o ['expr' => ast] da valutare a ogni richiesta; false se assente o non valido.
     *
     * @param array<string,mixed> $document
     * @return bool|array<string,mixed>
     */
    public static function compile(array $document): bool|array
    {
        $noindex = $document['meta']['seo']['noindex'] ?? null;
        if ($noindex === true) {
            return true;
        }
        if (!is_array($noindex) || !is_string($noindex['expr'] ?? null)) {
            return false;
        }

        try {
            $compiled = Expr::service()->compile($noindex['expr'], ExprScopes::root($document), Destination::for('visible'));
        } catch (ExprException) {
            return false;
        }
        if ($compiled->constant) {
            return is_bool($compiled->value) ? $compiled->value : false;
        }

        return ['expr' => $compiled->ast];
    }

    /** @param mixed $compiled risultato di compile() salvato nel runtime */
    public static function holds(mixed $compiled, RuntimeContext $ctx): bool
    {
        if ($compiled === true) {
            return true;
        }
        if (is_array($compiled) && is_array($compiled['expr'] ?? null)) {
            return Expr::service()->holds($compiled['expr'], $ctx);
        }

        return false;
    }

    /** Aggiunge il robots noindex, follow se la pagina lo richiede e nessun plugin SEO lo gestisce. */
    public static function apply(mixed $compiled): void
    {
        if (SeoBridge::active() !== null) {
            return;
        }
        if (!self::holds($compiled, RuntimeContext::current())) {
            return;
        }
        if (self::$added) {
            return;
        }
        self::$added = true;
        add_filter('wp_robots', [self::class, 'robots']);
    }

    /**
     * @param array<string,mixed> $robots
     * @return array<string,mixed>
     */
    public static function robots(array $robots): array
    {
        $robots['noindex'] = true;
        $robots['follow'] = true;

        return $robots;
    }

    /** Esclude dalla sitemap i termini con noindex, se nessun plugin SEO gestisce la sitemap. */
    public static function registerSitemap(): void
    {
        if (SeoBridge::active() !== null) {
            return;
        }
        add_filter('wp_sitemaps_taxonomies_query_args', [self::class, 'sitemapArgs'], 10, 2);
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public static function sitemapArgs(array $args, string $taxonomy): array
    {
        $excluded = self::excludedTerms($taxonomy);
        if ($excluded === []) {
            return $args;
        }
        $existing = is_array($args['exclude'] ?? null) ? $args['exclude'] : [];
        $args['exclude'] = array_merge($existing, $excluded);

        return $args;
    }

    /**
     * Id dei termini la cui area archivio ha noindex che vale per il termine.
     *
     * @return list<int>
     */
    public static function excludedTerms(string $taxonomy): array
    {
        $store = ArtifactStoreFactory::create(ArtifactStoreFactory::base());
        if ($store->get('layouts') === null) {
            return [];
        }

        $key = 'nucleo_noindex_' . $taxonomy . '_' . ContentVersion::get();
        $cached = get_transient($key);
        if (is_array($cached)) {
            return array_values(array_map('intval', $cached));
        }

        $artifact = $store->get('layouts');
        $resolver = new LayoutResolver(
            is_array($artifact['map'] ?? null) ? $artifact['map'] : [],
            is_array($artifact['exclude'] ?? null) ? $artifact['exclude'] : [],
            is_array($artifact['translations'] ?? null) ? $artifact['translations'] : [],
        );

        $ids = get_terms([
            'taxonomy' => $taxonomy,
            'hide_empty' => false,
            'number' => self::TERM_LIMIT,
            'fields' => 'ids',
        ]);
        $excluded = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            $termId = (int) $id;
            $hit = $resolver->resolve('archive', ['kind' => 'term_archive', 'taxonomy' => $taxonomy, 'id' => $termId]);
            if ($hit === null) {
                continue;
            }
            $layout = $store->get('layout-' . $hit['layout']);
            $rt = is_array($layout['rt'] ?? null) ? $layout['rt'] : [];
            if (isset($rt['noindex']) && self::holds($rt['noindex'], new RuntimeContext(termId: $termId))) {
                $excluded[] = $termId;
            }
        }

        set_transient($key, $excluded, self::CACHE_TTL);

        return $excluded;
    }
}
