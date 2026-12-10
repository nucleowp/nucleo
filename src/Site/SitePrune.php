<?php

declare(strict_types=1);

namespace Nucleo\Site;

defined('ABSPATH') || exit;

use Nucleo\Compiler\Invalidator;

/**
 * Prune della cartella del sito: documenti Nucleo e menu che non hanno più un file.
 * I documenti vanno nel cestino; i menu si eliminano (WordPress non ha un cestino dei menu),
 * tranne quelli assegnati a una posizione del tema o usati da un documento, che restano con un avviso.
 */
final class SitePrune
{
    /**
     * @param array<string,string> $files percorso → contenuto, come arriva a site-import
     * @return array{remove:list<array{path:string,kind:string,id:int}>,kept:list<array{file:string,message:string}>}
     */
    public static function plan(array $files): array
    {
        $remove = [];
        $kept = [];

        $posts = get_posts([
            'post_type' => array_keys(SiteExporter::FOLDERS),
            'post_status' => 'any',
            'numberposts' => -1,
            'meta_key' => '_nucleo_doc',
        ]);
        foreach ($posts as $post) {
            $path = SiteExporter::pathOf($post);
            if (!isset($files[$path])) {
                $remove[] = ['path' => $path, 'kind' => 'document', 'id' => $post->ID];
            }
        }

        $located = array_map('intval', array_values(get_nav_menu_locations()));
        foreach (wp_get_nav_menus() as $menu) {
            $id = (int) $menu->term_id;
            $path = 'menus/' . $menu->slug . '.json';
            if (isset($files[$path])) {
                continue;
            }
            if (in_array($id, $located, true)) {
                $kept[] = ['file' => $path, 'message' => 'kept: the menu is assigned to a theme location'];
            } elseif (Invalidator::dependents('menu:' . $id) !== []) {
                $kept[] = ['file' => $path, 'message' => 'kept: a document uses the menu'];
            } else {
                $remove[] = ['path' => $path, 'kind' => 'menu', 'id' => $id];
            }
        }

        usort($remove, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return ['remove' => $remove, 'kept' => $kept];
    }

    /**
     * @param list<array{path:string,kind:string,id:int}> $remove
     * @return list<string> percorsi rimossi davvero
     */
    public static function apply(array $remove): array
    {
        $done = [];
        foreach ($remove as $item) {
            $ok = $item['kind'] === 'menu'
                ? wp_delete_nav_menu($item['id']) === true
                : wp_trash_post($item['id']) !== false;
            if ($ok) {
                $done[] = $item['path'];
            }
        }

        return $done;
    }
}
