<?php

declare(strict_types=1);

namespace Nucleo\Content\Csv;

use Nucleo\Content\ContentReader;
use Nucleo\Content\ContentTypes;

defined('ABSPATH') || exit;

/** Export CSV a blocchi degli elementi di un tipo che l'utente corrente può leggere. */
final class CsvExporter
{
    public const MAX_LIMIT = 500;

    /**
     * $columns: id del catalogo (vuoto = tutte). $filters: status (list<string>), terms (array<tassonomia,list<slug>>),
     * dateFrom, dateTo ('Y-m-d', inclusi). $options: delimiter, header ('id'|'label'), bom, più le chiavi di
     * CsvCellOptions. Intestazione e BOM solo con offset 0.
     *
     * @param list<string> $columns
     * @param array<string,mixed> $filters
     * @param array<string,mixed> $options
     * @return array{text:string, next:?int, total:int}|\WP_Error
     */
    public static function chunk(string $type, array $columns, array $filters, array $options, int $offset = 0, int $limit = 100): array|\WP_Error
    {
        $object = get_post_type_object($type);
        if (!$object instanceof \WP_Post_Type || !ContentTypes::allowsType($type)) {
            return new \WP_Error('unknown_type', __('The content type is not allowed or not registered.', 'nucleo'));
        }
        if (!current_user_can($object->cap->edit_posts)) {
            return new \WP_Error('forbidden', __('You cannot export this content type.', 'nucleo'));
        }

        $delimiter = $options['delimiter'] ?? ',';
        if (!is_string($delimiter) || !in_array($delimiter, [',', ';', "\t"], true)) {
            return new \WP_Error('invalid_option', __('Invalid delimiter: use comma, semicolon or tab.', 'nucleo'));
        }
        $header = $options['header'] ?? 'label';
        if (!in_array($header, ['id', 'label'], true)) {
            return new \WP_Error('invalid_option', __('Invalid header: use id or label.', 'nucleo'));
        }
        $bom = ($options['bom'] ?? false) === true;
        try {
            $cellOptions = CsvCellOptions::fromArray($options);
        } catch (\InvalidArgumentException $e) {
            return new \WP_Error('invalid_option', $e->getMessage());
        }

        $selected = $columns === [] ? CsvColumns::catalog($type) : [];
        foreach ($columns as $id) {
            $column = CsvColumns::find($type, $id);
            if ($column === null) {
                return new \WP_Error('unknown_column', sprintf(/* translators: %s: column id */ __('Unknown column: %s.', 'nucleo'), $id));
            }
            $selected[] = $column;
        }

        $statusFilter = $filters['status'] ?? null;
        $status = $statusFilter === null
            ? array_values(array_diff(array_keys(get_post_stati()), ['trash', 'auto-draft']))
            : self::strings($statusFilter);
        if ($status === null || $status === []) {
            return new \WP_Error('invalid_option', __('Invalid filter: status.', 'nucleo'));
        }

        // Un tax_query per tassonomia, in AND.
        $termsFilter = $filters['terms'] ?? [];
        if (!is_array($termsFilter)) {
            return new \WP_Error('invalid_option', __('Invalid filter: terms.', 'nucleo'));
        }
        $taxQuery = [];
        foreach ($termsFilter as $taxonomy => $slugs) {
            $list = self::strings($slugs);
            if (!is_string($taxonomy) || $list === null) {
                return new \WP_Error('invalid_option', __('Invalid filter: terms.', 'nucleo'));
            }
            if ($list === []) {
                continue;
            }
            if (CsvColumns::find($type, 'tax:' . $taxonomy) === null) {
                return new \WP_Error('unknown_column', sprintf(/* translators: %s: column id */ __('Unknown column: %s.', 'nucleo'), 'tax:' . $taxonomy));
            }
            $taxQuery[] = ['taxonomy' => $taxonomy, 'field' => 'slug', 'terms' => $list];
        }
        if (count($taxQuery) > 1) {
            array_unshift($taxQuery, ['relation' => 'AND']);
        }

        // Date 'Y-m-d' con estremi inclusi: dateFrom dall'inizio del giorno, dateTo fino a fine giorno.
        $dateQuery = [];
        foreach (['dateFrom' => ['after', '00:00:00'], 'dateTo' => ['before', '23:59:59']] as $key => [$bound, $time]) {
            if (!isset($filters[$key])) {
                continue;
            }
            $date = $filters[$key];
            $parsed = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                return new \WP_Error('invalid_option', sprintf(/* translators: %s: filter name */ __('Invalid filter: %s.', 'nucleo'), $key));
            }
            $dateQuery[$bound] = $date . ' ' . $time;
        }
        if ($dateQuery !== []) {
            $dateQuery = [['column' => 'post_date', 'inclusive' => true] + $dateQuery];
        }

        $offset = max(0, $offset);
        $limit = min(self::MAX_LIMIT, max(1, $limit));

        $query = new \WP_Query([
            'post_type' => $type,
            'post_status' => $status,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
            'offset' => $offset,
            'posts_per_page' => $limit,
            'tax_query' => $taxQuery,
            'date_query' => $dateQuery,
        ]);

        $rows = [];
        if ($offset === 0) {
            $rows[] = array_map(static fn (CsvColumn $column): string => $header === 'id' ? $column->id : $column->label, $selected);
        }
        foreach ($query->posts ?? [] as $entry) {
            $id = $entry instanceof \WP_Post ? $entry->ID : $entry;
            $post = get_post($id);
            if (!$post instanceof \WP_Post || !current_user_can('read_post', $post->ID)) {
                continue;
            }
            // Un documento protetto da password si esporta solo a chi può modificarlo.
            if ($post->post_password !== '' && !current_user_can('edit_post', $post->ID)) {
                continue;
            }
            $item = ContentReader::item($post);
            $row = [];
            foreach ($selected as $column) {
                $row[] = CsvCells::export($column, self::value($column, $post, $item), $cellOptions);
            }
            $rows[] = $row;
        }

        $total = (int) $query->found_posts;

        return [
            'text' => CsvCodec::serialize($rows, $delimiter, $bom && $offset === 0),
            'next' => $offset + $limit < $total ? $offset + $limit : null,
            'total' => $total,
        ];
    }

    /** @return list<string>|null lista di stringhe, o null se il valore non lo è */
    private static function strings(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        foreach ($value as $entry) {
            if (!is_string($entry)) {
                return null;
            }
        }

        return array_values($value);
    }

    /**
     * Valore grezzo della colonna per CsvCells::export.
     *
     * @param array<string,mixed> $item
     */
    private static function value(CsvColumn $column, \WP_Post $post, array $item): mixed
    {
        if ($column->id === 'id') {
            return $post->ID;
        }
        if ($column->id === 'url') {
            return get_permalink($post);
        }
        if ($column->id === 'modified') {
            return $post->post_modified;
        }
        if ($column->id === 'body') {
            return isset($item['managedBy']) ? '' : ($item['body'] ?? '');
        }
        if (str_starts_with($column->id, 'tax:')) {
            return $item['terms'][substr($column->id, 4)] ?? [];
        }
        if (str_starts_with($column->id, 'field:')) {
            return $item['fields'][substr($column->id, 6)] ?? null;
        }

        return $item[$column->id] ?? null;
    }
}
