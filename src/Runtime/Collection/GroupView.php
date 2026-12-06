<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

/** Markup di un gruppo, comune a nc/collection e nc/query (docs/21-gruppi-e-citazioni.md, "Markup"). */
final class GroupView
{
    /**
     * <section class="{prefix}__group">: titolo, numero, schede già disegnate, link «tutti».
     *
     * @param string $prefix classe base: nc-collection o nc-query
     * @param string $idBase base univoca degli id dei titoli (nodo del documento)
     * @param array{value:string,label:string,url:string,count:int} $group label già risolta (anche per il gruppo senza valore)
     * @param string $itemsHtml schede già disegnate, con il loro contenitore
     * @param string $countText numero già formattato; '' per non mostrarlo
     * @param string $moreHtml link «tutti» già disegnato; '' senza
     */
    public static function section(string $prefix, string $idBase, GroupSpec $spec, array $group, string $itemsHtml, string $countText, string $moreHtml = ''): string
    {
        // Token del gruppo: classe sicura e id univoco; il gruppo senza valore è «none».
        $token = $group['value'] === '' ? 'none' : sanitize_html_class($group['value']);
        if ($token === '') {
            $token = 'g' . substr(md5($group['value']), 0, 8);
        }
        $id = esc_attr("$prefix-$idBase-g-$token");
        $token = esc_attr($token);

        $title = esc_html($group['label']);
        if ($group['url'] !== '') {
            $title = '<a href="' . esc_url($group['url']) . '">' . $title . '</a>';
        }
        if ($countText !== '') {
            $title .= ' <span class="' . esc_attr($prefix) . '__group-count">' . esc_html($countText) . '</span>';
        }

        $more = $moreHtml === '' ? '' : '<p class="' . esc_attr($prefix) . '__group-more">' . $moreHtml . '</p>';

        return '<section class="' . esc_attr($prefix) . '__group" data-group="' . $token . '" aria-labelledby="' . $id . '">'
            . '<' . $spec->tag . ' class="' . esc_attr($prefix) . '__group-title" id="' . $id . '">' . $title . '</' . $spec->tag . '>'
            . $itemsHtml
            . $more
            . '</section>';
    }
}
