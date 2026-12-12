<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/** Dialogo senza nome accessibile: né label né labelledBy. */
final class DialogName implements Rule
{
    public function id(): string
    {
        return 'a11y.dialog-name';
    }

    public function severity(): Severity
    {
        return Severity::Error;
    }

    public function check(ComposedPage $page): array
    {
        $issues = [];
        foreach ($page->nodes as $entry) {
            $dialog = self::dialog($entry['node']);
            if ($dialog === null || self::named($dialog)) {
                continue;
            }

            $issues[] = new Issue(
                $this->id(),
                $this->severity(),
                sprintf(
                    /* translators: %s: block type of the node, such as nc/group. */
                    __('The dialog on the block %s has no accessible name: add a label or labelledBy to its dialog behavior.', 'nucleo'),
                    $entry['type'],
                ),
                [['doc' => $entry['doc'], 'id' => $entry['id']]],
            );
        }

        return $issues;
    }

    /**
     * @param array<string,mixed> $node
     * @return array<string,mixed>|null
     */
    private static function dialog(array $node): ?array
    {
        foreach ($node['behaviors'] ?? [] as $behavior) {
            if (is_array($behavior) && ($behavior['type'] ?? null) === 'dialog') {
                return $behavior;
            }
        }

        return null;
    }

    /** @param array<string,mixed> $dialog */
    private static function named(array $dialog): bool
    {
        foreach (['label', 'labelledBy'] as $key) {
            if (is_string($dialog[$key] ?? null) && trim($dialog[$key]) !== '') {
                return true;
            }
        }

        return false;
    }
}
