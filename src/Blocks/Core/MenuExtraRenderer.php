<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;

/** Contenuto extra di nc/menu: MenuRenderer lo mette in un li nc-menu__extra, visibile solo nel pannello mobile. */
final class MenuExtraRenderer implements Renderer
{
    public function render(Node $node, RenderContext $ctx): string
    {
        return $ctx->renderChildren($node);
    }
}
