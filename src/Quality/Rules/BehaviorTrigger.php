<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/** Comportamento toggle su un nodo che non è un nc/button: il compilatore aggiunge role="button", ma un pulsante vero è più robusto. */
final class BehaviorTrigger implements Rule
{
    public function id(): string
    {
        return 'a11y.behavior-trigger';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function check(ComposedPage $page): array
    {
        $issues = [];
        foreach ($page->nodes as $entry) {
            if ($entry['type'] === 'nc/button' || !self::hasToggle($entry['node'])) {
                continue;
            }

            $issues[] = new Issue(
                $this->id(),
                $this->severity(),
                sprintf(
                    /* translators: %s: block type of the node, such as nc/group. */
                    __('The block %s has a toggle behavior: the compiler adds role="button" and tabindex, but a real button is more robust. Use nc/button.', 'nucleo'),
                    $entry['type'],
                ),
                [['doc' => $entry['doc'], 'id' => $entry['id']]],
            );
        }

        return $issues;
    }

    /** @param array<string,mixed> $node */
    private static function hasToggle(array $node): bool
    {
        foreach ($node['behaviors'] ?? [] as $behavior) {
            if (is_array($behavior) && ($behavior['type'] ?? null) === 'toggle') {
                return true;
            }
        }

        return false;
    }
}
