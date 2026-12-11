<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/** Due nc/collection dello stesso documento con lo stesso settings.prefix: la richiesta legge solo la prima. */
final class CollectionPrefixDuplicate implements Rule
{
    public function id(): string
    {
        return 'collection.prefix.duplicate';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function check(ComposedPage $page): array
    {
        $byPrefix = [];
        foreach ($page->nodes as $entry) {
            if ($entry['type'] !== 'nc/collection') {
                continue;
            }
            $byPrefix[$entry['doc']][self::prefix($entry['node'])][] = ['doc' => $entry['doc'], 'id' => $entry['id']];
        }

        $issues = [];
        foreach ($byPrefix as $groups) {
            foreach ($groups as $prefix => $nodes) {
                if (count($nodes) < 2) {
                    continue;
                }
                $issues[] = new Issue(
                    $this->id(),
                    $this->severity(),
                    sprintf(/* translators: %s: the repeated collection prefix */ __('collection.%s reads only the first collection with that prefix: give each collection its own prefix and use filters[].urlParam to share the search.', 'nucleo'), (string) $prefix),
                    $nodes,
                );
            }
        }

        return $issues;
    }

    /**
     * settings.prefix del nodo; 'f' se assente o vuoto.
     * @param array<string,mixed> $node
     */
    private static function prefix(array $node): string
    {
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $prefix = is_string($settings['prefix'] ?? null) ? trim($settings['prefix']) : '';

        return $prefix !== '' ? $prefix : 'f';
    }
}
