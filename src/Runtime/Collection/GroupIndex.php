<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Content\ModelRepository;

/** Gruppi di una lista di risultati (docs/21-gruppi-e-citazioni.md, "Algoritmo"). */
final class GroupIndex
{
    private const CHUNK = 1000;

    /**
     * @param list<int> $ids risultati nell'ordine della collezione (al più 1000)
     * @param list<string> $chosen valori scelti nel filtro sullo stesso campo; [] senza filtro
     * @return list<array{value:string,label:string,url:string,count:int,ids:list<int>}>
     *   ordinati per $spec; il gruppo senza valore (value '', label '') è l'ultimo e c'è solo con $spec->missing
     */
    public static function build(GroupSpec $spec, string $postType, array $ids, array $chosen = []): array
    {
        if ($ids === []) {
            return [];
        }
        $entries = $spec->kind === 'tax'
            ? self::taxEntries($spec->key, $ids, $spec->link)
            : self::fieldEntries($spec, $postType, $ids);

        $groups = [];
        $missing = [];
        foreach ($ids as $id) {
            if ($entries[$id] === []) {
                $missing[] = $id;
                continue;
            }
            foreach ($entries[$id] as $entry) {
                $groups[$entry['value']] ??= $entry + ['ids' => []];
                $groups[$entry['value']]['ids'][] = $id;
            }
        }
        if ($chosen !== []) {
            $groups = array_filter($groups, static fn (array $group): bool => in_array($group['value'], $chosen, true));
            $missing = [];
        }

        usort($groups, static function (array $a, array $b) use ($spec): int {
            if ($spec->orderby === 'count' && count($a['ids']) !== count($b['ids'])) {
                $cmp = count($a['ids']) <=> count($b['ids']);

                return $spec->order === 'desc' ? -$cmp : $cmp;
            }
            $cmp = self::natural($a, $b);

            return $spec->orderby === 'natural' && $spec->order === 'desc' ? -$cmp : $cmp;
        });

        $result = [];
        foreach ($groups as $group) {
            $result[] = [
                'value' => $group['value'],
                'label' => $group['label'],
                'url' => $group['url'],
                'count' => count($group['ids']),
                'ids' => $group['ids'],
            ];
        }
        if ($missing !== [] && $spec->missing) {
            $result[] = ['value' => '', 'label' => '', 'url' => '', 'count' => count($missing), 'ids' => $missing];
        }

        return $result;
    }

    /**
     * Ordine naturale: posizione nelle opzioni del modello se presente, poi etichetta senza distinzione di maiuscole.
     *
     * @param array{value:string,label:string,rank:int|null} $a
     * @param array{value:string,label:string,rank:int|null} $b
     */
    private static function natural(array $a, array $b): int
    {
        if ($a['rank'] !== null && $b['rank'] !== null && $a['rank'] !== $b['rank']) {
            return $a['rank'] <=> $b['rank'];
        }

        return strnatcasecmp($a['label'], $b['label']) ?: strcmp($a['value'], $b['value']);
    }

    /**
     * Valori dei campi di ogni id: id => [valore => voce]. Un id senza valori validi ha lista vuota.
     *
     * @param list<int> $ids
     * @return array<int,array<string,array{value:string,label:string,url:string,rank:int|null}>>
     */
    private static function fieldEntries(GroupSpec $spec, string $postType, array $ids): array
    {
        global $wpdb;
        $field = self::field($postType, $spec->key);
        $options = $spec->fieldType === 'select' ? CollectionQuery::fieldOptions($field) : [];
        $targets = $spec->fieldType === 'relation' ? CollectionQuery::relationTargets($postType, $spec->key) : [];
        $raw = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- $placeholders è una lista di %d.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ({$placeholders})",
                $spec->key,
                ...$chunk,
            ));
            // phpcs:enable
            foreach (is_array($rows) ? $rows : [] as $row) {
                $raw[(int) $row->post_id][] = maybe_unserialize($row->meta_value);
            }
        }

        $entries = [];
        foreach ($ids as $id) {
            $entries[$id] = [];
            foreach ($raw[$id] ?? [] as $value) {
                foreach (is_array($value) ? $value : [$value] as $item) {
                    $entry = self::fieldEntry($spec, $field, $options, $targets, $item);
                    if ($entry !== null) {
                        $entries[$id][$entry['value']] = $entry;
                    }
                }
            }
        }

        return $entries;
    }

    /**
     * Voce di un valore del campo, o null se il valore non vale (bozza, booleano falso, testo vuoto).
     *
     * @param array<string,mixed>|null $field
     * @param list<array{value:string,label:string}> $options
     * @param list<string> $targets tipi di destinazione di una relation
     * @return array{value:string,label:string,url:string,rank:int|null}|null
     */
    private static function fieldEntry(GroupSpec $spec, ?array $field, array $options, array $targets, mixed $item): ?array
    {
        if (!is_scalar($item)) {
            return null;
        }
        $value = (string) $item;
        if ($spec->fieldType === 'relation') {
            $post = preg_match('/\A[1-9]\d{0,18}\z/', $value) === 1 ? get_post((int) $value) : null;
            if (
                !$post instanceof \WP_Post
                || $post->post_status !== 'publish'
                || $post->post_password !== ''
                || !in_array($post->post_type, $targets, true)
            ) {
                return null;
            }
            $url = $spec->link ? get_permalink($post) : '';

            return ['value' => (string) $post->ID, 'label' => $post->post_title, 'url' => is_string($url) ? $url : '', 'rank' => null];
        }
        if ($spec->fieldType === 'boolean') {
            if (!in_array($item, ['1', 1, true, 'true'], true)) {
                return null;
            }

            return ['value' => '1', 'label' => (string) ($field['label'] ?? $spec->key), 'url' => '', 'rank' => null];
        }
        if ($value === '') {
            return null;
        }
        // Valore fuori dalle opzioni del modello: etichetta uguale al valore, in fondo.
        $rank = count($options);
        $label = $value;
        foreach ($options as $index => $option) {
            if ($option['value'] === $value) {
                $rank = $index;
                $label = $option['label'];
                break;
            }
        }

        return ['value' => $value, 'label' => $label, 'url' => '', 'rank' => $rank];
    }

    /**
     * Termini della tassonomia di ogni id: id => [slug => voce].
     *
     * @param list<int> $ids
     * @return array<int,array<string,array{value:string,label:string,url:string,rank:int|null}>>
     */
    private static function taxEntries(string $taxonomy, array $ids, bool $link): array
    {
        $entries = array_fill_keys($ids, []);
        $terms = wp_get_object_terms($ids, $taxonomy, ['fields' => 'all_with_object_id']);
        foreach (is_array($terms) ? $terms : [] as $term) {
            $objectId = $term instanceof \WP_Term ? (int) ($term->to_array()['object_id'] ?? 0) : 0;
            if (!isset($entries[$objectId])) {
                continue;
            }
            $url = $link ? get_term_link($term) : '';
            $entries[$objectId][$term->slug] = [
                'value' => $term->slug,
                'label' => $term->name,
                'url' => is_string($url) ? $url : '',
                'rank' => null,
            ];
        }

        return $entries;
    }

    /** @return array<string,mixed>|null campo del modello del tipo */
    private static function field(string $postType, string $key): ?array
    {
        foreach (ModelRepository::model()['fieldGroups'] as $group) {
            if (($group['location']['postType'] ?? null) !== $postType) {
                continue;
            }
            foreach ($group['fields'] as $field) {
                if (($field['key'] ?? null) === $key) {
                    return $field;
                }
            }
        }

        return null;
    }
}
