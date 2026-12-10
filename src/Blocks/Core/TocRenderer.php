<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use WP_Post;

/** Indice nc/toc: <nav> con le voci come figli, o con i titoli del post se settings.source è headings; il label (translatable) è il nome accessibile della lista. */
final class TocRenderer implements Renderer
{
    private static bool $reading = false;

    private const LEVELS = ['h2', 'h3', 'h4'];

    public function render(Node $node, RenderContext $ctx): string
    {
        $raw = $node->content['label'] ?? null;
        $label = is_string($raw) ? trim($raw) : '';
        $aria = $label === '' ? '' : ' aria-label="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '"';

        $class = htmlspecialchars(trim($ctx->classes($node)), ENT_QUOTES, 'UTF-8');

        if (($node->settings['source'] ?? 'children') !== 'headings') {
            return '<nav class="' . $class . '"' . $aria . '>' . $ctx->renderChildren($node) . '</nav>';
        }

        $links = $this->headingLinks($node);
        if ($links === '') {
            return '';
        }

        return '<nav class="' . $class . '"' . $aria . '>' . $links . '</nav>';
    }

    /** Voci dai titoli del post corrente, con gli stessi id che nc/post-content assegna ai titoli. */
    private function headingLinks(Node $node): string
    {
        $id = get_the_ID();
        $post = $id === false ? null : get_post($id);
        if (!$post instanceof WP_Post) {
            return '';
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro core di WordPress applicato al contenuto del post.
        // Un nc/toc dentro il contenuto non rilegge il contenuto: niente ricorsione.
        if (self::$reading) {
            return '';
        }
        self::$reading = true;
        try {
            $html = (string) apply_filters('the_content', $post->post_content);
        } finally {
            self::$reading = false;
        }

        $out = '';
        foreach (PostContentRenderer::headings($html, self::levels($node)) as $heading) {
            $out .= '<a class="nc-toc-' . $heading['level'] . '" href="#' . htmlspecialchars($heading['id'], ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($heading['text'], ENT_QUOTES, 'UTF-8') . '</a>';
        }

        return $out;
    }

    /** @return list<string> */
    private static function levels(Node $node): array
    {
        $raw = $node->settings['levels'] ?? null;
        if (!is_array($raw)) {
            return ['h2', 'h3'];
        }

        return array_values(array_filter(
            $raw,
            static fn (mixed $level): bool => is_string($level) && in_array($level, self::LEVELS, true),
        ));
    }
}
