<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Read;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Site\SiteCss;

/** nucleo/site-css-get: fogli di stile del sito salvati, con URL e classi del foglio pubblicato. */
final class SiteCssGet implements AbilityDefinition
{
    public function name(): string
    {
        return 'nucleo/site-css-get';
    }

    public function args(): array
    {
        return [
            'label' => __('Get site stylesheet', 'nucleo'),
            'description' => 'Returns the saved site stylesheet: files (name without .css to CSS source, as sent to site-css-set), the URL of the published sheet, its size in bytes and the classes it defines. Read only.',
            'input_schema' => ['type' => 'object', 'additionalProperties' => false],
            'output_schema' => [
                'type' => 'object',
                'required' => ['files', 'bytes', 'url', 'classes'],
                'properties' => [
                    'files' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                    'bytes' => ['type' => 'integer'],
                    'url' => ['type' => ['string', 'null']],
                    'classes' => ['type' => 'array', 'items' => ['type' => 'string']],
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
        return [
            'files' => SiteCss::files(),
            'bytes' => SiteCss::bytes(),
            'url' => SiteCss::url(),
            'classes' => SiteCss::classes(),
        ];
    }

    public function permitted(array $input): bool
    {
        return current_user_can('edit_posts');
    }
}
