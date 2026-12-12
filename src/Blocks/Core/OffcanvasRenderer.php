<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\IconSlot;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Messages\BlockMessages;

/**
 * Markup (contratto tra renderer, style.css e view.js):
 *
 * <div class="nc-offcanvas … nc-offcanvas--{left|right|bottom}[ nc-offcanvas--from-{bp}-{side}][ nc-offcanvas--inline-{bp}]" style="--nc-offcanvas-width: {larghezza}; --nc-offcanvas-height: {altezza}">
 *   <button type="button" class="nc-offcanvas__trigger" aria-expanded="false" aria-controls="{panelId}">
 *     [<span class="nc-offcanvas__trigger-icon" aria-hidden="true">svg</span>] {etichetta} (icona prima o dopo)
 *   </button>
 *   <div class="nc-offcanvas__backdrop" aria-hidden="true" hidden></div>
 *   <div class="nc-offcanvas__panel" id="{panelId}" role="dialog" aria-modal="true" aria-label="{etichetta}" tabindex="-1" hidden>
 *     [<span class="nc-offcanvas__handle" aria-hidden="true"></span>] (solo side bottom, con settings.handle)
 *     [<button type="button" class="nc-offcanvas__close" aria-label="{etichetta chiusura}"><span class="nc-offcanvas__close-icon" aria-hidden="true">svg</span></button>]
 *     figli
 *   </div>
 * </div>
 *
 * Senza JavaScript il pannello resta nascosto; view.js lo apre dal pulsante e lo chiude da Esc, dal fondo o dal pulsante di chiusura.
 * Con inlineFrom il pannello è sempre nel flusso della pagina dal punto di interruzione indicato, senza pulsante né fondo.
 */
final class OffcanvasRenderer implements Renderer
{
    private const DEFAULT_WIDTH = '20rem';
    private const DEFAULT_HEIGHT = '85vh';
    private const DEFAULT_CLOSE_ICON = 'close';
    private const BREAKPOINTS = ['md', 'lg', 'xl'];

    public function render(Node $node, RenderContext $ctx): string
    {
        $raw = $node->settings['label'] ?? null;
        $label = is_string($raw) ? trim($raw) : '';
        if ($label === '') {
            return '';
        }

        $side = in_array($node->settings['side'] ?? null, ['right', 'bottom'], true) ? $node->settings['side'] : 'left';
        $width = $this->length($node->settings['width'] ?? null, false, self::DEFAULT_WIDTH);
        $height = $this->length($node->settings['height'] ?? null, true, self::DEFAULT_HEIGHT);
        $sideFrom = $this->sideFrom($node->settings['sideFrom'] ?? null);
        $inlineFrom = $this->inlineFrom($node->settings['inlineFrom'] ?? null);
        $panelId = 'nc-offcanvas-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $node->id);

        $extra = array_values(array_filter([$sideFrom, $inlineFrom]));
        $class = esc_attr($ctx->classes($node, 'nc-offcanvas--' . $side, ...$extra));
        $text = esc_html($label);
        $trigger = IconSlot::resolve('nc/offcanvas', $node->settings, 'trigger');
        $icon = IconSlot::span($trigger['name'], 'nc-offcanvas__trigger-icon');
        if ($icon !== '') {
            // Con only l'etichetta resta per i lettori di schermo; il pulsante ha sempre un nome accessibile.
            if ($trigger['only']) {
                $text = '<span class="screen-reader-text">' . $text . '</span>';
            }
            $text = $trigger['position'] === 'end' ? $text . $icon : $icon . $text;
        }

        return '<div class="' . $class . '" style="--nc-offcanvas-width: ' . esc_attr($width) . '; --nc-offcanvas-height: ' . esc_attr($height) . '">'
            . '<button type="button" class="nc-offcanvas__trigger" aria-expanded="false" aria-controls="' . esc_attr($panelId) . '">'
            . $text . '</button>'
            . '<div class="nc-offcanvas__backdrop" aria-hidden="true" hidden></div>'
            . '<div class="nc-offcanvas__panel" id="' . esc_attr($panelId) . '" role="dialog" aria-modal="true"'
            . ' aria-label="' . esc_attr($label) . '" tabindex="-1" hidden>'
            . $this->handle($node, $side)
            . $this->closeButton($node)
            . $ctx->renderChildren($node)
            . '</div></div>';
    }

    /** Maniglia del foglio inferiore (settings.handle) come primo figlio del pannello; vuota negli altri casi. */
    private function handle(Node $node, string $side): string
    {
        if ($side !== 'bottom' || ($node->settings['handle'] ?? false) !== true) {
            return '';
        }

        return '<span class="nc-offcanvas__handle" aria-hidden="true"></span>';
    }

    /** Pulsante di chiusura come primo figlio del pannello; vuoto se non richiesto. */
    private function closeButton(Node $node): string
    {
        if (($node->settings['closeButton'] ?? false) !== true) {
            return '';
        }

        $label = BlockMessages::pick(BlockMessages::forNode($node), 'close');
        $label = $label === null ? null : trim($label);
        if ($label === null) {
            $raw = $node->settings['closeLabel'] ?? null;
            $label = is_string($raw) ? trim($raw) : '';
            if ($label === '') {
                $label = __('Close', 'nucleo');
            }
        }

        $iconName = IconSlot::resolve('nc/offcanvas', $node->settings, 'close')['name'];
        if (preg_match('/^[a-z0-9-]{1,40}$/', $iconName) !== 1) {
            $iconName = self::DEFAULT_CLOSE_ICON;
        }

        return '<button type="button" class="nc-offcanvas__close" aria-label="' . esc_attr($label) . '">'
            . '<span class="nc-offcanvas__close-icon" aria-hidden="true">' . IconRenderer::svg($iconName) . '</span>'
            . '</button>';
    }

    /** Classe del pannello laterale da un punto di interruzione in poi; vuota se assente o non valida. */
    private function sideFrom(mixed $raw): string
    {
        if (!is_array($raw)) {
            return '';
        }

        $breakpoint = $raw['breakpoint'] ?? null;
        $side = $raw['side'] ?? null;
        if (!in_array($breakpoint, self::BREAKPOINTS, true) || !in_array($side, ['left', 'right'], true)) {
            return '';
        }

        return 'nc-offcanvas--from-' . $breakpoint . '-' . $side;
    }

    /** Classe del pannello sempre nel flusso da un punto di interruzione in poi; vuota se assente o non valida. */
    private function inlineFrom(mixed $raw): string
    {
        if (!in_array($raw, self::BREAKPOINTS, true)) {
            return '';
        }

        return 'nc-offcanvas--inline-' . $raw;
    }

    /**
     * Lunghezza CSS semplice (20rem, 320px, 80vw, 50%); con altro valore usa quella predefinita.
     * L'altezza accetta anche vh e dvh.
     */
    private function length(mixed $raw, bool $height, string $default): string
    {
        $value = is_string($raw) ? trim($raw) : '';
        $units = $height ? 'rem|em|px|vw|vh|dvh|%' : 'rem|em|px|vw|%';

        return preg_match('/^\d+(\.\d+)?(' . $units . ')$/', $value) === 1 ? $value : $default;
    }
}
