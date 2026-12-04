<?php

declare(strict_types=1);

namespace Nucleo\Sections;

defined('ABSPATH') || exit;

/**
 * Inserisce i figli di un nc/section-ref nel nodo nc/slot della sezione, nella stessa posizione.
 * Senza figli lo slot viene rimosso. Gli errori lasciano la radice invariata.
 */
final class SlotFiller
{
    private const SLOT = 'nc/slot';

    /**
     * @param array<string,mixed> $root radice della sezione
     * @param list<array<string,mixed>> $children figli del nodo nc/section-ref, già espansi
     * @return array{root: array<string,mixed>, errors: list<string>}
     */
    public static function fill(array $root, array $children): array
    {
        if (($root['type'] ?? null) === self::SLOT) {
            return ['root' => $root, 'errors' => [__('the slot cannot be the root of the section', 'nucleo')]];
        }

        $slots = self::countSlots($root);
        if ($slots > 1) {
            return ['root' => $root, 'errors' => [__('the section has more than one nc/slot', 'nucleo')]];
        }
        if ($slots === 0) {
            if ($children !== []) {
                return ['root' => $root, 'errors' => [__('the section has no nc/slot: the children of nc/section-ref have no place', 'nucleo')]];
            }

            return ['root' => $root, 'errors' => []];
        }

        return ['root' => self::replace($root, $children), 'errors' => []];
    }

    /** @param array<string,mixed> $node */
    private static function countSlots(array $node): int
    {
        $count = 0;
        $children = $node['children'] ?? null;
        if (!is_array($children)) {
            return 0;
        }
        foreach ($children as $child) {
            if (!is_array($child)) {
                continue;
            }
            $count += ($child['type'] ?? null) === self::SLOT ? 1 : self::countSlots($child);
        }

        return $count;
    }

    /**
     * @param array<string,mixed> $node
     * @param list<array<string,mixed>> $children
     * @return array<string,mixed>
     */
    private static function replace(array $node, array $children): array
    {
        $list = $node['children'] ?? null;
        if (!is_array($list)) {
            return $node;
        }

        $out = [];
        foreach ($list as $child) {
            if (is_array($child) && ($child['type'] ?? null) === self::SLOT) {
                foreach ($children as $figlio) {
                    $out[] = $figlio;
                }
                continue;
            }
            $out[] = is_array($child) ? self::replace($child, $children) : $child;
        }
        $node['children'] = $out;

        return $node;
    }
}
