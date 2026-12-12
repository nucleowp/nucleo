<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Core\ElementSpec;
use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/** aria-* che citano un id che nessun nodo della pagina ha come ancora (settings.anchor): il riferimento resta vuoto. */
final class AriaIdref implements Rule
{
    public function id(): string
    {
        return 'a11y.aria.idref';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function check(ComposedPage $page): array
    {
        $anchors = array_column($page->anchors, 'anchor');

        $issues = [];
        foreach ($page->nodes as $entry) {
            if ($entry['type'] !== 'nc/element') {
                continue;
            }
            $settings = is_array($entry['node']['settings'] ?? null) ? $entry['node']['settings'] : [];
            $attributes = is_array($settings['attributes'] ?? null) ? $settings['attributes'] : [];

            foreach (ElementSpec::idrefs($attributes) as $name => $ids) {
                foreach ($ids as $id) {
                    if (in_array($id, $anchors, true)) {
                        continue;
                    }
                    $issues[] = new Issue(
                        $this->id(),
                        $this->severity(),
                        sprintf(/* translators: 1: the aria attribute, 2: the id it cites */ __('%1$s cites the id "%2$s", but no node has it as anchor: set settings.anchor on the target, or fix the id.', 'nucleo'), $name, $id),
                        [['doc' => $entry['doc'], 'id' => $entry['id']]],
                    );
                }
            }
        }

        return $issues;
    }
}
