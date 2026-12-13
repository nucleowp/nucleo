<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\DynamicRenderer;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use WP_Post;

final class PostContentRenderer implements Renderer, DynamicRenderer
{
    /** Guardia statica: the_content puo' richiamare il filtro che riempie lo slot. */
    private static bool $rendering = false;

    public function render(Node $node, RenderContext $ctx): string
    {
        return $ctx->slot('nc/post-content', [
            'class' => trim($ctx->classes($node)),
        ], '');
    }

    public function renderSlot(array $data): string
    {
        $post = get_queried_object();
        if (!$post instanceof WP_Post || self::$rendering) {
            return '';
        }

        $class = is_string($data['class'] ?? null) ? $data['class'] : '';
        if (post_password_required($post)) {
            // Post protetto: al posto del contenuto il modulo della password, come fa WordPress.
            return '<div class="' . esc_attr($class) . '">' . get_the_password_form($post) . '</div>';
        }

        self::$rendering = true;
        try {
            // HTML gia' prodotto da WordPress e dai suoi filtri: non si riesegue l'escape.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro core di WordPress applicato al contenuto del post.
            $html = (string) apply_filters('the_content', $post->post_content);
        } finally {
            self::$rendering = false;
        }

        return '<div class="' . esc_attr($class) . '">' . self::headingIds($html) . '</div>';
    }

    /**
     * Dà un id ai titoli h2-h4 che non ne hanno: i link "#id" di nc/toc e delle ancore trovano il bersaglio.
     * L'id viene dal testo del titolo (sanitize_title), con -2, -3 se si ripete. Un id già presente non cambia.
     */
    public static function headingIds(string $html): string
    {
        if (stripos($html, '<h') === false) {
            return $html;
        }
        $used = [];
        if (preg_match_all('/\sid\s*=\s*["\']([^"\']+)["\']/i', $html, $m) > 0) {
            $used = array_fill_keys($m[1], true);
        }

        $out = preg_replace_callback(
            '/<h([2-4])(\s[^>]*)?>(.*?)<\/h\1>/is',
            static function (array $m) use (&$used): string {
                $attrs = $m[2];
                if (preg_match('/\sid\s*=/i', $attrs) === 1) {
                    return $m[0];
                }
                $base = sanitize_title(wp_strip_all_tags($m[3]));
                if ($base === '') {
                    return $m[0];
                }
                $id = $base;
                for ($n = 2; isset($used[$id]); $n++) {
                    $id = $base . '-' . $n;
                }
                $used[$id] = true;

                return '<h' . $m[1] . ' id="' . esc_attr($id) . '"' . $attrs . '>' . $m[3] . '</h' . $m[1] . '>';
            },
            $html,
        );

        return is_string($out) ? $out : $html;
    }

    /**
     * Titoli con id (come headingIds) dei livelli scelti, in ordine di pagina. Il testo è senza tag e senza entità.
     * @param list<string> $levels
     * @return list<array{id:string,text:string,level:string}>
     */
    public static function headings(string $html, array $levels): array
    {
        $ids = self::headingIds($html);
        if (preg_match_all('/<h([2-4])(\s[^>]*)?>(.*?)<\/h\1>/is', $ids, $m, PREG_SET_ORDER) === 0) {
            return [];
        }

        $allowed = array_flip($levels);
        $headings = [];
        foreach ($m as $h) {
            $level = 'h' . $h[1];
            if (!isset($allowed[$level])) {
                continue;
            }
            if (preg_match('/\sid\s*=\s*["\']([^"\']+)["\']/i', $h[2] ?? '', $idMatch) !== 1) {
                continue;
            }
            $headings[] = [
                'id' => $idMatch[1],
                'text' => html_entity_decode(wp_strip_all_tags($h[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'level' => $level,
            ];
        }

        return $headings;
    }
}
