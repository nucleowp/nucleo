<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Core\ElementSpec;
use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/** nc/element con un ruolo che non sta sul suo tag, o none/presentation su un elemento che ARIA lascia senza ruolo (nome o tabindex). */
final class ElementRoleTag implements Rule
{
    public function id(): string
    {
        return 'a11y.element.role';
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
            $role = $attributes['role'] ?? null;
            if (!is_string($role)) {
                continue;
            }
            $tag = is_string($settings['tag'] ?? null) ? $settings['tag'] : 'div';

            $fits = ElementSpec::roleFitsTag($tag, $role);
            $ignored = in_array($role, ['none', 'presentation'], true) && $this->namedOrFocusable($settings, $attributes);
            if ($fits && !$ignored) {
                continue;
            }

            $issues[] = new Issue(
                $this->id(),
                $this->severity(),
                $fits
                    ? sprintf(/* translators: %s: the role */ __('The role "%s" is ignored here: the element has a label or a tabindex. Remove attributes.role or the label and tabindex that make it ignored.', 'nucleo'), $role)
                    : sprintf(/* translators: 1: the role, 2: the tag */ __('The role "%1$s" does not fit the %2$s tag. Use a tag that carries that role, or remove attributes.role.', 'nucleo'), $role, $tag),
                [['doc' => $entry['doc'], 'id' => $entry['id']]],
            );
        }

        return $issues;
    }

    /**
     * @param array<string,mixed> $settings
     * @param array<mixed> $attributes
     */
    private function namedOrFocusable(array $settings, array $attributes): bool
    {
        $label = is_string($settings['label'] ?? null) ? trim($settings['label']) : '';
        if ($label !== '') {
            return true;
        }
        foreach (['aria-label', 'aria-labelledby'] as $name) {
            if (is_string($attributes[$name] ?? null) && trim($attributes[$name]) !== '') {
                return true;
            }
        }
        $tabindex = ElementSpec::tabindex($attributes);

        return $tabindex !== null && $tabindex >= 0;
    }
}
