<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Messages\BlockMessages;

/** Carosello: scroll-snap (slide) o dissolvenza (fade). Nessuno script obbligatorio; view.js collega frecce, pallini e autoplay. */
final class SliderRenderer implements Renderer
{
    private const POSITIONS = ['below', 'bottom-left', 'bottom-right', 'bottom-center'];

    /** Testi da messages del manifest (label, prev, next, pause, play, goTo, slide, roleCarousel, roleSlide). */
    public function render(Node $node, RenderContext $ctx): string
    {
        $messages = BlockMessages::forNode($node);

        $label = BlockMessages::pick($messages, 'label') ?? (is_string($node->content['label'] ?? null) && $node->content['label'] !== ''
            ? $node->content['label']
            : __('Gallery', 'nucleo'));

        $effect = ($node->settings['effect'] ?? 'slide') === 'fade' ? 'fade' : 'slide';

        $perView = $node->settings['perView'] ?? 1;
        $perView = is_int($perView) ? max(1, min(4, $perView)) : 1;
        if ($effect === 'fade') {
            // Con fade le slide stanno tutte nella stessa cella: perView non ha effetto.
            $perView = 1;
        }

        $arrows = ($node->settings['arrows'] ?? true) === true;

        $autoplay = $node->settings['autoplay'] ?? 0;
        $autoplay = is_int($autoplay) ? max(0, min(30, $autoplay)) : 0;

        $loop = ($node->settings['loop'] ?? true) === true;
        $dots = ($node->settings['dots'] ?? false) === true;
        $pauseOnHover = ($node->settings['pauseOnHover'] ?? true) === true;

        $speed = $node->settings['speed'] ?? 500;
        $speed = is_int($speed) ? max(100, min(3000, $speed)) : 500;

        $controlsPosition = $node->settings['controlsPosition'] ?? 'below';
        $controlsPosition = in_array($controlsPosition, ['bottom-left', 'bottom-right', 'bottom-center'], true)
            ? $controlsPosition
            : 'below';

        // Ogni posizione ricade su controlsPosition se manca o non è valida.
        $dotsPosition = self::position($node->settings['dotsPosition'] ?? null, $controlsPosition);
        $pausePosition = self::position($node->settings['pausePosition'] ?? null, $controlsPosition);
        $arrowsPosition = self::position($node->settings['arrowsPosition'] ?? null, $controlsPosition);

        $total = count($node->children);
        $roleSlide = self::escape(BlockMessages::pick($messages, 'roleSlide') ?? __('slide', 'nucleo'));
        $slides = '';
        foreach ($node->children as $index => $child) {
            // Il renderer dei figli lavora su un nodo contenitore: si passa il singolo figlio per avvolgerlo.
            $slideLabel = BlockMessages::pick($messages, 'slide', ['index' => $index + 1, 'total' => $total])
                ?? strtr(__('{index} / {total}', 'nucleo'), ['{index}' => (string) ($index + 1), '{total}' => (string) $total]);
            $slides .= '<div class="nc-slider__slide' . ($index === 0 ? ' is-active' : '') . '"'
                . ' role="group" aria-roledescription="' . $roleSlide . '"'
                . ' aria-label="' . self::escape($slideLabel) . '">'
                . $ctx->renderChildren(new Node($node->id, $node->type, children: [$child]))
                . '</div>';
        }

        $dotsHtml = '';
        if ($dots && $total > 0) {
            $dotsHtml = '<div class="nc-slider__dots">';
            for ($index = 0; $index < $total; $index++) {
                $dotsHtml .= '<button type="button" class="nc-slider__dot' . ($index === 0 ? ' is-active' : '') . '"'
                    . ($index === 0 ? ' aria-current="true"' : '')
                    . ' aria-label="' . self::escape(BlockMessages::pick($messages, 'goTo', ['number' => $index + 1])
                        // translators: %d: slide number, starting from 1.
                        ?? sprintf(__('Go to slide %d', 'nucleo'), $index + 1)) . '"></button>';
            }
            $dotsHtml .= '</div>';
        }

        $prevHtml = '';
        if ($arrows) {
            $prevHtml = '<button type="button" class="nc-slider__prev" aria-label="'
                . self::escape(BlockMessages::pick($messages, 'prev') ?? self::text($node, 'prevLabel', __('Previous slide', 'nucleo'))) . '"><span aria-hidden="true">←</span></button>';
        }

        $pauseHtml = '';
        if ($autoplay > 0) {
            // Dal server parte come "Pause carousel"; view.js lo passa a "Play carousel" con prefers-reduced-motion.
            $pauseLabel = self::escape(BlockMessages::pick($messages, 'pause') ?? self::text($node, 'pauseLabel', __('Pause carousel', 'nucleo')));
            $playLabel = self::escape(BlockMessages::pick($messages, 'play') ?? self::text($node, 'playLabel', __('Play carousel', 'nucleo')));
            $pauseHtml = '<button type="button" class="nc-slider__toggle" aria-label="' . $pauseLabel . '"'
                . ' data-label-pause="' . $pauseLabel . '" data-label-play="' . $playLabel . '">'
                . '<span aria-hidden="true">❚❚</span></button>';
        }

        $nextHtml = '';
        if ($arrows) {
            $nextHtml = '<button type="button" class="nc-slider__next" aria-label="'
                . self::escape(BlockMessages::pick($messages, 'next') ?? self::text($node, 'nextLabel', __('Next slide', 'nucleo'))) . '"><span aria-hidden="true">→</span></button>';
        }

        // Fuori da "below" punti e controlli stanno in un solo contenitore assoluto sopra le slide.
        $after = '';
        if ($dotsPosition === $pausePosition && $pausePosition === $arrowsPosition) {
            $controls = ($arrows || $autoplay > 0)
                ? '<div class="nc-slider__controls">' . $prevHtml . $pauseHtml . $nextHtml . '</div>'
                : '';
            $after = $dotsPosition === 'below'
                ? $dotsHtml . $controls
                : self::ui($dotsPosition, $dotsHtml . $controls);
        } else {
            // Posizioni diverse: un contenitore per posizione, con punti, poi pausa, poi frecce.
            $pauseGroup = $pauseHtml === ''
                ? ''
                : '<div class="nc-slider__controls nc-slider__pause">' . $pauseHtml . '</div>';
            $arrowsHtml = $prevHtml . $nextHtml;
            $arrowsGroup = $arrowsHtml === ''
                ? ''
                : '<div class="nc-slider__controls nc-slider__arrows">' . $arrowsHtml . '</div>';
            foreach (self::POSITIONS as $position) {
                $after .= self::ui(
                    $position,
                    ($dotsPosition === $position ? $dotsHtml : '')
                    . ($pausePosition === $position ? $pauseGroup : '')
                    . ($arrowsPosition === $position ? $arrowsGroup : '')
                );
            }
        }

        $class = self::escape($ctx->classes($node));

        $roleCarousel = self::escape(BlockMessages::pick($messages, 'roleCarousel') ?? __('carousel', 'nucleo'));

        return '<div class="' . $class . '" role="region" aria-roledescription="' . $roleCarousel . '"'
            . ' aria-label="' . self::escape($label) . '"'
            . ' data-per-view="' . $perView . '"'
            . ' data-effect="' . $effect . '"'
            . ' data-autoplay="' . $autoplay . '"'
            . ' data-loop="' . ($loop ? 'true' : 'false') . '"'
            . ' data-pause-on-hover="' . ($pauseOnHover ? 'true' : 'false') . '"'
            . ' style="--nc-slider-speed:' . $speed . 'ms">'
            . '<div class="nc-slider__track">' . $slides . '</div>'
            . $after
            . '</div>';
    }

    /**
     * Posizione valida, altrimenti il predefinito.
     */
    private static function position(mixed $value, string $fallback): string
    {
        return is_string($value) && in_array($value, self::POSITIONS, true) ? $value : $fallback;
    }

    /**
     * Contenitore di punti e controlli in una posizione; vuoto se non c'è nulla da mostrare.
     */
    private static function ui(string $position, string $inner): string
    {
        return $inner === ''
            ? ''
            : '<div class="nc-slider__ui nc-slider__ui--' . $position . '">' . $inner . '</div>';
    }

    /**
     * Testo da content, altrimenti il predefinito. Il blocco è statico: il predefinito usa la lingua di chi salva
     * (limite documentato in docs/04-blocchi.md); un testo in content vale in ogni lingua.
     */
    private static function text(Node $node, string $field, string $default): string
    {
        $value = $node->content[$field] ?? null;

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
