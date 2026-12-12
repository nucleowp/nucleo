<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\IconSlot;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;

final class ListRenderer implements Renderer
{
    public function render(Node $node, RenderContext $ctx): string
    {
        $icon = IconSlot::resolve('nc/list', $node->settings, 'item')['name'];

        $items = $node->content['items'] ?? [];
        // marker "dot": pallino decorativo (part dot) al posto del marcatore del browser.
        $dot = ($node->settings['marker'] ?? 'default') === 'dot' ? ' nc-list--dot' : '';
        $class = htmlspecialchars(trim($ctx->classes($node) . $dot), ENT_QUOTES, 'UTF-8');

        $html = '<ul class="' . $class . '">';
        if (is_array($items)) {
            foreach ($items as $item) {
                if (!is_string($item)) {
                    continue;
                }
                $prefix = $icon !== '' ? IconRenderer::svg($icon) : '';
                $html .= '<li>' . $prefix . $ctx->richText($item) . '</li>';
            }
        }

        return $html . '</ul>';
    }
}
