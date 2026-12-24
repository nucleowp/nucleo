<?php

declare(strict_types=1);

namespace Nucleo\Seo;

defined('ABSPATH') || exit;

use Nucleo\Compiler\ExprScopes;
use Nucleo\Content\PageSettings;
use Nucleo\Expr\ExprException;
use Nucleo\Expr\Wp\Destination;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Expr\Wp\RuntimeContext;
use Nucleo\Integrations\SeoBridge;
use Nucleo\Layout\LayoutResolver;
use Nucleo\Layout\PostTypes;
use Nucleo\Layout\RequestContext;
use Nucleo\Runtime\Areas;
use Nucleo\Runtime\Collection\ContentVersion;
use Nucleo\Storage\ArtifactStore;
use Nucleo\Storage\ArtifactStoreFactory;

/**
 * meta.seo.noindex del documento: true, oppure {expr} valutata a ogni richiesta. Spento se Yoast o Rank Math sono
 * attivi, perché gestiscono già il robots. Le voci escluse dalla sitemap si calcolano con le regole della pagina: documento e layout.
 */
final class Noindex
{
    private const LIMIT = 5000;
    private const CHUNK = 200;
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

    /** Esclude dalla sitemap i contenuti e i termini con noindex, se nessun plugin SEO gestisce la sitemap. */
    public static function registerSitemap(): void
    {
        if (SeoBridge::active() !== null) {
            return;
        }
        add_filter('wp_sitemaps_taxonomies_query_args', [self::class, 'sitemapArgs'], 10, 2);
        add_filter('wp_sitemaps_posts_query_args', [self::class, 'sitemapPostArgs'], 10, 2);
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public static function sitemapArgs(array $args, string $taxonomy): array
    {
        return self::without($args, 'exclude', self::excludedTerms($taxonomy));
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public static function sitemapPostArgs(array $args, string $postType): array
    {
        return self::without($args, 'post__not_in', self::excludedPosts($postType));
    }

    /**
     * Id dei termini la cui area archivio ha noindex che vale per il termine.
     *
     * @return list<int>
     */
    public static function excludedTerms(string $taxonomy): array
    {
        $store = ArtifactStoreFactory::create(ArtifactStoreFactory::base());
        $artifact = $store->get('layouts');
        if ($artifact === null) {
            return [];
        }

        return self::cached($store, 'term_' . $taxonomy, $artifact, static function () use ($store, $artifact, $taxonomy): array {
            $resolver = self::resolver($artifact);
            $ids = get_terms([
                'taxonomy' => $taxonomy,
                'hide_empty' => false,
                'number' => self::LIMIT,
                'fields' => 'ids',
            ]);
            $excluded = [];
            foreach (is_array($ids) ? $ids : [] as $id) {
                $termId = (int) $id;
                $hit = $resolver->resolve('archive', ['kind' => 'term_archive', 'taxonomy' => $taxonomy, 'id' => $termId]);
                if ($hit !== null && self::holds(self::ofLayout($store, $hit['layout']), new RuntimeContext(termId: $termId))) {
                    $excluded[] = $termId;
                }
            }

            return $excluded;
        });
    }

    /**
     * Id dei contenuti pubblicati la cui pagina ha noindex, dal documento o da uno dei layout che la compongono.
     *
     * @return list<int>
     */
    public static function excludedPosts(string $postType): array
    {
        $store = ArtifactStoreFactory::create(ArtifactStoreFactory::base());
        $artifact = $store->get('layouts') ?? [];

        return self::cached($store, 'post_' . $postType, $artifact, static function () use ($store, $artifact, $postType): array {
            $resolver = self::resolver($artifact);
            $woocommerce = class_exists('WooCommerce');
            $excluded = [];
            foreach (array_chunk(self::candidates($store, $artifact, $postType, $woocommerce), self::CHUNK) as $chunk) {
                foreach (self::posts($postType, ['post__in' => $chunk, 'posts_per_page' => self::CHUNK]) as $post) {
                    if ($post instanceof \WP_Post && self::postHolds($store, $resolver, $post, $woocommerce)) {
                        $excluded[] = $post->ID;
                    }
                }
                // I documenti sono grandi: la memoria si libera a ogni gruppo.
                if (wp_cache_supports('flush_runtime')) {
                    wp_cache_flush_runtime();
                }
            }

            return $excluded;
        });
    }

    /** Stesse regole della pagina: documento (solo se la pagina mostra quel contenuto), poi ogni layout di Areas::plan(). */
    private static function postHolds(ArtifactStore $store, LayoutResolver $resolver, \WP_Post $post, bool $woocommerce): bool
    {
        $ctx = new RuntimeContext(postId: $post->ID);
        $request = RequestContext::forPost($post);
        $singular = $request['kind'] === 'singular';
        if ($singular) {
            $rt = get_post_meta($post->ID, '_nucleo_rt', true);
            if (self::holds(is_array($rt) ? ($rt['noindex'] ?? null) : null, $ctx)) {
                return true;
            }
        }
        foreach (Areas::plan($resolver, $request, $singular ? $post->ID : 0, null, $woocommerce) as $hit) {
            if (self::holds(self::ofLayout($store, $hit['layout']), $ctx)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Contenuti da valutare: con un'espressione nel documento, con un layout scelto nella pagina, o raggiunti da una
     * condizione di un layout con noindex. Il tipo intero solo se la condizione può valere per ogni suo contenuto.
     *
     * @param array<string,mixed> $artifact
     * @return list<int>
     */
    private static function candidates(ArtifactStore $store, array $artifact, string $postType, bool $woocommerce): array
    {
        $ids = [
            ...self::ids($postType, ['meta_key' => '_nucleo_rt', 'meta_value' => '"noindex";a:', 'meta_compare' => 'LIKE']),
            ...self::ids($postType, ['meta_key' => PageSettings::META, 'meta_compare' => 'EXISTS']),
        ];
        if ($postType === 'page') {
            // Pagine che mostrano la home, il blog e il negozio: i loro layout sono anche quelli degli archivi.
            $shop = function_exists('wc_get_page_id') ? wc_get_page_id('shop') : 0;
            $ids = [...$ids, get_option('page_on_front'), get_option('page_for_posts'), $shop];
        }
        foreach (is_array($artifact['map'] ?? null) ? $artifact['map'] : [] as $area => $keys) {
            if (!is_array($keys) || !Areas::applies((string) $area, ['kind' => 'singular', 'type' => $postType], $woocommerce)) {
                continue;
            }
            foreach ($keys as $key => $entries) {
                [$kind, $value] = [...explode(':', (string) $key, 2), ''];
                $all = in_array($kind, ['site', 'term', 'author', 'product_type'], true) || $key === 'type:' . $postType;
                if ((!$all && $kind !== 'post') || !self::anyNoindex($store, $artifact, is_array($entries) ? $entries : [])) {
                    continue;
                }
                if ($all) {
                    return self::ids($postType, []);
                }
                $ids[] = $value;
            }
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    }

    /**
     * @param array<string,mixed> $artifact
     * @param array<mixed> $entries voci della mappa: [id del layout, priorità, lingue]
     */
    private static function anyNoindex(ArtifactStore $store, array $artifact, array $entries): bool
    {
        foreach ($entries as $entry) {
            $id = is_array($entry) ? (int) ($entry[0] ?? 0) : 0;
            foreach ([$id, ...array_values((array) ($artifact['translations'][$id] ?? []))] as $layout) {
                if (self::ofLayout($store, (int) $layout) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /** noindex compilato di un layout; null se non c'è. */
    private static function ofLayout(ArtifactStore $store, int $layout): mixed
    {
        return $store->get('layout-' . $layout)['rt']['noindex'] ?? null;
    }

    /**
     * @param array<string,mixed> $args
     * @return array<int|\WP_Post>
     */
    private static function posts(string $postType, array $args): array
    {
        return get_posts($args + [
            'post_type' => $postType,
            'post_status' => 'publish',
            'posts_per_page' => self::LIMIT,
            'orderby' => 'ID',
            'order' => 'ASC',
            'no_found_rows' => true,
        ]);
    }

    /**
     * @param array<string,mixed> $args
     * @return list<int>
     */
    private static function ids(string $postType, array $args): array
    {
        $found = self::posts($postType, ['fields' => 'ids'] + $args);

        return array_values(array_map(static fn (int|\WP_Post $post): int => $post instanceof \WP_Post ? $post->ID : $post, $found));
    }

    /** @param array<string,mixed> $artifact */
    private static function resolver(array $artifact): LayoutResolver
    {
        return new LayoutResolver(
            is_array($artifact['map'] ?? null) ? $artifact['map'] : [],
            is_array($artifact['exclude'] ?? null) ? $artifact['exclude'] : [],
            is_array($artifact['translations'] ?? null) ? $artifact['translations'] : [],
        );
    }

    /**
     * Esclusi in cache finché non cambiano i contenuti, le condizioni dei layout o il noindex di un layout pubblicato.
     *
     * @param array<string,mixed> $artifact
     * @param callable():list<int> $compute
     * @return list<int>
     */
    private static function cached(ArtifactStore $store, string $name, array $artifact, callable $compute): array
    {
        $noindex = [];
        foreach (self::ids(PostTypes::LAYOUT, []) as $layout) {
            $noindex[$layout] = self::ofLayout($store, $layout);
        }
        $state = [ContentVersion::get(), $artifact, array_filter($noindex)];
        $key = 'nucleo_noindex_' . $name . '_' . md5((string) wp_json_encode($state));
        $cached = get_transient($key);
        if (is_array($cached)) {
            return array_values(array_map('intval', $cached));
        }
        $ids = $compute();
        set_transient($key, $ids, self::CACHE_TTL);

        return $ids;
    }

    /**
     * @param array<string,mixed> $args
     * @param list<int> $ids
     * @return array<string,mixed>
     */
    private static function without(array $args, string $name, array $ids): array
    {
        if ($ids !== []) {
            $args[$name] = array_values(array_unique([...(is_array($args[$name] ?? null) ? $args[$name] : []), ...$ids]));
        }

        return $args;
    }
}
