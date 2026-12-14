<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Read;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Content\Csv\CsvAccess;
use Nucleo\Content\Csv\CsvExporter;

/** nucleo/content-csv-export: export CSV a blocchi degli elementi di un tipo (ids da content-csv-columns). */
final class ContentCsvExport implements AbilityDefinition
{
    public function name(): string
    {
        return 'nucleo/content-csv-export';
    }

    public function args(): array
    {
        return [
            'label' => __('Export content to CSV', 'nucleo'),
            'description' => 'Exports the items of a content type to CSV, in chunks. The first chunk (offset 0) starts with the header row and the BOM if requested; concatenate the "text" of the chunks in order, and call again with offset set to "next" until "next" is null. "total" is the number of items matching the filters. Column ids come from content-csv-columns; without "columns" every column is exported. Only the items the user can edit are exported.',
            'input_schema' => [
                'type' => 'object',
                'required' => ['type'],
                'properties' => [
                    'type' => ['type' => 'string', 'description' => 'Content type, for example "post" or "page".'],
                    'columns' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Column ids from content-csv-columns, in the order wanted. Empty or omitted: all columns.',
                    ],
                    'filters' => [
                        'type' => 'object',
                        'description' => 'Items to export. Omitted: all items but trash.',
                        'properties' => [
                            'status' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Only items with these statuses.'],
                            'terms' => [
                                'type' => 'object',
                                'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']],
                                'description' => 'Per taxonomy, a list of term slugs. Only items with at least one of them.',
                            ],
                            'dateFrom' => ['type' => 'string', 'description' => 'First date included, Y-m-d.'],
                            'dateTo' => ['type' => 'string', 'description' => 'Last date included, Y-m-d.'],
                        ],
                    ],
                    'options' => [
                        'type' => 'object',
                        'description' => 'Format of the file. Omitted: comma, label header, no BOM. Dates are always written as Y-m-d, Y-m-d H:i and H:i.',
                        'properties' => [
                            'delimiter' => ['type' => 'string', 'enum' => [',', ';', "\t"], 'description' => 'Field delimiter. Default ",".'],
                            'header' => ['type' => 'string', 'enum' => ['id', 'label'], 'description' => 'Header row with column ids or labels. Default "label".'],
                            'bom' => ['type' => 'boolean', 'description' => 'Prefix the file with a UTF-8 BOM, for spreadsheets. Default false.'],
                            'separator' => ['type' => 'string', 'description' => 'Separator of multiple values in one cell. Default "|".'],
                            'decimal' => ['type' => 'string', 'enum' => ['.', ','], 'description' => 'Decimal mark. Default ".".'],
                        ],
                    ],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Index of the first item of the chunk. Default 0.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Items per chunk, from 1 to 500. Default 100.'],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok'],
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'text' => ['type' => 'string', 'description' => 'CSV text of the chunk. Header and BOM only in the chunk with offset 0.'],
                    'next' => ['type' => ['integer', 'null'], 'description' => 'Offset of the next chunk, or null when this is the last one.'],
                    'total' => ['type' => 'integer', 'description' => 'Number of items matching the filters.'],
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
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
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

        $columns = is_array($input['columns'] ?? null) ? array_values($input['columns']) : [];
        foreach ($columns as $id) {
            if (!is_string($id)) {
                return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Column ids must be strings.', 'nucleo')]];
            }
        }
        $filters = is_array($input['filters'] ?? null) ? $input['filters'] : [];
        $options = is_array($input['options'] ?? null) ? $input['options'] : [];

        $offset = $input['offset'] ?? 0;
        $limit = $input['limit'] ?? 100;
        if (!is_int($offset) || $offset < 0 || !is_int($limit) || $limit < 1 || $limit > CsvExporter::MAX_LIMIT) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Give offset 0 or more and limit from 1 to 500.', 'nucleo')]];
        }

        $access = CsvAccess::check($type, CsvAccess::EXPORT);
        if ($access instanceof \WP_Error) {
            return ['ok' => false, 'error' => ['code' => $access->get_error_code(), 'message' => $access->get_error_message()]];
        }

        $chunk = CsvExporter::chunk($type, $columns, $filters, $options, $offset, $limit);
        if ($chunk instanceof \WP_Error) {
            return ['ok' => false, 'error' => ['code' => $chunk->get_error_code(), 'message' => $chunk->get_error_message()]];
        }

        return ['ok' => true, 'text' => $chunk['text'], 'next' => $chunk['next'], 'total' => $chunk['total']];
    }

    public function permitted(array $input): bool
    {
        return CsvAccess::permitted($input['type'] ?? null, CsvAccess::EXPORT);
    }
}
