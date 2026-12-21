<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Abilities\RateLimiter;
use Nucleo\Compiler\ContentLocale;
use Nucleo\Support\ClientIp;

/** GET nucleo/v1/collection/<doc>/<node>: frammento HTML dei risultati e conteggi. */
final class CollectionRest
{
    private const REST_NAMESPACE = 'nucleo/v1';
    private const ROUTE = '/collection/(?P<doc>\d+)/(?P<node>[a-z0-9]+)';
    private const CACHE_CONTROL = 'public, max-age=60';
    /** Sorgente perUser: la risposta dipende dall'utente, mai in cache né nel browser né nei proxy. */
    private const PER_USER_CACHE_CONTROL = 'private, no-store';

    /**
     * Lista pubblica in sola lettura: restituisce solo contenuti pubblicati della collezione del documento, con un
     * limite di frequenza per IP.
     */
    public static function publicReadEndpoint(): bool
    {
        return true;
    }

    public static function register(): void
    {
        register_rest_route(self::REST_NAMESPACE, self::ROUTE, [
            'methods' => 'GET',
            'callback' => [self::class, 'handle'],
            'permission_callback' => [self::class, 'publicReadEndpoint'],
        ]);
    }

    /** @return \WP_REST_Response|\WP_Error */
    public static function handle(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        if (!RateLimiter::hit('coll|' . ClientIp::get(), 60, 60)) {
            return new \WP_Error('rate_limited', 'Too many requests', ['status' => 429]);
        }

        $doc = (int) $request->get_param('doc');
        $node = (string) $request->get_param('node');

        $post = $doc > 0 ? get_post($doc) : null;
        if (!$post instanceof \WP_Post || $post->post_status !== 'publish' || $post->post_password !== '') {
            return self::notFound();
        }

        $data = self::slotData($post->ID, $node);
        if ($data === null) {
            return self::notFound();
        }

        $raw = $data['config'] ?? null;
        $config = is_array($raw) ? CollectionConfig::fromArray($raw) : null;
        if ($config === null) {
            return self::notFound();
        }

        $query = $request->get_query_params();
        $params = CollectionState::pickParams($config, $query);
        $state = CollectionState::fromRequest($config, $params);
        $template = is_array($data['template'] ?? null) ? $data['template'] : [];
        $append = ($query['append'] ?? null) === '1';
        $context = self::requestContext($doc, $node, $config, $query);

        // Query e schede nella lingua del documento: con un plugin multilingua il documento è la traduzione di una lingua.
        // La cache distingue già per documento.
        $body = ContentLocale::runForPost($post->ID, static function () use ($doc, $config, $state, $template, $data, $append, $context): array {
            $page = CollectionCache::page($doc, $config, $state, $template, $context);

            return [
                'ok' => true,
                'html' => CollectionView::results($data, $config, $state, $page, $append),
                'count' => $page->total,
                'page' => $page->page,
                'pages' => $page->pages,
                'counts' => $page->counts,
                'status' => CollectionView::countText(CollectionView::statusData($data), $page->total, CollectionView::usedText($config, $state, $page), CollectionView::shownCount($page)),
            ];
        });
        $response = new \WP_REST_Response($body);
        $private = CollectionQuery::perUser($config) || CollectionView::statusReadsRequest($data);
        $response->header('Cache-Control', $private ? self::PER_USER_CACHE_CONTROL : self::CACHE_CONTROL);

        return $response;
    }

    /**
     * Firma del contesto di archivio (ctx) per il documento, il nodo e il termine: la stampa CollectionView e la verifica
     * requestContext. Senza firma valida il parametro ctx non ha effetto.
     */
    public static function signature(int $doc, string $node, string $taxonomy, int $term): string
    {
        return substr(wp_hash("coll|$doc|$node|$taxonomy:$term"), 0, 16);
    }

    /**
     * Contesto di archivio di un termine (settings.archive): null se la sorgente non è posts, l'opzione è spenta o la
     * tassonomia non è ammessa per il postType.
     * @return array{taxonomy: string, term: int}|null
     */
    public static function archiveContext(CollectionConfig $config, string $taxonomy, int $term): ?array
    {
        if (!$config->archive || $config->source !== 'posts' || $term < 1) {
            return null;
        }
        if (!CollectionQuery::taxonomyAllowed($taxonomy) || !is_object_in_taxonomy($config->postType, $taxonomy)) {
            return null;
        }

        return ['taxonomy' => $taxonomy, 'term' => $term];
    }

    /**
     * Contesto dalla richiesta: ctx "<taxonomy>:<id>" e sig firmati; firma errata o ctx malformato → null.
     * @param array<string,mixed> $query
     * @return array{taxonomy: string, term: int}|null
     */
    private static function requestContext(int $doc, string $node, CollectionConfig $config, array $query): ?array
    {
        $ctx = $query['ctx'] ?? null;
        $sig = $query['sig'] ?? null;
        if (!is_string($ctx) || !is_string($sig) || preg_match('/\A([a-z0-9_-]{1,32}):([1-9]\d{0,9})\z/', $ctx, $m) !== 1) {
            return null;
        }
        $taxonomy = $m[1];
        $term = (int) $m[2];
        if (!hash_equals(self::signature($doc, $node, $taxonomy, $term), $sig)) {
            return null;
        }

        return self::archiveContext($config, $taxonomy, $term);
    }

    /**
     * Dati dello slot nc/collection con il nodo indicato nel meta _nucleo_rt del documento; null se assente.
     * @return array<string,mixed>|null
     */
    private static function slotData(int $doc, string $node): ?array
    {
        $rt = get_post_meta($doc, '_nucleo_rt', true);
        if (!is_array($rt) || !is_array($rt['slots'] ?? null)) {
            return null;
        }
        foreach ($rt['slots'] as $slot) {
            if (!is_array($slot) || ($slot['block'] ?? null) !== 'nc/collection') {
                continue;
            }
            $data = $slot['data'] ?? null;
            if (is_array($data) && ($data['node'] ?? null) === $node) {
                return $data;
            }
        }

        return null;
    }

    private static function notFound(): \WP_Error
    {
        return new \WP_Error('nucleo_collection_not_found', 'Not found', ['status' => 404]);
    }
}
