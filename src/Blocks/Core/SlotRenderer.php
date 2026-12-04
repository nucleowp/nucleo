<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;

/**
 * Lo slot viene sostituito dai figli del nc/section-ref prima della compilazione.
 * Non stampa nulla.
 */
final class SlotRenderer implements Renderer
{
    public function render(Node $node, RenderContext $ctx): string
    {
        return '';
    }
}
