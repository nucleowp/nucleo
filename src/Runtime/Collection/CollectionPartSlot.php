<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Blocks\DynamicRenderer;
use Nucleo\Runtime\Slots;

/** Pezzo di una collection fuori da essa (ADR-017): lo slot nc/collection-part disegna la parte della collection con quell'id. */
final class CollectionPartSlot implements DynamicRenderer
{
    public function renderSlot(array $data): string
    {
        $target = is_string($data['target'] ?? null) ? $data['target'] : '';
        $part = is_array($data['part'] ?? null) ? $data['part'] : null;
        if ($target === '' || $part === null) {
            return '';
        }
        $entry = CollectionIndex::entry(Slots::document(), $target);
        if ($entry === null) {
            return '';
        }
        $resolved = CollectionSlot::resolve($entry['data'], $entry['doc']);
        $page = $resolved['page'] ?? null;
        if ($resolved === null || $page === null) {
            return '';
        }

        return CollectionView::part($part, $entry['data'], $resolved['config'], $resolved['state'], $page, $target);
    }
}
