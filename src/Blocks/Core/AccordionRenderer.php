<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\IconSlot;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\NodeValidator;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Schema\ValidationError;

/** Basato su details/summary: nessuno script di apertura; collapseBelow usa view.js. */
final class AccordionRenderer implements Renderer, NodeValidator
{
    /** Valori di collapseBelow con la classe nc-accordion--collapse-<bp>. */
    private const COLLAPSE = ['md', 'lg', 'xl'];

    public function render(Node $node, RenderContext $ctx): string
    {
        $openFirst = ($node->settings['openFirst'] ?? false) === true;
        // Icona del summary: plus e chevron (predefinita) restano disegnati dal CSS; un'altra icona con svg è uno span a fine summary.
        $icon = IconSlot::resolve('nc/accordion', $node->settings, 'summary')['name'];
        $iconSpan = $icon === '' || $icon === 'plus' || $icon === 'chevron' ? '' : IconSlot::span($icon, 'nc-accordion__icon');

        $items = $node->content['items'] ?? [];
        $items = is_array($items) ? $items : [];
        $html = '';
        if ($node->children !== []) {
            // Voci nc/accordion-item: la prima è il primo details, quindi l'apertura va su quello.
            if ($iconSpan === '') {
                $html = $ctx->renderChildren($node);
            } else {
                // Icona propria: va nel summary di ogni voce, non in quelli annidati nei pannelli. Ogni voce si rende
                // da sola, così il primo </summary> del suo HTML è il suo.
                foreach ($node->children as $child) {
                    $one = $ctx->renderChildren(new Node($node->id, $node->type, children: [$child]));
                    $at = $child->type === 'nc/accordion-item' ? strpos($one, '</summary>') : false;
                    $html .= $at === false ? $one : substr_replace($one, $iconSpan, $at, 0);
                }
            }
            if ($openFirst) {
                $html = preg_replace('/<details(?=[\s>])/', '<details open', $html, 1) ?? $html;
            }
        } else {
            $index = 0;
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $title = is_string($item['title'] ?? null) ? $item['title'] : '';
                $body = is_string($item['html'] ?? null) ? $item['html'] : '';
                $open = $openFirst && $index === 0 ? ' open' : '';
                $index++;

                $html .= '<details class="nc-accordion__item"' . $open . '>'
                    . '<summary>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . $iconSpan . '</summary>'
                    . '<div class="nc-accordion__panel">' . $ctx->richText($body) . '</div>'
                    . '</details>';
            }
        }

        // Icona a destra del summary: il CSS la disegna, il marcatore nativo e nascosto; con un'icona propria il marcatore si nasconde.
        $modifier = $icon === 'plus' ? ' nc-accordion--plus' : ($iconSpan !== '' ? ' nc-accordion--icon' : '');
        $below = $node->settings['collapseBelow'] ?? null;
        $collapse = is_string($below) && in_array($below, self::COLLAPSE, true)
            ? ' nc-accordion--collapse-' . $below
            : '';
        $class = htmlspecialchars($ctx->classes($node) . $modifier . $collapse, ENT_QUOTES, 'UTF-8');

        $schema = '';
        if (($node->settings['faq'] ?? false) === true && (bool) apply_filters('nucleo/faq_schema', true)) {
            $schema = self::faqSchema($items);
        }

        return '<div class="' . $class . '">' . $html . '</div>' . $schema;
    }

    /**
     * Items e figli si escludono; senza nessuno l'accordion è vuoto. Il FAQ JSON-LD legge content.items.
     */
    public function validateNode(array $node, string $path): array
    {
        $content = is_array($node['content'] ?? null) ? $node['content'] : [];
        $items = is_array($content['items'] ?? null) ? $content['items'] : [];
        $children = is_array($node['children'] ?? null) ? array_values($node['children']) : [];
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $errors = [];

        if ($items !== [] && $children !== []) {
            $errors[] = new ValidationError(
                "$path/children",
                __('nc/accordion takes either content.items or nc/accordion-item children, not both', 'nucleo'),
                count($children),
                [],
                __('move the items into nc/accordion-item children, or remove the children', 'nucleo'),
                'items_and_children',
            );
        }
        if ($items === [] && $children === []) {
            $errors[] = new ValidationError(
                "$path/children",
                __('nc/accordion needs content.items or nc/accordion-item children', 'nucleo'),
                0,
                [],
                __('add one item, or nc/accordion-item children', 'nucleo'),
                'items_missing',
            );
        }
        if (($settings['faq'] ?? false) === true && $children !== []) {
            $errors[] = new ValidationError(
                "$path/settings/faq",
                __('faq needs content.items: the FAQ schema is built from the items text, not from children', 'nucleo'),
                true,
                [],
                __('turn faq off with children, or use content.items', 'nucleo'),
                'faq_with_children',
            );
        }

        return $errors;
    }

    /**
     * JSON-LD FAQPage con domande (title) e risposte (html senza tag). Vuoto se non ci sono voci valide.
     * @param array<mixed> $items
     */
    private static function faqSchema(array $items): string
    {
        $entities = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $question = is_string($item['title'] ?? null) ? trim($item['title']) : '';
            $answer = is_string($item['html'] ?? null)
                ? trim(html_entity_decode(wp_strip_all_tags($item['html']), ENT_QUOTES, 'UTF-8'))
                : '';
            if ($question === '' || $answer === '') {
                continue;
            }

            $entities[] = [
                '@type' => 'Question',
                'name' => $question,
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer],
            ];
        }

        if ($entities === []) {
            return '';
        }

        // Senza flag wp_json_encode escapa "/": "</script>" nel testo diventa "<\/script>".
        $json = wp_json_encode(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities]);

        return is_string($json) ? wp_get_inline_script_tag($json, ['type' => 'application/ld+json']) : '';
    }
}
