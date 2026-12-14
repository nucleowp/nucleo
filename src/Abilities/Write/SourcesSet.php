<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Write;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Content\Sources\Source;
use Nucleo\Content\Sources\SourceSchedule;
use Nucleo\Content\Sources\SourceStore;
use Nucleo\Content\Sources\Sources;

/** nucleo/sources-set: salva o elimina le fonti remote. */
final class SourcesSet implements AbilityDefinition
{
    public function name(): string
    {
        return 'nucleo/sources-set';
    }

    public function args(): array
    {
        return [
            'label' => __('Save remote sources', 'nucleo'),
            'description' => 'Saves or deletes remote sources. A remote source is data fetched on a schedule from an https URL, matched to existing content by a key field (match: field of the content and key of the remote row), and written into model fields (map: remote field to model field). It never creates or deletes content, and a failed or empty fetch keeps the existing values. "sources" is an object whose keys are the source ids (lowercase letters, digits and hyphens, max 40 characters) and whose values are the definitions: {url, format?, items?, type, match: {field, key}, map: {remote: field}, schedule?, minGap?, allowedHosts?}. Use null as value to delete a source. Every definition is checked before anything is written: if one is invalid, nothing is saved and the error names its id. Scheduled runs are updated after saving. Read the saved sources with nucleo/sources-list.',
            'input_schema' => [
                'type' => 'object',
                'required' => ['sources'],
                'additionalProperties' => false,
                'properties' => [
                    'sources' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => ['object', 'null']],
                        'description' => 'Source id to definition, or null to delete it. An unknown id with null is ignored.',
                    ],
                ],
            ],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok'],
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'saved' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Ids of the saved sources.'],
                    'deleted' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Ids of the deleted sources.'],
                    'error' => ['type' => 'object'],
                ],
            ],
            'meta' => [
                'annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => false],
            ],
        ];
    }

    public function execute(array $input): array
    {
        $sources = $input['sources'] ?? null;
        if (!is_array($sources)) {
            return ['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => __('Give the sources as an object.', 'nucleo')]];
        }

        $owner = get_current_user_id();
        $toSave = [];
        $toDelete = [];
        foreach ($sources as $key => $definition) {
            $id = (string) $key;
            if ($definition === null) {
                if (SourceStore::get($id) !== null) {
                    $toDelete[] = $id;
                }
                continue;
            }
            if (!is_array($definition)) {
                /* translators: %s or %d: value named in the message. */
                return ['ok' => false, 'error' => ['code' => 'invalid_source', 'message' => sprintf(__('Source "%s" must be an object or null.', 'nucleo'), $id)]];
            }
            try {
                $toSave[] = Source::fromArray($id, $definition, $owner);
            } catch (\InvalidArgumentException $e) {
                /* translators: %s or %d: value named in the message. */
                return ['ok' => false, 'error' => ['code' => 'invalid_source', 'message' => sprintf(__('Source "%1$s" is not valid. %2$s', 'nucleo'), $id, $e->getMessage())]];
            }
        }

        $existing = array_keys(SourceStore::all());
        $after = array_diff($existing, $toDelete);
        foreach ($toSave as $source) {
            $after[] = $source->id;
        }
        if (count(array_unique($after)) > Sources::MAX_SOURCES) {
            /* translators: %s or %d: value named in the message. */
            return ['ok' => false, 'error' => ['code' => 'too_many_sources', 'message' => sprintf(__('At most %d sources', 'nucleo'), Sources::MAX_SOURCES)]];
        }

        $saved = [];
        foreach ($toSave as $source) {
            SourceStore::put($source);
            $saved[] = $source->id;
        }
        foreach ($toDelete as $id) {
            SourceStore::delete($id);
        }
        SourceSchedule::sync();

        return ['ok' => true, 'saved' => $saved, 'deleted' => $toDelete];
    }

    public function permitted(array $input): bool
    {
        return current_user_can('manage_options');
    }
}
