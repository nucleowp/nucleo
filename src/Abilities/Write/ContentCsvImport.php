<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Write;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Content\Csv\CsvAccess;
use Nucleo\Content\Csv\CsvImporter;
use Nucleo\Content\Csv\CsvJobs;
use Nucleo\OAuth\CurrentToken;
use Nucleo\OAuth\Scopes;

/** nucleo/content-csv-import: importa in blocchi un file CSV aperto con content-csv-open (anteprima con dryRun). */
final class ContentCsvImport implements AbilityDefinition
{
    private const MAX_LIMIT = 100;

    public function name(): string
    {
        return 'nucleo/content-csv-import';
    }

    public function args(): array
    {
        return [
            'label' => __('Import content from CSV', 'nucleo'),
            'description' => 'Imports a CSV file opened with content-csv-open, in chunks. "mapping" links each header text of the file to a column id from content-csv-columns (the "suggested" of content-csv-open is a good start). With "dryRun" (default true) nothing is written: call with dryRun false to write. Call again with offset set to "next" until "next" is null, then the file is deleted (jobDeleted). Rows with errors are not written and are listed in "errors" and in "errorsCsv", a CSV with the failed rows and their error. "nextLine" is the line of the next row, for the messages.',
            'input_schema' => [
                'type' => 'object',
                'required' => ['type', 'jobId', 'mapping'],
                'properties' => [
                    'type' => ['type' => 'string', 'description' => 'Content type, for example "post" or "page".'],
                    'jobId' => ['type' => 'string', 'description' => 'Job returned by content-csv-open.'],
                    'mapping' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'string'],
                        'description' => 'Header text of the file to column id from content-csv-columns.',
                    ],
                    'rules' => ['type' => 'object', 'description' => 'Import rules: mode, key and image download. Omitted: defaults.'],
                    'cellOptions' => ['type' => 'object', 'description' => 'Cell options: separator of multiple values, decimal mark, date, date-time and time formats. Omitted: defaults.'],
                    'dialect' => [
                        'type' => 'object',
                        'description' => 'Forces the format of the file, as in content-csv-open. Omitted: the format used by content-csv-open.',
                        'properties' => [
                            'delimiter' => ['type' => 'string', 'enum' => [',', ';', "\t"], 'description' => 'Field delimiter.'],
                            'encoding' => ['type' => 'string', 'enum' => ['UTF-8', 'Windows-1252'], 'description' => 'Text encoding of the file.'],
                        ],
                    ],
                    'dryRun' => ['type' => 'boolean', 'description' => 'Check the rows without writing. Default true.'],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Index of the first row of the chunk. Default 0.'],
                    'line' => ['type' => 'integer', 'minimum' => 2, 'description' => 'File line of the first row of the chunk, for the messages. Default 2.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Rows per chunk, from 1 to 100. Default 100.'],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok'],
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'results' => ['type' => 'array', 'description' => 'One entry per row written or checked: line, action, slug, id.'],
                    'errors' => ['type' => 'array', 'description' => 'Errors per row: line, column, columnId, code, message.'],
                    'counts' => ['type' => 'object', 'description' => 'Rows per action: created, updated, unchanged, skipped, failed.'],
                    'next' => ['type' => ['integer', 'null'], 'description' => 'Offset of the next chunk, or null when this is the last one.'],
                    'nextLine' => ['type' => 'integer', 'description' => 'File line of the next row.'],
                    'errorsCsv' => ['type' => 'string', 'description' => 'CSV of the failed rows, with the error in the last column.'],
                    'jobDeleted' => ['type' => 'boolean', 'description' => 'True when the job was deleted: real run, last chunk.'],
                    'error' => [
                        'type' => 'object',
                        'properties' => [
                            'code' => ['type' => 'string'],
                            'message' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
            'meta' => [
                'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false],
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function execute(array $input): array
    {
        $type = $input['type'] ?? null;
        if (!is_string($type) || $type === '') {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Give a content type.', 'nucleo')]];
        }
        $jobId = $input['jobId'] ?? null;
        if (!is_string($jobId) || $jobId === '') {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Give the job id.', 'nucleo')]];
        }

        $mapping = $input['mapping'] ?? null;
        if (!is_array($mapping)) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Give the mapping as an object.', 'nucleo')]];
        }
        foreach ($mapping as $column) {
            if (!is_string($column)) {
                return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Column ids in the mapping must be strings.', 'nucleo')]];
            }
        }
        $rules = $input['rules'] ?? [];
        $cellOptions = $input['cellOptions'] ?? [];
        $dialect = $input['dialect'] ?? [];
        if (!is_array($rules) || !is_array($cellOptions) || !is_array($dialect)) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Rules, cell options and dialect must be objects.', 'nucleo')]];
        }

        $dryRun = $input['dryRun'] ?? true;
        if (!is_bool($dryRun)) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Dry run must be true or false.', 'nucleo')]];
        }
        $offset = $input['offset'] ?? 0;
        $line = $input['line'] ?? 2;
        $limit = $input['limit'] ?? self::MAX_LIMIT;
        if (!is_int($offset) || $offset < 0 || !is_int($line) || $line < 2 || !is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Give offset 0 or more, line 2 or more and limit from 1 to 100.', 'nucleo')]];
        }

        $access = CsvAccess::check($type, CsvAccess::IMPORT);
        if ($access instanceof \WP_Error) {
            return ['ok' => false, 'error' => ['code' => (string) $access->get_error_code(), 'message' => $access->get_error_message()]];
        }

        if (CsvJobs::info($jobId) === null) {
            return ['ok' => false, 'error' => ['code' => 'job_not_found', 'message' => __('CSV file not found.', 'nucleo')]];
        }

        $run = CsvImporter::run(
            $jobId,
            $type,
            $mapping,
            $rules,
            $cellOptions,
            $dryRun,
            $offset,
            $line,
            $limit,
            $dialect,
            static fn (): bool => self::canPublish(),
        );
        if ($run instanceof \WP_Error) {
            return ['ok' => false, 'error' => ['code' => (string) $run->get_error_code(), 'message' => $run->get_error_message()]];
        }

        $jobDeleted = !$dryRun && $run['next'] === null && CsvJobs::delete($jobId);

        return [
            'ok' => true,
            'results' => $run['results'],
            'errors' => $run['errors'],
            'counts' => $run['counts'],
            'next' => $run['next'],
            'nextLine' => $run['nextLine'],
            'errorsCsv' => $run['errorsCsv'],
            'jobDeleted' => $jobDeleted,
        ];
    }

    public function permitted(array $input): bool
    {
        return CsvAccess::permitted($input['type'] ?? null, CsvAccess::IMPORT);
    }

    /** Come in ContentUpsert: senza token OAuth vale il permesso WordPress; con token serve nucleo:publish. */
    private static function canPublish(): bool
    {
        $scopes = CurrentToken::scopes();

        return $scopes === null || in_array(Scopes::PUBLISH, $scopes, true);
    }
}
