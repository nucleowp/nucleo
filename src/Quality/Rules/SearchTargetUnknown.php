<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/** nc/search con settings.target che nessuna nc/collection del documento espone come filtro di ricerca. */
final class SearchTargetUnknown implements Rule
{
    public function id(): string
    {
        return 'collection.search.target.unknown';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function check(ComposedPage $page): array
    {
        $accepted = [];
        foreach ($page->nodes as $entry) {
            if ($entry['type'] === 'nc/collection') {
                $accepted[$entry['doc']] = [...($accepted[$entry['doc']] ?? []), ...self::searchNames($entry['node'])];
            }
        }

        $issues = [];
        foreach ($page->nodes as $entry) {
            if ($entry['type'] !== 'nc/search') {
                continue;
            }
            $settings = is_array($entry['node']['settings'] ?? null) ? $entry['node']['settings'] : [];
            $target = is_string($settings['target'] ?? null) ? trim($settings['target']) : '';
            if ($target === '' || in_array($target, $accepted[$entry['doc']] ?? [], true)) {
                continue;
            }
            $issues[] = new Issue(
                $this->id(),
                $this->severity(),
                sprintf(/* translators: %s: the search target that matches no collection */ __('The search target "%s" matches no search filter of a collection in the document.', 'nucleo'), $target),
                [['doc' => $entry['doc'], 'id' => $entry['id']]],
            );
        }

        return $issues;
    }

    /**
     * Nomi di parametro con cui una nc/collection riceve la ricerca: '<prefix>_<key>' per ogni filtro search,
     * e il suo urlParam se dichiarato.
     *
     * @param array<string,mixed> $node
     * @return list<string>
     */
    private static function searchNames(array $node): array
    {
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $prefix = is_string($settings['prefix'] ?? null) ? trim($settings['prefix']) : '';
        $prefix = $prefix !== '' ? $prefix : 'f';

        $names = [];
        foreach (is_array($settings['filters'] ?? null) ? $settings['filters'] : [] as $filter) {
            if (!is_array($filter) || ($filter['type'] ?? null) !== 'search') {
                continue;
            }
            if (is_string($filter['key'] ?? null) && trim($filter['key']) !== '') {
                $names[] = $prefix . '_' . trim($filter['key']);
            }
            if (is_string($filter['urlParam'] ?? null) && trim($filter['urlParam']) !== '') {
                $names[] = trim($filter['urlParam']);
            }
        }

        return $names;
    }
}
