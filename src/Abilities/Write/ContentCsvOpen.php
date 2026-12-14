<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Write;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Content\Csv\CsvAccess;
use Nucleo\Content\Csv\CsvImporter;
use Nucleo\Content\Csv\CsvJobs;

/** nucleo/content-csv-open: carica un file CSV a pezzi (base64) e ne legge intestazioni, anteprima e colonne suggerite. */
final class ContentCsvOpen implements AbilityDefinition
{
    public function name(): string
    {
        return 'nucleo/content-csv-open';
    }

    public function args(): array
    {
        return [
            'label' => __('Open a CSV file for import', 'nucleo'),
            'description' => 'Uploads a CSV file in pieces and, after the last piece, reads its headers, a sample of rows, the row count and the suggested column ids. The first call has no jobId and returns one; send the next pieces with that jobId, in order. Each piece is base64 of the raw bytes of that piece. Set "done" to true on the last piece: until then the answer only reports the size. Use "dialect" to force the delimiter or the encoding when the file is not detected correctly.',
            'input_schema' => [
                'type' => 'object',
                'required' => ['type', 'data'],
                'properties' => [
                    'type' => ['type' => 'string', 'description' => 'Content type, for example "post" or "page".'],
                    'data' => ['type' => 'string', 'description' => 'Base64 of this piece of the file raw bytes.'],
                    'jobId' => ['type' => 'string', 'description' => 'Job returned by the first piece. Omitted: a new job is created.'],
                    'name' => ['type' => 'string', 'description' => 'File name, kept with the job. Used only when the job is created.'],
                    'done' => ['type' => 'boolean', 'description' => 'True when this is the last piece. Default true.'],
                    'dialect' => [
                        'type' => 'object',
                        'description' => 'Forces the format of the file. Omitted: detected from the file.',
                        'properties' => [
                            'delimiter' => ['type' => 'string', 'enum' => [',', ';', "\t"], 'description' => 'Field delimiter.'],
                            'encoding' => ['type' => 'string', 'enum' => ['UTF-8', 'Windows-1252'], 'description' => 'Text encoding of the file.'],
                        ],
                    ],
                    'sample' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'description' => 'Rows in the sample, from 1 to 20. Default 5.'],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok'],
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'jobId' => ['type' => 'string', 'description' => 'Job to send the next pieces to, and to pass to content-csv-import.'],
                    'size' => ['type' => 'integer', 'description' => 'Size in bytes of the file uploaded until now.'],
                    'done' => ['type' => 'boolean'],
                    'headers' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Header row of the file. Only when done.'],
                    'sample' => ['type' => 'array', 'description' => 'First rows of the file, as text cells. Only when done.'],
                    'dialect' => ['type' => 'object', 'description' => 'Format used to read the file. Only when done.'],
                    'rows' => ['type' => 'integer', 'description' => 'Number of data rows. Only when done.'],
                    'suggested' => ['type' => 'array', 'items' => ['type' => ['string', 'null']], 'description' => 'Column id suggested for each header, in the same order as "headers"; null when none fits. Build the "mapping" of content-csv-import from it. Only when done.'],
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

        $data = $input['data'] ?? null;
        if (!is_string($data)) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Give the file piece as base64 text.', 'nucleo')]];
        }
        $bytes = base64_decode($data, true);
        if ($bytes === false) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('The file piece is not valid base64.', 'nucleo')]];
        }

        $jobId = $input['jobId'] ?? null;
        if ($jobId !== null && !is_string($jobId)) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Job id must be a string.', 'nucleo')]];
        }
        $name = $input['name'] ?? '';
        if (!is_string($name)) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('File name must be a string.', 'nucleo')]];
        }
        $done = $input['done'] ?? true;
        if (!is_bool($done)) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Done must be true or false.', 'nucleo')]];
        }
        $dialect = $input['dialect'] ?? [];
        if (!is_array($dialect)) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Dialect must be an object.', 'nucleo')]];
        }
        $sample = $input['sample'] ?? 5;
        if (!is_int($sample) || $sample < 1 || $sample > 20) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Give sample from 1 to 20.', 'nucleo')]];
        }

        $access = CsvAccess::check($type, CsvAccess::IMPORT);
        if ($access instanceof \WP_Error) {
            return ['ok' => false, 'error' => ['code' => (string) $access->get_error_code(), 'message' => $access->get_error_message()]];
        }

        if ($jobId === null) {
            $id = CsvJobs::create($bytes, $name);
            if ($id instanceof \WP_Error) {
                return self::fail($id);
            }
        } else {
            if (CsvJobs::info($jobId) === null) {
                return ['ok' => false, 'error' => ['code' => 'job_not_found', 'message' => __('CSV file not found.', 'nucleo')]];
            }
            $appended = CsvJobs::append($jobId, $bytes);
            if ($appended instanceof \WP_Error) {
                return self::fail($appended);
            }
            $id = $jobId;
        }

        $info = CsvJobs::info($id);
        if ($info === null) {
            return ['ok' => false, 'error' => ['code' => 'job_not_found', 'message' => __('CSV file not found.', 'nucleo')]];
        }
        if (!$done) {
            return ['ok' => true, 'jobId' => $id, 'size' => $info['size'], 'done' => false];
        }

        $opened = CsvImporter::open($id, $type, $sample, $dialect);
        if ($opened instanceof \WP_Error) {
            CsvJobs::delete($id);

            return self::fail($opened);
        }

        return [
            'ok' => true,
            'jobId' => $id,
            'size' => $info['size'],
            'done' => true,
            'headers' => $opened['headers'],
            'sample' => $opened['sample'],
            'dialect' => $opened['dialect'],
            'rows' => $opened['rows'],
            'suggested' => $opened['suggested'],
        ];
    }

    public function permitted(array $input): bool
    {
        return CsvAccess::permitted($input['type'] ?? null, CsvAccess::IMPORT);
    }

    /** @return array{ok:false,error:array{code:string,message:string}} */
    private static function fail(\WP_Error $error): array
    {
        return ['ok' => false, 'error' => ['code' => (string) $error->get_error_code(), 'message' => $error->get_error_message()]];
    }
}
