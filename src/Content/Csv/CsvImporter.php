<?php

declare(strict_types=1);

namespace Nucleo\Content\Csv;

use Nucleo\Content\ContentWriter;
use Nucleo\OAuth\UrlGuard;

defined('ABSPATH') || exit;

/** Import CSV a blocchi da un job di CsvJobs: ogni riga passa da ContentWriter::upsert. */
final class CsvImporter
{
    public const MAX_LIMIT = 100;

    /** Byte letti dall'inizio del file per rilevare dialetto e codifica. */
    private const DETECT_BYTES = 65536;

    /** Record letti per volta quando si contano le righe dati in open(). */
    private const COUNT_RECORDS = 1000;

    /**
     * Intestazioni, righe di esempio, dialetto, numero di righe dati e (con $type) mapping proposto per indice.
     * $dialect forza delimitatore e codifica (CsvDialect::with); senza, si rilevano dal file.
     *
     * @param array<string,mixed> $dialect
     * @return array{headers:list<string>, sample:list<list<string>>, dialect:array{delimiter:string,encoding:string,bom:bool}, rows:int, suggested:list<?string>}|\WP_Error
     */
    public static function open(string $jobId, ?string $type = null, int $sample = 5, array $dialect = []): array|\WP_Error
    {
        $path = CsvJobs::path($jobId);
        $dialect = $path === null ? new \WP_Error('not_found', __('CSV file not found.', 'nucleo')) : self::dialect($path, $dialect);
        if ($path === null || $dialect instanceof \WP_Error) {
            return $dialect instanceof \WP_Error ? $dialect : new \WP_Error('not_found', __('CSV file not found.', 'nucleo'));
        }

        $header = CsvCodec::readRows($path, $dialect, 0, 1);
        $headers = $header['rows'][0] ?? [];

        $sampleRows = $sample > 0
            ? CsvCodec::readRows($path, $dialect, $header['next'], $sample)['rows']
            : [];

        $rows = 0;
        $offset = $header['next'];
        $eof = $header['eof'];
        while (!$eof) {
            $chunk = CsvCodec::readRows($path, $dialect, $offset, self::COUNT_RECORDS);
            $rows += count($chunk['rows']);
            if ($chunk['next'] <= $offset && !$chunk['eof']) {
                break;
            }
            $offset = $chunk['next'];
            $eof = $chunk['eof'];
        }

        return [
            'headers' => $headers,
            'sample' => $sampleRows,
            'dialect' => $dialect->toArray(),
            'rows' => $rows,
            'suggested' => $type !== null ? CsvColumns::suggest($type, $headers) : [],
        ];
    }

    /**
     * $mapping: indice (int) o testo (string) dell'intestazione → id di colonna. $rules: CsvImportRules::fromArray.
     * $cellOptions: CsvCellOptions::fromArray. $offset: byte del prossimo record (0 = inizio). $line: numero di riga
     * del primo record del blocco (intestazione = 1). $dialect: come in open(). $canPublish: passato a ContentWriter
     * (null = vale il solo permesso WordPress).
     *
     * @param array<string,mixed> $dialect
     * @param array<int|string,string> $mapping
     * @param array<string,mixed> $rules
     * @param array<string,mixed> $cellOptions
     * @return array{results:list<array{line:int,action:string,slug:string,id:?int}>, errors:list<array{line:int,column:?string,columnId:?string,code:string,message:string}>, counts:array{created:int,updated:int,unchanged:int,skipped:int,failed:int}, next:?int, nextLine:int, errorsCsv:string}|\WP_Error
     */
    public static function run(string $jobId, string $type, array $mapping, array $rules = [], array $cellOptions = [], bool $dryRun = true, int $offset = 0, int $line = 2, int $limit = self::MAX_LIMIT, array $dialect = [], ?callable $canPublish = null): array|\WP_Error
    {
        $path = CsvJobs::path($jobId);
        if ($path === null) {
            return new \WP_Error('not_found', __('CSV file not found.', 'nucleo'));
        }
        if (CsvColumns::catalog($type) === []) {
            return new \WP_Error('unknown_type', __('Content type not allowed.', 'nucleo'));
        }
        try {
            $importRules = CsvImportRules::fromArray($rules);
            $cells = CsvCellOptions::fromArray($cellOptions);
        } catch (\InvalidArgumentException $e) {
            return new \WP_Error('invalid_option', $e->getMessage());
        }

        $dialect = self::dialect($path, $dialect);
        if ($dialect instanceof \WP_Error) {
            return $dialect;
        }
        $first = CsvCodec::readRows($path, $dialect, 0, 1);
        $headers = $first['rows'][0] ?? [];

        $columns = self::resolveMapping($type, $mapping, $headers);
        if ($columns instanceof \WP_Error) {
            return $columns;
        }
        $ids = array_map(static fn (CsvColumn $column): string => $column->id, $columns);
        if ($importRules->key !== 'slug' && !in_array($importRules->key, $ids, true)) {
            return new \WP_Error('invalid_mapping', sprintf(
                /* translators: %s: match key column id */
                __('The match key column is not mapped: %s', 'nucleo'),
                $importRules->key,
            ));
        }

        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $readAt = $offset === 0 ? $first['next'] : $offset;
        $chunk = CsvCodec::readRows($path, $dialect, $readAt, $limit);

        $builder = new CsvRowItem($type, $columns, $importRules, $cells);
        $results = [];
        $errors = [];
        $failedRows = [];
        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($chunk['rows'] as $i => $row) {
            $lineNo = $line + $i;
            $built = $builder->build($row);
            $item = $built['item'];
            $existing = $built['existing'];

            $rowErrors = [];
            foreach ($built['errors'] as $error) {
                $rowErrors[] = self::entry(
                    $lineNo,
                    self::columnIdAt($columns, $error['index']),
                    $error['code'],
                    $error['message'],
                    $columns,
                    $headers,
                );
            }

            // Riga esclusa dalla modalità di importazione: non è un errore.
            $excluded = ($existing === null && $importRules->mode === 'update')
                || ($existing !== null && $importRules->mode === 'create');
            if ($rowErrors === [] && $excluded) {
                $results[] = ['line' => $lineNo, 'action' => 'skipped', 'slug' => (string) ($item['slug'] ?? ''), 'id' => $existing];
                $counts['skipped']++;
                continue;
            }

            // Gli URL diventano riferimenti media: anteprima e run reale fanno gli stessi controlli, poi solo il run reale scarica.
            $urlMap = [];
            if ($rowErrors === [] && $built['urls'] !== []) {
                if (!$importRules->downloadImages) {
                    $rowErrors[] = self::entry($lineNo, null, 'download_disabled', __('Image import from URLs is disabled.', 'nucleo'), $columns, $headers);
                } elseif (!current_user_can('upload_files')) {
                    $rowErrors[] = self::entry($lineNo, null, 'forbidden', __('You are not allowed to import images.', 'nucleo'), $columns, $headers);
                } else {
                    foreach (array_unique($built['urls']) as $url) {
                        if (!(new UrlGuard())->isSafePublicUrl($url)) {
                            $rowErrors[] = self::entry($lineNo, null, 'invalid_url', __('URL not safe or not public.', 'nucleo'), $columns, $headers);
                        }
                        $urlMap[$url] = 'media:csv-' . md5($url) . '.' . self::extension($url);
                    }
                }
            }

            $pending = array_values($urlMap);
            foreach ($built['newTerms'] as $tax => $terms) {
                foreach ($terms as $slug => $name) {
                    $pending[] = 'term:' . $tax . '/' . $slug;
                }
            }

            $outcome = null;
            if ($rowErrors === []) {
                $item = self::replaceMedia($item, $columns, $urlMap);
                $check = (new ContentWriter(true, [], $pending, $canPublish))->upsert([$item]);
                foreach ($check['errors'] as $error) {
                    $rowErrors[] = self::upsertEntry($lineNo, $error, $columns, $headers);
                }
                $outcome = $check;
            }

            if ($rowErrors === [] && !$dryRun) {
                $createdTerms = [];
                $attachments = [];
                $failure = self::createTerms($built['newTerms'], $createdTerms)
                    ?? self::importMedia($urlMap, $item, $columns, $attachments);
                if ($failure !== null) {
                    $code = $failure->get_error_code();
                    $rowErrors[] = self::entry($lineNo, null, is_string($code) ? $code : 'error', $failure->get_error_message(), $columns, $headers);
                } else {
                    $real = (new ContentWriter(false, [], [], $canPublish))->upsert([$item]);
                    foreach ($real['errors'] as $error) {
                        $rowErrors[] = self::upsertEntry($lineNo, $error, $columns, $headers);
                    }
                    if ($real['errors'] === []) {
                        $outcome = $real;
                    }
                }
                // Una riga che fallisce non lascia termini o allegati nuovi.
                if ($rowErrors !== []) {
                    self::rollback($createdTerms, $attachments);
                }
            }

            if ($rowErrors !== []) {
                foreach ($rowErrors as $error) {
                    $errors[] = $error;
                }
                $failedRows[] = [...$row, implode('; ', array_column($rowErrors, 'message'))];
                $counts['failed']++;
                continue;
            }

            $result = $outcome['results'][0] ?? [];
            $action = (string) ($result['action'] ?? '');
            if (isset($counts[$action])) {
                $counts[$action]++;
            }
            $results[] = [
                'line' => $lineNo,
                'action' => $action,
                'slug' => (string) ($result['slug'] ?? ''),
                'id' => isset($result['id']) ? (int) $result['id'] : null,
            ];
        }

        $errorsCsv = '';
        if ($failedRows !== []) {
            $csvRows = $offset === 0 ? [[...$headers, 'error']] : [];
            $errorsCsv = CsvCodec::serialize([...$csvRows, ...$failedRows], $dialect->delimiter);
        }

        return [
            'results' => $results,
            'errors' => $errors,
            'counts' => $counts,
            'next' => $chunk['eof'] ? null : $chunk['next'],
            'nextLine' => $line + count($chunk['rows']),
            'errorsCsv' => $errorsCsv,
        ];
    }

    /**
     * Dialetto dai primi byte del file, con delimitatore e codifica di $override. not_found se il file non si apre,
     * invalid_option se l'override non è ammesso.
     *
     * @param array<string,mixed> $override
     */
    private static function dialect(string $path, array $override): CsvDialect|\WP_Error
    {
        $head = is_file($path) ? file_get_contents($path, false, null, 0, self::DETECT_BYTES) : false;
        if ($head === false) {
            return new \WP_Error('not_found', __('CSV file not found.', 'nucleo'));
        }

        // Un carattere UTF-8 spezzato al limite dei 64 KB non deve far scegliere Windows-1252.
        if (strlen($head) === self::DETECT_BYTES && !mb_check_encoding($head, 'UTF-8')) {
            for ($cut = 1; $cut <= 3; $cut++) {
                $trimmed = substr($head, 0, -$cut);
                if (mb_check_encoding($trimmed, 'UTF-8')) {
                    $head = $trimmed;
                    break;
                }
            }
        }

        try {
            return CsvCodec::detect($head)->with($override);
        } catch (\InvalidArgumentException $e) {
            return new \WP_Error('invalid_option', $e->getMessage());
        }
    }

    /**
     * Colonne per indice di cella. Errore se un'intestazione manca, una colonna non esiste, non è importabile o è mappata due volte.
     *
     * @param array<int|string,string> $mapping
     * @param list<string> $headers
     * @return array<int,CsvColumn>|\WP_Error
     */
    private static function resolveMapping(string $type, array $mapping, array $headers): array|\WP_Error
    {
        $columns = [];
        $ids = [];
        foreach ($mapping as $source => $target) {
            if ($target === '') {
                continue;
            }
            if (is_int($source)) {
                $index = $source;
            } else {
                $found = array_search($source, $headers, true);
                if ($found === false) {
                    return new \WP_Error('invalid_mapping', sprintf(
                        /* translators: %s: CSV header text */
                        __('Header not found: %s', 'nucleo'),
                        $source,
                    ));
                }
                $index = (int) $found;
            }
            if (!array_key_exists($index, $headers) || isset($columns[$index])) {
                return new \WP_Error('invalid_mapping', __('Invalid or already mapped CSV column.', 'nucleo'));
            }
            $column = CsvColumns::find($type, $target);
            if ($column === null) {
                return new \WP_Error('unknown_column', sprintf(
                    /* translators: %s: column id */
                    __('Unknown column: %s', 'nucleo'),
                    $target,
                ));
            }
            if ($column->exportOnly) {
                return new \WP_Error('export_only_column', sprintf(
                    /* translators: %s: column id */
                    __('Export-only column: %s', 'nucleo'),
                    $target,
                ));
            }
            if (in_array($target, $ids, true)) {
                return new \WP_Error('duplicate_mapping', sprintf(
                    /* translators: %s: column id */
                    __('Two CSV columns are mapped to %s', 'nucleo'),
                    $target,
                ));
            }
            $ids[] = $target;
            $columns[$index] = $column;
        }

        return $columns;
    }

    /**
     * Crea i termini nuovi; "esiste già" è accettato solo se il termine esiste davvero con quello slug.
     *
     * @param array<string,array<string,string>> $newTerms tassonomia → (slug → nome)
     * @param list<array{0:non-empty-string,1:int}> $created tassonomia e id dei termini creati da questa chiamata
     */
    private static function createTerms(array $newTerms, array &$created): ?\WP_Error
    {
        foreach ($newTerms as $tax => $terms) {
            $tax = (string) $tax;
            if ($tax === '') {
                continue;
            }
            foreach ($terms as $slug => $name) {
                $term = wp_insert_term($name, $tax, ['slug' => $slug]);
                if (is_wp_error($term)) {
                    if ($term->get_error_code() === 'term_exists' && get_term_by('slug', $slug, $tax) !== false) {
                        continue;
                    }

                    return $term;
                }
                $created[] = [$tax, (int) $term['term_id']];
            }
        }

        return null;
    }

    /**
     * Importa le immagini via media-import e sostituisce i segnaposto con l'id dell'allegato (solo nei campi media).
     *
     * @param array<string,string> $urlMap URL → segnaposto
     * @param array<string,mixed> $item
     * @param array<int,CsvColumn> $columns
     * @param list<int> $attachments id degli allegati scaricati da questa chiamata
     * @param-out array<string,mixed> $item
     * @param-out list<int> $attachments
     */
    private static function importMedia(array $urlMap, array &$item, array $columns, array &$attachments): ?\WP_Error
    {
        if ($urlMap === []) {
            return null;
        }
        $ability = wp_get_ability('nucleo/media-import');
        if ($ability === null) {
            return new \WP_Error('media_unavailable', __('Image import is not available.', 'nucleo'));
        }
        $ids = [];
        foreach ($urlMap as $url => $placeholder) {
            $input = ['url' => $url, 'alt' => ''];
            $allowed = $ability->check_permissions($input);
            if (is_wp_error($allowed)) {
                return $allowed;
            }
            if (!$allowed) {
                return new \WP_Error('forbidden', __('You are not allowed to import images.', 'nucleo'));
            }
            $res = $ability->execute($input);
            if (is_wp_error($res)) {
                return $res;
            }
            if (($res['ok'] ?? false) !== true || !isset($res['id'])) {
                $error = is_array($res['error'] ?? null) ? $res['error'] : [];
                return new \WP_Error(
                    (string) ($error['code'] ?? 'media_failed'),
                    (string) ($error['message'] ?? __('The image could not be imported.', 'nucleo')),
                );
            }
            $ids[$placeholder] = (int) $res['id'];
            $attachments[] = (int) $res['id'];
        }
        $item = self::replaceMedia($item, $columns, $ids);

        return null;
    }

    /**
     * Annulla i termini e gli allegati creati per una riga che non è andata a buon fine.
     *
     * @param list<array{0:non-empty-string,1:int}> $terms tassonomia e id dei termini creati
     * @param list<int> $attachments id degli allegati scaricati
     */
    private static function rollback(array $terms, array $attachments): void
    {
        foreach ($terms as [$tax, $id]) {
            wp_delete_term($id, $tax);
        }
        foreach ($attachments as $id) {
            wp_delete_attachment($id, true);
        }
    }

    /**
     * Sostituisce i segnaposto solo in featuredImage e nei campi di tipo image o file (anche in lista).
     *
     * @param array<string,mixed> $item
     * @param array<int,CsvColumn> $columns
     * @param array<string,int|string> $map
     * @return array<string,mixed>
     */
    private static function replaceMedia(array $item, array $columns, array $map): array
    {
        if (array_key_exists('featuredImage', $item)) {
            $item['featuredImage'] = self::replace($item['featuredImage'], $map);
        }
        foreach ($columns as $column) {
            if (!in_array($column->fieldType, ['image', 'file'], true) || !str_starts_with($column->id, 'field:')) {
                continue;
            }
            $key = substr($column->id, strlen('field:'));
            if (is_array($item['fields'] ?? null) && array_key_exists($key, $item['fields'])) {
                $item['fields'][$key] = self::replace($item['fields'][$key], $map);
            }
        }

        return $item;
    }

    /** Estensione dell'URL (solo lettere e cifre), 'jpg' di default. */
    private static function extension(string $url): string
    {
        $ext = strtolower(pathinfo((string) wp_parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        return preg_match('/^[a-z0-9]{1,5}$/', $ext) === 1 ? $ext : 'jpg';
    }

    /**
     * Sostituisce ricorsivamente le stringhe uguali a una chiave di $map.
     *
     * @param array<string,int|string> $map
     */
    private static function replace(mixed $value, array $map): mixed
    {
        if (is_string($value)) {
            return array_key_exists($value, $map) ? $map[$value] : $value;
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $v): mixed => self::replace($v, $map), $value);
        }

        return $value;
    }

    /** @param array<int,CsvColumn> $columns */
    private static function columnIdAt(array $columns, ?int $index): ?string
    {
        return $index !== null && isset($columns[$index]) ? $columns[$index]->id : null;
    }

    /**
     * @param array<int,CsvColumn> $columns
     * @param list<string> $headers
     * @return array{line:int,column:?string,columnId:?string,code:string,message:string}
     */
    private static function entry(int $line, ?string $columnId, string $code, string $message, array $columns, array $headers): array
    {
        $column = null;
        if ($columnId !== null) {
            foreach ($columns as $index => $mapped) {
                if ($mapped->id === $columnId) {
                    $column = $headers[$index] ?? null;
                    break;
                }
            }
        }

        return ['line' => $line, 'column' => $column, 'columnId' => $columnId, 'code' => $code, 'message' => $message];
    }

    /**
     * Errore di upsert: il percorso '/fields/<k>…' è la colonna 'field:<k>', '/terms/<t>…' è 'tax:<t>', altrimenti il primo segmento.
     *
     * @param array<string,mixed> $error
     * @param array<int,CsvColumn> $columns
     * @param list<string> $headers
     * @return array{line:int,column:?string,columnId:?string,code:string,message:string}
     */
    private static function upsertEntry(int $line, array $error, array $columns, array $headers): array
    {
        $segments = explode('/', ltrim((string) ($error['path'] ?? ''), '/'));
        $columnId = null;
        if ($segments[0] === 'fields' && ($segments[1] ?? '') !== '') {
            $columnId = 'field:' . $segments[1];
        } elseif ($segments[0] === 'terms' && ($segments[1] ?? '') !== '') {
            $columnId = 'tax:' . $segments[1];
        } elseif ($segments[0] !== '') {
            $columnId = $segments[0];
        }
        $code = $error['code'] ?? null;

        return self::entry($line, $columnId, is_string($code) ? $code : 'error', (string) ($error['message'] ?? ''), $columns, $headers);
    }
}
