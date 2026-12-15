<?php

declare(strict_types=1);

namespace Nucleo\Bindings;

defined('ABSPATH') || exit;

use Nucleo\Runtime\Collection\ContentVersion;
use WP_Query;

/**
 * Contenuti di un solo tipo collegati a ogni termine di una tassonomia: term.counts.<tipo>.
 * term.count di WordPress somma tutti i tipi che usano la tassonomia; qui si conta un tipo solo,
 * con gli stessi criteri (pubblicati, collegati direttamente al termine) e senza password, come RefCounts.
 */
final class TermCounts
{
    public const LIMIT = 10000;

    private const CHUNK = 1000;

    /** Durata del transient: 12 ore. */
    private const TTL = 12 * HOUR_IN_SECONDS;

    /** @var array<string,array{version:int,map:array<int,int>}> mappa in memoria per richiesta */
    private static array $memo = [];

    public static function count(int $termId, string $taxonomy, string $postType): int
    {
        return self::map($taxonomy, $postType)[$termId] ?? 0;
    }

    /** @return array<int,int> id del termine → contenuti del tipo; in memoria per la richiesta e in transient */
    public static function map(string $taxonomy, string $postType): array
    {
        $locale = determine_locale();
        $version = ContentVersion::get();
        $key = $taxonomy . '|' . $postType . '|' . $locale;

        if (isset(self::$memo[$key]) && self::$memo[$key]['version'] === $version) {
            return self::$memo[$key]['map'];
        }

        $transientKey = 'nucleo_tcount_' . md5($key . '|' . $version);
        $map = get_transient($transientKey);
        if (!is_array($map)) {
            $map = self::build($taxonomy, $postType);
            set_transient($transientKey, $map, self::TTL);
        }

        self::$memo[$key] = ['version' => $version, 'map' => $map];

        return $map;
    }

    /** @return array<int,int> */
    private static function build(string $taxonomy, string $postType): array
    {
        global $wpdb;

        $query = new WP_Query([
            'post_type' => $postType,
            'post_status' => 'publish',
            'has_password' => false,
            'fields' => 'ids',
            'no_found_rows' => true,
            'orderby' => 'none',
            'ignore_sticky_posts' => true,
            'posts_per_page' => self::LIMIT,
        ]);
        $ids = [];
        foreach ($query->posts ?? [] as $id) {
            $ids[] = is_int($id) ? $id : $id->ID;
        }

        $map = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- $placeholders è una lista di %d.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT tt.term_id, COUNT(DISTINCT tr.object_id) AS n FROM {$wpdb->term_relationships} tr
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
                 WHERE tt.taxonomy = %s AND tr.object_id IN ({$placeholders}) GROUP BY tt.term_id",
                [$taxonomy, ...$chunk],
            ));
            // phpcs:enable
            foreach (is_array($rows) ? $rows : [] as $row) {
                $termId = (int) $row->term_id;
                $map[$termId] = ($map[$termId] ?? 0) + (int) $row->n;
            }
        }

        return $map;
    }
}
