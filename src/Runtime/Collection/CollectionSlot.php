<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Blocks\DynamicRenderer;
use Nucleo\Runtime\Slots;

/** Slot nc/collection: stato da $_GET, pagina dalla cache, markup completo. */
final class CollectionSlot implements DynamicRenderer
{
    public function renderSlot(array $data): string
    {
        $raw = $data['config'] ?? null;
        $config = is_array($raw) ? CollectionConfig::fromArray($raw) : null;
        if ($config === null) {
            return '';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filtri e paginazione pubblici della lista, in sola lettura: pickParams legge e sanifica solo i parametri della lista.
        $state = CollectionState::fromRequest($config, CollectionState::pickParams($config, $_GET));
        $doc = Slots::document();
        $template = is_array($data['template'] ?? null) ? $data['template'] : [];
        // Archivio di termine (settings.archive): il termine della pagina corrente, se la tassonomia è collegata al postType.
        $queried = get_queried_object();
        $context = $config->archive && $queried instanceof \WP_Term
            ? CollectionRest::archiveContext($config, $queried->taxonomy, (int) $queried->term_id)
            : null;
        $page = CollectionCache::page($doc, $config, $state, $template, $context);

        return CollectionView::render($data, $config, $state, $page, $doc, $context);
    }
}
