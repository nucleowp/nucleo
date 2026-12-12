<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;
use Nucleo\Runtime\Collection\CollectionPart;

/** Pezzo di collection fuori da essa con settings.target che non è l'id di una nc/collection del documento (ADR-017). */
final class CollectionTargetUnknown implements Rule
{
    public function id(): string
    {
        return 'collection.part.target.unknown';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function check(ComposedPage $page): array
    {
        $accepted = [];
        foreach ($page->nodes as $entry) {
            if ($entry['type'] === 'nc/collection' && is_string($entry['id'])) {
                $accepted[] = $entry['id'];
            }
        }

        $issues = [];
        foreach ($page->nodes as $entry) {
            if (!array_key_exists($entry['type'], CollectionPart::TYPES)) {
                continue;
            }
            $settings = is_array($entry['node']['settings'] ?? null) ? $entry['node']['settings'] : [];
            $target = is_string($settings['target'] ?? null) ? trim($settings['target']) : '';
            if ($target === '' || in_array($target, $accepted, true)) {
                continue;
            }
            $issues[] = new Issue(
                $this->id(),
                $this->severity(),
                sprintf(/* translators: %s: the part target that is not the id of a collection */ __('The part target "%s" is not the id of a collection in the document.', 'nucleo'), $target),
                [['doc' => $entry['doc'], 'id' => $entry['id']]],
            );
        }

        return $issues;
    }
}
