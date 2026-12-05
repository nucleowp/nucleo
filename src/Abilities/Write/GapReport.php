<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Write;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Site\Gaps;

/** nucleo/gap-report: segnala una cosa che il design chiede e Nucleo non sa fare, con il workaround usato. */
final class GapReport implements AbilityDefinition
{
    public function name(): string
    {
        return 'nucleo/gap-report';
    }

    public function args(): array
    {
        return [
            'label' => __('Report a Nucleo gap', 'nucleo'),
            'description' => 'Call this whenever Nucleo cannot do what the design needs, before any workaround. need: what is missing (1-500 characters). block: the nc/... block concerned, if any. workaround: what you did instead (at most 1000 characters); the workaround goes in style.custom of the node, never in mu-plugins, theme code or wp_head. page: the page concerned (at most 200 characters). Repeating the same block and need increases the count. kind: limit (default, Nucleo cannot do it) or bug (Nucleo does it wrong). Report only real, verified problems, one call per problem.'
                ,
            'input_schema' => [
                'type' => 'object',
                'required' => ['need'],
                'properties' => [
                    'need' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500, 'description' => 'What Nucleo cannot do.'],
                    'block' => ['type' => 'string', 'description' => 'Nucleo block concerned, such as nc/section-ref.'],
                    'workaround' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'What was done instead, in style.custom of the node.'],
                    'page' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Page concerned. Stays on this site.'],
                    'kind' => ['type' => 'string', 'enum' => ['limit', 'bug'], 'description' => 'limit (default) or bug.'],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok'],
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Times this gap has been reported.'],
                    'sent' => [
                        'type' => 'object',
                        'description' => 'Delivery to the Nucleo team. status: created, merged, duplicate, local (saved on this site only), off, rate_limited or failed.',
                        'properties' => [
                            'status' => ['type' => 'string'],
                            'issue' => ['type' => ['string', 'null']],
                            'message' => ['type' => 'string'],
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
                'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false],
            ],
        ];
    }

    public function execute(array $input): array
    {
        $result = Gaps::report(
            is_string($input['need'] ?? null) ? $input['need'] : '',
            is_string($input['block'] ?? null) ? $input['block'] : '',
            is_string($input['workaround'] ?? null) ? $input['workaround'] : '',
            is_string($input['page'] ?? null) ? $input['page'] : '',
        );
        if (is_wp_error($result)) {
            return ['ok' => false, 'error' => ['code' => $result->get_error_code(), 'message' => $result->get_error_message()]];
        }

        $kind = ($input['kind'] ?? 'limit') === 'bug' ? 'bug' : 'limit';

        return ['ok' => true, 'count' => $result['count'], 'sent' => self::send($kind, $input)];
    }

    /**
     * Invio al team Nucleo a ogni chiamata: il server scarta i doppioni della stessa licenza, così un invio fallito riparte
     * alla chiamata successiva. Senza il filtro (pacchetti Free) la segnalazione resta sul sito.
     * @param array<string,mixed> $input
     * @return array{status:string, issue:?string, message:string}
     */
    private static function send(string $kind, array $input): array
    {
        $sent = apply_filters(
            'nucleo/agent_report',
            null,
            $kind,
            trim(is_string($input['need'] ?? null) ? $input['need'] : ''),
            trim(is_string($input['block'] ?? null) ? $input['block'] : ''),
            trim(is_string($input['workaround'] ?? null) ? $input['workaround'] : ''),
        );
        if (is_array($sent) && is_string($sent['status'] ?? null) && is_string($sent['message'] ?? null)) {
            return ['status' => $sent['status'], 'issue' => is_string($sent['issue'] ?? null) ? $sent['issue'] : null, 'message' => $sent['message']];
        }

        return ['status' => 'local', 'issue' => null, 'message' => 'Saved on this site only.'];
    }

    public function permitted(array $input): bool
    {
        return current_user_can('edit_pages');
    }
}
