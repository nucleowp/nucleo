<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\DynamicRenderer;
use Nucleo\Blocks\IconSlot;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\NodeValidator;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Compiler\RichText;
use Nucleo\Schema\ValidationError;

/**
 * Basato su details/summary: nessuno script di apertura; collapseBelow usa view.js.
 * Con settings.field le voci vengono dalle righe di un campo ripetitore, lette a ogni richiesta.
 */
final class AccordionRenderer implements Renderer, DynamicRenderer, NodeValidator
{
    /** Valori di collapseBelow con la classe nc-accordion--collapse-<bp>. */
    private const COLLAPSE = ['md', 'lg', 'xl'];

    public function render(Node $node, RenderContext $ctx): string
    {
        $openFirst = ($node->settings['openFirst'] ?? false) === true;
        // Icona del summary: plus e chevron (predefinita) restano disegnati dal CSS; un'altra icona con svg è uno span a fine summary.
        $icon = IconSlot::resolve('nc/accordion', $node->settings, 'summary')['name'];
        $iconSpan = $icon === '' || $icon === 'plus' || $icon === 'chevron' ? '' : IconSlot::span($icon, 'nc-accordion__icon');

        // Icona a destra del summary: il CSS la disegna, il marcatore nativo e nascosto; con un'icona propria il marcatore si nasconde.
        $modifier = $icon === 'plus' ? ' nc-accordion--plus' : ($iconSpan !== '' ? ' nc-accordion--icon' : '');
        $below = $node->settings['collapseBelow'] ?? null;
        $collapse = is_string($below) && in_array($below, self::COLLAPSE, true)
            ? ' nc-accordion--collapse-' . $below
            : '';
        $classes = $ctx->classes($node) . $modifier . $collapse;

        $field = is_string($node->settings['field'] ?? null) ? $node->settings['field'] : '';
        if ($field !== '') {
            return $ctx->slot('nc/accordion', [
                'class' => $classes,
                'openFirst' => $openFirst,
                'icon' => $iconSpan,
                'faq' => ($node->settings['faq'] ?? false) === true,
                'field' => $field,
                'titleField' => self::name($node->settings['titleField'] ?? null, 'title'),
                'htmlField' => self::name($node->settings['htmlField'] ?? null, 'html'),
            ], '');
        }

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
            $list = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $list[] = [
                    'title' => is_string($item['title'] ?? null) ? $item['title'] : '',
                    'html' => is_string($item['html'] ?? null) ? $item['html'] : '',
                ];
            }
            $html = self::itemsHtml($list, $openFirst, $iconSpan, static fn (string $body): string => $ctx->richText($body));
        }

        $schema = '';
        if (($node->settings['faq'] ?? false) === true && (bool) apply_filters('nucleo/faq_schema', true)) {
            $schema = self::faqSchema($items);
        }

        return '<div class="' . htmlspecialchars($classes, ENT_QUOTES, 'UTF-8') . '">' . $html . '</div>' . $schema;
    }

    /** @param array<string,mixed> $data */
    public function renderSlot(array $data): string
    {
        $field = is_string($data['field'] ?? null) ? $data['field'] : '';
        $titleField = self::name($data['titleField'] ?? null, 'title');
        $htmlField = self::name($data['htmlField'] ?? null, 'html');

        $items = [];
        foreach (RepeaterRenderer::rows($field) ?? [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $title = is_string($row[$titleField] ?? null) ? $row[$titleField] : '';
            if (trim($title) === '') {
                continue;
            }
            $items[] = [
                'title' => $title,
                'html' => is_string($row[$htmlField] ?? null) ? $row[$htmlField] : '',
            ];
        }
        if ($items === []) {
            return '';
        }

        $class = is_string($data['class'] ?? null) ? $data['class'] : '';
        $iconSpan = is_string($data['icon'] ?? null) ? $data['icon'] : '';
        $html = self::itemsHtml($items, ($data['openFirst'] ?? false) === true, $iconSpan, [RichText::class, 'clean']);

        $schema = '';
        if (($data['faq'] ?? false) === true && (bool) apply_filters('nucleo/faq_schema', true)) {
            $schema = self::faqSchema($items);
        }

        return '<div class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '">' . $html . '</div>' . $schema;
    }

    /**
     * Items e figli si escludono; con settings.field le voci vengono dal campo e non servono né items né figli.
     * Il FAQ JSON-LD legge le voci (content.items o righe del campo).
     */
    public function validateNode(array $node, string $path): array
    {
        $content = is_array($node['content'] ?? null) ? $node['content'] : [];
        $items = is_array($content['items'] ?? null) ? $content['items'] : [];
        $children = is_array($node['children'] ?? null) ? array_values($node['children']) : [];
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $errors = [];

        $hasField = array_key_exists('field', $settings);
        $field = $settings['field'] ?? null;
        $fieldSet = is_string($field) && $field !== '';
        if ($hasField && !$fieldSet) {
            $errors[] = new ValidationError(
                "$path/settings/field",
                __('nc/accordion field must be the key of a repeater field of the post', 'nucleo'),
                $field,
                [],
                __('set the repeater field key, or remove settings.field', 'nucleo'),
                'field_missing',
            );
        }
        if ($fieldSet && ($items !== [] || $children !== [])) {
            $errors[] = new ValidationError(
                "$path/settings/field",
                __('nc/accordion reads its items from settings.field, not from content.items or children', 'nucleo'),
                $field,
                [],
                __('remove content.items and children, or remove settings.field', 'nucleo'),
                'field_and_items',
            );
        }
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
        if ($items === [] && $children === [] && !$hasField) {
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
     * Markup delle voci: titolo escapato, pannello passato da $panel (già pulito). Con $openFirst apre la prima.
     * @param list<array{title:string,html:string}> $items
     */
    private static function itemsHtml(array $items, bool $openFirst, string $iconSpan, callable $panel): string
    {
        $html = '';
        foreach ($items as $index => $item) {
            $open = $openFirst && $index === 0 ? ' open' : '';

            $html .= '<details class="nc-accordion__item"' . $open . '>'
                . '<summary>' . htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') . $iconSpan . '</summary>'
                . '<div class="nc-accordion__panel">' . $panel($item['html']) . '</div>'
                . '</details>';
        }

        return $html;
    }

    /** Nome di un sottocampo: stringa non vuota, altrimenti il default. */
    private static function name(mixed $value, string $default): string
    {
        return is_string($value) && $value !== '' ? $value : $default;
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
