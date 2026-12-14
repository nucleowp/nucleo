<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Read;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Content\Csv\CsvAccess;
use Nucleo\Content\Csv\CsvColumns;

/** nucleo/content-csv-columns: colonne CSV di un tipo di contenuto, raggruppate, con gli id da passare a content-csv-export. */
final class ContentCsvColumns implements AbilityDefinition
{
    public function name(): string
    {
        return 'nucleo/content-csv-columns';
    }

    public function args(): array
    {
        return [
            'label' => __('List CSV columns', 'nucleo'),
            'description' => 'Lists the CSV columns of a content type, grouped by label, with the ids to pass to content-csv-export. Groups and columns are in catalog order: base fields, taxonomies, model fields, then id, url and modified (export only). Columns with exportOnly are not imported.',
            'input_schema' => [
                'type' => 'object',
                'required' => ['type'],
                'properties' => [
                    'type' => ['type' => 'string', 'description' => 'Content type, for example "post" or "page".'],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok'],
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'type' => ['type' => 'string'],
                    'groups' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'label' => ['type' => 'string', 'description' => 'Group title, for example "Content", "Taxonomies" or the title of a field group.'],
                                'columns' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'id' => ['type' => 'string', 'description' => 'Column id to pass to content-csv-export.'],
                                            'label' => ['type' => 'string'],
                                            'group' => ['type' => 'string'],
                                            'fieldType' => ['type' => 'string'],
                                            'required' => ['type' => 'boolean'],
                                            'multiple' => ['type' => 'boolean'],
                                            'exportOnly' => ['type' => 'boolean'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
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

        $access = CsvAccess::check($type);
        if ($access instanceof \WP_Error) {
            return ['ok' => false, 'error' => ['code' => $access->get_error_code(), 'message' => $access->get_error_message()]];
        }

        $byGroup = [];
        foreach (CsvColumns::catalog($type) as $column) {
            $byGroup[$column->group][] = $column->toArray();
        }
        $groups = [];
        foreach ($byGroup as $label => $columns) {
            $groups[] = ['label' => (string) $label, 'columns' => $columns];
        }

        return ['ok' => true, 'type' => $type, 'groups' => $groups];
    }

    public function permitted(array $input): bool
    {
        return CsvAccess::permitted($input['type'] ?? null);
    }
}
