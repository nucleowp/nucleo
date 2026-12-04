<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;

/** Voce di nc/accordion: stesso markup di una voce di content.items, con i figli nel pannello. Apertura in AccordionRenderer. */
final class AccordionItemRenderer implements Renderer
{
    public function render(Node $node, RenderContext $ctx): string
    {
        $title = is_string($node->content['title'] ?? null) ? $node->content['title'] : '';
        $class = htmlspecialchars($ctx->classes($node, 'nc-accordion__item'), ENT_QUOTES, 'UTF-8');

        return '<details class="' . $class . '">'
            . '<summary>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</summary>'
            . '<div class="nc-accordion__panel">' . $ctx->renderChildren($node) . '</div>'
            . '</details>';
    }
}
