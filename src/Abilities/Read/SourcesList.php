<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Read;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Content\Sources\SourceStore;
use Nucleo\Content\Sources\Sources;

/** nucleo/sources-list: fonti remote salvate, con stato dell'ultima chiamata e prossima esecuzione. */
final class SourcesList implements AbilityDefinition
{
    public function name(): string
    {
        return 'nucleo/sources-list';
    }

    public function args(): array
    {
        return [
            'label' => __('List remote sources', 'nucleo'),
            'description' => 'Lists the remote sources. A remote source is data fetched on a schedule from an https URL, matched to existing content by a key field (match), and written into the fields of that content (map). It never creates or deletes content, and a failed or empty fetch keeps the existing values. For each source: its definition, owner, status of the last run (or null if it never ran) and nextRun, the timestamp of the next scheduled run (or null). To change them use nucleo/sources-set; to run one use nucleo/sources-run.',
            'input_schema' => ['type' => 'object', 'additionalProperties' => false],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok', 'sources'],
                'properties' => [
                    'ok' => ['type' => 'boolean', 'const' => true],
                    'sources' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'required' => ['id', 'url', 'format', 'items', 'type', 'match', 'map', 'schedule', 'minGap', 'allowedHosts', 'owner', 'status', 'nextRun'],
                            'properties' => [
                                'id' => ['type' => 'string'],
                                'url' => ['type' => 'string'],
                                'format' => ['type' => 'string'],
                                'items' => ['type' => 'string'],
                                'type' => ['type' => 'string'],
                                'match' => ['type' => 'object'],
                                'map' => ['type' => 'object'],
                                'schedule' => ['type' => 'string'],
                                'minGap' => ['type' => 'integer'],
                                'allowedHosts' => ['type' => 'array', 'items' => ['type' => 'string']],
                                'owner' => ['type' => 'integer'],
                                'status' => ['type' => ['object', 'null'], 'description' => 'Result of the last run, or null if it never ran.'],
                                'nextRun' => ['type' => ['integer', 'null'], 'description' => 'Unix timestamp of the next scheduled run, or null.'],
                            ],
                        ],
                    ],
                ],
            ],
            'meta' => [
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ];
    }

    public function execute(array $input): array
    {
        $sources = [];
        foreach (SourceStore::all() as $id => $source) {
            $next = wp_next_scheduled(Sources::HOOK, [$id]);
            $sources[] = ['id' => $id] + $source->toArray() + [
                'owner' => $source->owner,
                'status' => SourceStore::status($id),
                'nextRun' => $next === false ? null : $next,
            ];
        }

        return ['ok' => true, 'sources' => $sources];
    }

    public function permitted(array $input): bool
    {
        return current_user_can('manage_options');
    }
}
