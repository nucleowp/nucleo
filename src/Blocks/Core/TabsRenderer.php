<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;
use Nucleo\Blocks\NodeValidator;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Schema\ValidationError;

/** Schede accessibili: senza JavaScript tutti i pannelli restano visibili; view.js attiva la navigazione. */
final class TabsRenderer implements Renderer, NodeValidator
{
    public function render(Node $node, RenderContext $ctx): string
    {
        // Ogni scheda è [titolo, classe del pannello, HTML del pannello], da nc/tab-item o da content.items.
        $entries = [];
        if ($node->children !== []) {
            foreach ($node->children as $child) {
                $entries[] = [
                    is_string($child->content['title'] ?? null) ? $child->content['title'] : '',
                    $ctx->classes($child, 'nc-tabs__panel'),
                    $ctx->renderChildren($child),
                ];
            }
        } else {
            $items = $node->content['items'] ?? [];
            foreach (is_array($items) ? $items : [] as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $entries[] = [
                    is_string($item['title'] ?? null) ? $item['title'] : '',
                    'nc-tabs__panel',
                    $ctx->richText(is_string($item['html'] ?? null) ? $item['html'] : ''),
                ];
            }
        }

        $tabs = '';
        $panels = '';
        foreach ($entries as $index => [$title, $panelClass, $body]) {
            $tabId = $node->id . '-tab-' . $index;
            $panelId = $node->id . '-panel-' . $index;
            $selected = $index === 0;

            $tabs .= '<button type="button" class="nc-tabs__tab" role="tab"'
                . ' id="' . self::escape($tabId) . '"'
                . ' aria-controls="' . self::escape($panelId) . '"'
                . ' aria-selected="' . ($selected ? 'true' : 'false') . '"'
                . ' tabindex="' . ($selected ? '0' : '-1') . '">'
                . self::escape($title)
                . '</button>';

            $panels .= '<div class="' . self::escape($panelClass) . '" role="tabpanel"'
                . ' id="' . self::escape($panelId) . '"'
                . ' aria-labelledby="' . self::escape($tabId) . '">'
                . $body
                . '</div>';
        }

        if ($entries === []) {
            return '';
        }

        $class = self::escape($ctx->classes($node));

        return '<div class="' . $class . '">'
            . '<div class="nc-tabs__list" role="tablist">' . $tabs . '</div>'
            . $panels
            . '</div>';
    }

    /**
     * Items e figli si escludono; senza nessuno le schede sono vuote.
     */
    public function validateNode(array $node, string $path): array
    {
        $content = is_array($node['content'] ?? null) ? $node['content'] : [];
        $items = is_array($content['items'] ?? null) ? $content['items'] : [];
        $children = is_array($node['children'] ?? null) ? array_values($node['children']) : [];
        $errors = [];

        if ($items !== [] && $children !== []) {
            $errors[] = new ValidationError(
                "$path/children",
                __('nc/tabs takes either content.items or nc/tab-item children, not both', 'nucleo'),
                count($children),
                [],
                __('move the items into nc/tab-item children, or remove the children', 'nucleo'),
                'items_and_children',
            );
        }
        if ($items === [] && $children === []) {
            $errors[] = new ValidationError(
                "$path/children",
                __('nc/tabs needs content.items or nc/tab-item children', 'nucleo'),
                0,
                [],
                __('add one item, or nc/tab-item children', 'nucleo'),
                'items_missing',
            );
        }

        return $errors;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
