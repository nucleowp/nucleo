<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Write;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Content\Sources\SourceRunner;
use Nucleo\Content\Sources\SourceStore;

/** nucleo/sources-run: esegue una fonte remota, anche in simulazione. */
final class SourcesRun implements AbilityDefinition
{
    public function name(): string
    {
        return 'nucleo/sources-run';
    }

    public function args(): array
    {
        return [
            'label' => __('Run a remote source', 'nucleo'),
            'description' => 'Runs a remote source now: fetches its URL and writes the mapped values into the matched content. A remote source is data fetched on a schedule from an https URL, matched to existing content by a key field, and written into model fields; it never creates or deletes content, and a failed or empty fetch keeps the existing values. With "dryRun" (default true) nothing is written and the result shows what would change: call with dryRun false to write. The minGap of the source (minimum minutes between two calls) applies to dry runs too: if it has not passed, the result has error code too_soon and "retryAfter", the number of seconds to wait before the next call. The result reports ok, counts and errors per row.',
            'input_schema' => [
                'type' => 'object',
                'required' => ['id'],
                'additionalProperties' => false,
                'properties' => [
                    'id' => ['type' => 'string', 'description' => 'Id of the source, as in nucleo/sources-list.'],
                    'dryRun' => ['type' => 'boolean', 'description' => 'Check the source without writing. Default true.'],
                ],
            ],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok'],
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'dryRun' => ['type' => 'boolean'],
                    'counts' => ['type' => 'object', 'description' => 'Rows updated, not found and so on.'],
                    'errors' => ['type' => 'array'],
                    'retryAfter' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Seconds to wait when the result is too_soon.'],
                    'error' => ['type' => 'object'],
                ],
            ],
            'meta' => [
                'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false],
            ],
        ];
    }

    public function execute(array $input): array
    {
        $id = $input['id'] ?? null;
        if (!is_string($id) || $id === '') {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Give the source id.', 'nucleo')]];
        }
        $dryRun = $input['dryRun'] ?? true;
        if (!is_bool($dryRun)) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Dry run must be true or false.', 'nucleo')]];
        }

        $source = SourceStore::get($id);
        if ($source === null) {
            return ['ok' => false, 'error' => ['code' => 'not_found', 'message' => __('Source not found.', 'nucleo')]];
        }

        return (new SourceRunner())->run($source, $dryRun);
    }

    public function permitted(array $input): bool
    {
        return current_user_can('manage_options');
    }
}
