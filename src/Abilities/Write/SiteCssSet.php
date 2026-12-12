<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Write;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Site\SiteCss;
use Nucleo\Storage\AuditLog;

/** nucleo/site-css-set: salva i fogli di stile del sito e ripubblica il foglio compilato. */
final class SiteCssSet implements AbilityDefinition
{
    public function name(): string
    {
        return 'nucleo/site-css-set';
    }

    public function args(): array
    {
        return [
            'label' => __('Set site stylesheet', 'nucleo'),
            'description' => 'Saves the site stylesheet: styles/<name>.css files whose site-wide classes u-* are referenced by settings.className. The CSS is analysed on save: errors return invalid_css with file, line and column, and nothing is saved. Media only as url("media:<file>"), never @import. Files not sent are kept; remove deletes names; prune "list" reports saved files missing from files, "apply" deletes them. dryRun true checks without saving.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'files' => ['type' => 'object', 'description' => 'Map of file name without .css to CSS source, for example {"main": ".u-lead{margin:0}"} for styles/main.css. Names match ^[a-z0-9][a-z0-9-]{0,40}$.', 'additionalProperties' => ['type' => 'string']],
                    'remove' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'File names without .css to delete.'],
                    'prune' => ['type' => 'string', 'enum' => ['list', 'apply'], 'description' => '"list" reports the saved files missing from files; "apply" deletes them.'],
                    'media' => ['type' => 'object', 'description' => 'Map of media file name to URL, for the media:<file> references; it takes precedence over the library.', 'additionalProperties' => ['type' => 'string']],
                    'dryRun' => ['type' => 'boolean', 'description' => 'true checks the CSS and reports the changes without saving.'],
                    'pending' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Only with dryRun: media file names that the same push uploads first; their media:<file> references count as found.'],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok'],
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'dryRun' => ['type' => 'boolean'],
                    'changes' => [
                        'type' => 'array',
                        'description' => 'Action per file (styles/<name>.css): created, updated, unchanged or removed.',
                        'items' => [
                            'type' => 'object',
                            'properties' => ['file' => ['type' => 'string'], 'action' => ['type' => 'string']],
                        ],
                    ],
                    'errors' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'file' => ['type' => 'string'],
                                'line' => ['type' => 'integer'],
                                'column' => ['type' => 'integer'],
                                'code' => ['type' => 'string'],
                                'message' => ['type' => 'string'],
                            ],
                        ],
                    ],
                    'prune' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Saved files (styles/<name>.css) missing from files.'],
                    'bytes' => ['type' => 'integer'],
                    'url' => ['type' => ['string', 'null']],
                    'error' => [
                        'type' => 'object',
                        'properties' => [
                            'code' => ['type' => 'string'],
                            'message' => ['type' => 'string'],
                            'fix' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
            'meta' => [
                'annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => false],
            ],
        ];
    }

    public function execute(array $input): array|\WP_Error
    {
        $files = $input['files'] ?? [];
        $remove = $input['remove'] ?? [];
        $prune = $input['prune'] ?? null;
        $dryRun = $input['dryRun'] ?? false;
        $media = $input['media'] ?? [];

        if (!is_array($files) || !self::allStrings($files)) {
            return self::invalid('files', $files, 'object of file name to CSS source');
        }
        if (!is_array($remove) || !self::allStrings($remove)) {
            return self::invalid('remove', $remove, 'array of file names');
        }
        if ($prune !== null && !in_array($prune, ['list', 'apply'], true)) {
            return self::invalid('prune', $prune, '"list" or "apply"');
        }
        if (!is_bool($dryRun)) {
            return self::invalid('dryRun', $dryRun, 'boolean');
        }
        if (!is_array($media) || !self::allStrings($media)) {
            return self::invalid('media', $media, 'object of media file name to URL');
        }

        $pending = $input['pending'] ?? [];
        if (!is_array($pending) || !self::allStrings($pending)) {
            return self::invalid('pending', $pending, 'array of media file names');
        }
        // Dry-run del push: i file che lo stesso push carica prima valgono come trovati, con un URL segnaposto.
        // Ogni altro media:<file> si risolve come nel salvataggio vero.
        if ($dryRun) {
            foreach ($pending as $file) {
                $media[$file] ??= 'https://media.invalid/' . rawurlencode($file);
            }
        }

        $result = SiteCss::save($files, array_values($remove), $prune, $dryRun, $media);
        if (!$dryRun) {
            AuditLog::record('site-css-set', 0, $result['ok'], $result['ok'] ? 'ok' : 'invalid_css');
        }
        if (!$result['ok']) {
            $result['error'] = [
                'code' => 'invalid_css',
                'message' => __('The site stylesheet has errors: nothing was saved.', 'nucleo'),
                'fix' => 'Fix the errors listed in errors (file, line, column, message) and send the files again.',
            ];
        }

        return $result;
    }

    public function permitted(array $input): bool
    {
        return current_user_can('edit_css');
    }

    /** @param array<mixed> $values */
    private static function allStrings(array $values): bool
    {
        return array_filter($values, static fn (mixed $value): bool => !is_string($value)) === [];
    }

    private static function invalid(string $path, mixed $received, string $allowed): \WP_Error
    {
        return new \WP_Error('invalid_input', sprintf(/* translators: %s: name of the input field */ __('The "%s" field is not valid.', 'nucleo'), $path), [
            'path' => $path,
            'received' => get_debug_type($received),
            'allowed' => $allowed,
            'fix' => sprintf('Send %s as %s.', $path, $allowed),
        ]);
    }
}
