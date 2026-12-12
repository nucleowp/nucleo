<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Core\ElementSpec;
use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/** tabindex positivo: scavalca l'ordine di tabulazione naturale del documento. */
final class TabindexPositive implements Rule
{
    public function id(): string
    {
        return 'a11y.tabindex.positive';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function check(ComposedPage $page): array
    {
        $issues = [];
        foreach ($page->nodes as $entry) {
            if ($entry['type'] !== 'nc/element') {
                continue;
            }
            $settings = is_array($entry['node']['settings'] ?? null) ? $entry['node']['settings'] : [];
            $attributes = is_array($settings['attributes'] ?? null) ? $settings['attributes'] : [];
            $tabindex = ElementSpec::tabindex($attributes);
            if ($tabindex === null || $tabindex <= 0) {
                continue;
            }

            $issues[] = new Issue(
                $this->id(),
                $this->severity(),
                sprintf(/* translators: %d: the positive tabindex */ __('A positive tabindex (%d) overrides the natural focus order: use 0, or order the elements in the document instead.', 'nucleo'), $tabindex),
                [['doc' => $entry['doc'], 'id' => $entry['id']]],
            );
        }

        return $issues;
    }
}
