<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\DynamicRenderer;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Messages\BlockMessages;

final class PaginationRenderer implements Renderer, DynamicRenderer
{
    public function render(Node $node, RenderContext $ctx): string
    {
        $data = [
            'class' => trim($ctx->classes($node)),
        ];
        $messages = BlockMessages::forNode($node);
        if ($messages !== []) {
            $data['messages'] = $messages;
        }

        return $ctx->slot('nc/pagination', $data, '');
    }

    public function renderSlot(array $data): string
    {
        $class = is_string($data['class'] ?? null) ? $data['class'] : '';

        // Con una sola pagina paginate_links() restituisce null: nessun output.
        $links = paginate_links();
        if (!is_string($links) || $links === '') {
            return '';
        }

        $label = BlockMessages::pick($data['messages'] ?? null, 'label');
        $aria = $label === null ? esc_attr__('Pagination', 'nucleo') : esc_attr($label);

        return '<nav class="' . esc_attr($class) . '" aria-label="' . $aria . '">' . $links . '</nav>';
    }
}
