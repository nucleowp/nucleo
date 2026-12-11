<?php

declare(strict_types=1);

namespace Nucleo\Runtime;

defined('ABSPATH') || exit;

use WP_Post;
use WP_Term;

/** Disegna una scheda compilata (RenderContext::template) per un elemento: riempie i suoi slot con l'elemento in Loop. */
final class CardRenderer
{
    /**
     * @param array<string,mixed> $template {html, slots}
     * @param WP_Post|WP_Term|array<string,mixed> $item
     */
    public static function render(array $template, WP_Post|WP_Term|array $item): string
    {
        Loop::push($item);
        try {
            return self::fill($template);
        } finally {
            Loop::pop();
        }
    }

    /**
     * Riempie gli slot del template con il Loop corrente, senza elemento.
     * @param array<string,mixed> $template {html, slots}
     */
    public static function fill(array $template): string
    {
        $html = is_string($template['html'] ?? null) ? $template['html'] : '';
        $slots = [];
        foreach (is_array($template['slots'] ?? null) ? $template['slots'] : [] as $i => $slot) {
            if (is_int($i) && is_array($slot) && is_string($slot['block'] ?? null)) {
                $slots[$i] = ['block' => $slot['block'], 'data' => is_array($slot['data'] ?? null) ? $slot['data'] : []];
            }
        }
        if ($slots === []) {
            return $html;
        }

        return (new SlotRenderer())->fill($html, $slots, [Slots::class, 'render']);
    }

    /**
     * Stampa i dati slot di nc/collection e nc/query: stringa così, {html,slots} riempito, lista di template concatenata.
     */
    public static function parts(mixed $v): string
    {
        if (is_string($v)) {
            return $v;
        }
        if (!is_array($v)) {
            return '';
        }
        if (array_key_exists('html', $v)) {
            return self::fill($v);
        }

        $out = '';
        foreach ($v as $template) {
            if (is_array($template)) {
                $out .= self::fill($template);
            }
        }

        return $out;
    }
}
