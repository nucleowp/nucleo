<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Blocks\DynamicRenderer;
use Nucleo\Runtime\Slots;
use Nucleo\Runtime\Viewer;

/** Slot nc/collection: stato da $_GET, pagina dalla cache, markup completo. */
final class CollectionSlot implements DynamicRenderer
{
    public function renderSlot(array $data): string
    {
        $doc = Slots::document();
        $resolved = self::resolve($data, $doc);
        if ($resolved === null) {
            return '';
        }
        $config = $resolved['config'];
        $context = $resolved['context'];

        $html = CollectionView::render($data, $config, $resolved['state'], $resolved['page'], $doc, $context);
        if (!CollectionQuery::perUser($config) || !Viewer::loggedIn()) {
            return $html;
        }

        // Sorgente perUser con utente collegato: la pagina non va in cache, e la radice porta il nonce REST per view.js.
        if (!defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- costante convenzionale dei plugin di cache.
            define('DONOTCACHEPAGE', true);
        }
        $pos = strpos($html, ' data-nc-collection="');
        if ($pos === false) {
            return $html;
        }

        return substr_replace($html, ' data-rest-nonce="' . esc_attr(wp_create_nonce('wp_rest')) . '"', $pos, 0);
    }

    /**
     * Stato, contesto e pagina di una collection: gli argomenti di renderSlot e di CollectionIndex.
     * @param array<string,mixed> $data
     * @return array{config: CollectionConfig, state: CollectionState, context: array{taxonomy: string, term: int}|null, page: CollectionPage}|null null se la configurazione non è valida
     */
    public static function resolve(array $data, int $doc): ?array
    {
        $raw = $data['config'] ?? null;
        $config = is_array($raw) ? CollectionConfig::fromArray($raw) : null;
        if ($config === null) {
            return null;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filtri e paginazione pubblici della lista, in sola lettura: pickParams legge e sanifica solo i parametri della lista.
        $state = CollectionState::fromRequest($config, CollectionState::pickParams($config, $_GET));
        $template = is_array($data['template'] ?? null) ? $data['template'] : [];
        // Archivio di termine (settings.archive): il termine della pagina corrente, se la tassonomia è collegata al postType.
        $queried = get_queried_object();
        $context = $config->archive && $queried instanceof \WP_Term
            ? CollectionRest::archiveContext($config, $queried->taxonomy, (int) $queried->term_id)
            : null;
        $page = CollectionCache::page($doc, $config, $state, $template, $context);

        return ['config' => $config, 'state' => $state, 'context' => $context, 'page' => $page];
    }
}
