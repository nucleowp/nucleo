<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Core\ElementSpec;
use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/** Più landmark dello stesso ruolo senza etichetta distinta: il visitatore non li distingue nell'elenco dei punti di riferimento. */
final class LandmarkUnlabeled implements Rule
{
    /** nc/section: il ruolo landmark del suo settings.tag. */
    private const SECTION_ROLES = ['nav' => 'navigation', 'aside' => 'complementary', 'main' => 'main'];

    public function id(): string
    {
        return 'a11y.landmark.unlabeled';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function check(ComposedPage $page): array
    {
        $groups = [];
        foreach ($page->nodes as $entry) {
            $role = $this->landmarkRole($entry);
            if ($role !== null) {
                $groups[$role][] = ['entry' => $entry, 'label' => $this->label($entry)];
            }
        }

        $issues = [];
        foreach ($groups as $role => $members) {
            if (count($members) < 2) {
                continue;
            }
            $labels = array_column($members, 'label');
            if (!in_array('', $labels, true) && count(array_unique($labels)) === count($labels)) {
                continue;
            }
            $first = null;
            foreach ($members as $member) {
                if ($member['entry']['type'] === 'nc/element') {
                    $first = $member['entry'];
                    break;
                }
            }
            if ($first === null) {
                continue;
            }
            $ids = array_map(static fn (array $member): string => $member['entry']['id'], $members);

            $issues[] = new Issue(
                $this->id(),
                $this->severity(),
                sprintf(/* translators: 1: the landmark role, 2: the ids of the landmarks */ __('More than one "%1$s" landmark and not all have a distinct label: give each one a different settings.label (nodes: %2$s).', 'nucleo'), (string) $role, implode(', ', $ids)),
                [['doc' => $first['doc'], 'id' => $first['id']]],
            );
        }

        return $issues;
    }

    /**
     * Ruolo landmark del nodo, o null se non è un landmark.
     *
     * @param array{doc:string,id:string,type:string,node:array<string,mixed>} $entry
     */
    private function landmarkRole(array $entry): ?string
    {
        $settings = $this->settings($entry);
        if ($entry['type'] === 'nc/section') {
            $tag = $settings['tag'] ?? null;

            return is_string($tag) ? (self::SECTION_ROLES[$tag] ?? null) : null;
        }
        if ($entry['type'] !== 'nc/element') {
            return null;
        }

        $attributes = $this->attributes($settings);
        $explicit = is_string($attributes['role'] ?? null) ? $attributes['role'] : null;
        $tag = is_string($settings['tag'] ?? null) ? $settings['tag'] : 'div';

        $role = ElementSpec::effectiveRole($tag, $explicit);
        if (!in_array($role, ElementSpec::LANDMARK_ROLES, true)) {
            return null;
        }
        // header e footer sono landmark solo con un ruolo esplicito
        if (in_array($tag, ['header', 'footer'], true) && ($explicit === null || !in_array($explicit, ElementSpec::ROLES, true))) {
            return null;
        }
        // region (implicito da section o esplicito) è landmark solo se ha un'etichetta
        if ($role === 'region' && $this->label($entry) === '') {
            return null;
        }

        return $role;
    }

    /**
     * Etichetta del nodo: settings.label, altrimenti aria-labelledby come testo; stringa vuota se assente.
     *
     * @param array{doc:string,id:string,type:string,node:array<string,mixed>} $entry
     */
    private function label(array $entry): string
    {
        $settings = $this->settings($entry);
        $label = is_string($settings['label'] ?? null) ? trim($settings['label']) : '';
        if ($label !== '') {
            return $label;
        }
        $attributes = $this->attributes($settings);

        return is_string($attributes['aria-labelledby'] ?? null) ? trim($attributes['aria-labelledby']) : '';
    }

    /**
     * @param array{doc:string,id:string,type:string,node:array<string,mixed>} $entry
     * @return array<string,mixed>
     */
    private function settings(array $entry): array
    {
        return is_array($entry['node']['settings'] ?? null) ? $entry['node']['settings'] : [];
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<mixed>
     */
    private function attributes(array $settings): array
    {
        return is_array($settings['attributes'] ?? null) ? $settings['attributes'] : [];
    }
}
