<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Behaviors\Markup;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\NodeValidator;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Schema\ValidationError;

final class ElementRenderer implements Renderer, NodeValidator
{
    public function render(Node $node, RenderContext $ctx): string
    {
        $tag = $node->settings['tag'] ?? 'div';
        $tag = is_string($tag) && ElementSpec::isTag($tag) ? $tag : 'div';

        // Ancora per i link interni: solo minuscole, cifre e trattini, altrimenti nessun id.
        $anchor = $node->settings['anchor'] ?? null;
        $id = is_string($anchor) && preg_match(Markup::ANCHOR_PATTERN, $anchor) === 1 ? ' id="' . $anchor . '"' : '';

        $class = htmlspecialchars($ctx->classes($node), ENT_QUOTES, 'UTF-8');

        $label = $node->settings['label'] ?? null;
        $aria = is_string($label) && trim($label) !== ''
            ? ' aria-label="' . htmlspecialchars(trim($label), ENT_QUOTES, 'UTF-8') . '"'
            : '';

        $attributes = '';
        $settingsAttributes = is_array($node->settings['attributes'] ?? null) ? $node->settings['attributes'] : [];
        foreach (ElementSpec::attributes($tag, $settingsAttributes) as $name => $value) {
            $attributes .= ' ' . $name;
            if ($value !== null) {
                $attributes .= '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
            }
        }

        $text = $node->content['text'] ?? null;
        $text = is_string($text) && $text !== '' ? $ctx->richText($text) : '';

        $children = ElementSpec::acceptsChildren($tag) ? $ctx->renderChildren($node) : '';

        return '<' . $tag . $id . ' class="' . $class . '"' . $aria . $attributes . '>' . $text . $children . '</' . $tag . '>';
    }

    public function validateNode(array $node, string $path): array
    {
        return ElementSpec::errors($node, $path);
    }
}
