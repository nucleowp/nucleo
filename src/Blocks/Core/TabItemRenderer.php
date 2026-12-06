<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;

/** Voce di nc/tabs: titolo e pannello sono letti da TabsRenderer, qui solo i figli se il blocco è usato fuori da nc/tabs. */
final class TabItemRenderer implements Renderer
{
    public function render(Node $node, RenderContext $ctx): string
    {
        $class = htmlspecialchars($ctx->classes($node), ENT_QUOTES, 'UTF-8');

        return '<div class="' . $class . '">' . $ctx->renderChildren($node) . '</div>';
    }
}
