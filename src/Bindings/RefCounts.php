<?php

declare(strict_types=1);

namespace Nucleo\Bindings;

defined('ABSPATH') || exit;

use Nucleo\Runtime\Collection\ContentVersion;
use WP_Query;

/** Conteggio inverso di un campo relation: campo bind nucleo refs:<tipo>.<campo> (docs/21-gruppi-e-citazioni.md). */
final class RefCounts
{
    public const PREFIX = 'refs:';
    public const LIMIT = 10000;

    /** Righe di postmeta lette per query. */
    private const CHUNK = 1000;

    /** Durata del transient: 12 ore. */
    private const TTL = 12 * HOUR_IN_SECONDS;

    /** @var array<string,array{version:int,map:array<int,int>}> mappa in memoria per richiesta */
    private static array $memo = [];

    /** Contenuti pubblicati e senza password di $type il cui campo relation $field contiene $postId. */
    public static function count(string $type, string $field, int $postId): int
    {
        return self::map($type, $field)[$postId] ?? 0;
    }

    /** @return array<int,int> id citato → numero di contenuti; in memoria per la richiesta e in transient */
    public static function map(string $type, string $field): array
    {
        $locale = determine_locale();
        $version = ContentVersion::get();
        $key = $type . '|' . $field . '|' . $locale;

        if (isset(self::$memo[$key]) && self::$memo[$key]['version'] === $version) {
            return self::$memo[$key]['map'];
        }

        $transientKey = 'nucleo_refs_' . md5($type . '|' . $field . '|' . $locale . '|' . $version);
        $map = get_transient($transientKey);
        if (!is_array($map)) {
            $map = self::build($type, $field);
            set_transient($transientKey, $map, self::TTL);
        }

        self::$memo[$key] = ['version' => $version, 'map' => $map];

        return $map;
    }

    /** @return array{0:string,1:string}|null [tipo, campo] da "refs:<tipo>.<campo>", null se il formato non torna */
    public static function parse(string $bindField): ?array
    {
        if (!str_starts_with($bindField, self::PREFIX)) {
            return null;
        }
        $parts = explode('.', substr($bindField, strlen(self::PREFIX)), 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$type, $field] = $parts;
        if (preg_match('/^[a-z0-9_-]{1,20}$/', $type) !== 1 || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $field) !== 1) {
            return null;
        }

        return [$type, $field];
    }

    /** @return array<int,int> */
    private static function build(string $type, string $field): array
    {
        global $wpdb;

        $query = new WP_Query([
            'post_type' => $type,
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
        if ($ids === []) {
            return [];
        }

        $map = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- $placeholders è una lista di %d.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ({$placeholders})",
                [$field, ...$chunk],
            ));
            // phpcs:enable
            foreach (is_array($rows) ? $rows : [] as $row) {
                $value = maybe_unserialize($row->meta_value);
                // Un valore singolo o una lista: ogni contenuto conta una volta per ogni id citato.
                foreach (array_unique(is_array($value) ? $value : [$value], SORT_REGULAR) as $cited) {
                    $citedId = is_int($cited) || is_string($cited) ? trim((string) $cited) : '';
                    if (ctype_digit($citedId) && (int) $citedId > 0) {
                        $map[(int) $citedId] = ($map[(int) $citedId] ?? 0) + 1;
                    }
                }
            }
        }

        return $map;
    }
}
