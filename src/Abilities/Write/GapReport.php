<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Write;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Site\GapSender;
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
            'description' => 'Call this whenever Nucleo cannot do what the design needs, before any workaround. need: what is missing (1-500 characters), required unless resend is true. block: the nc/... block concerned, or a lowercase area word (cli, tokens, guide), if any. workaround: what you did instead (at most 1000 characters); the workaround goes in style.custom of the node, never in mu-plugins, theme code or wp_head. page: the page concerned (at most 200 characters). Repeating the same block and need increases the count. kind: limit (default, Nucleo cannot do it) or bug (Nucleo does it wrong). resend: true without need sends now the gaps waiting for a retry (up to 5) and returns them in sent as a list; with need it is ignored. Report only real, verified problems, one call per problem.'
                ,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'need' => ['type' => 'string', 'description' => 'What Nucleo cannot do, at most 500 characters. Required unless resend is true.'],
                    'block' => ['type' => 'string', 'description' => 'Nucleo block concerned, such as nc/section-ref, or the area when no block is involved: a lowercase word such as cli, tokens, guide or forms.'],
                    'workaround' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'What was done instead, in style.custom of the node.'],
                    'page' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Page concerned. Stays on this site.'],
                    'kind' => ['type' => 'string', 'enum' => ['limit', 'bug'], 'description' => 'limit (default) or bug.'],
                    'resend' => ['type' => 'boolean', 'description' => 'true without need: send now the gaps waiting for a retry (up to 5). Ignored when need is given.'],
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
                        'type' => ['object', 'array'],
                        'description' => 'For a report: delivery to the Nucleo team. status: created, merged, duplicate, local (saved on this site only), off, unlicensed, rate_limited, not_activated (the license has no activation for this site address, for example after a change of domain or port: activate it again) or failed. rate_limited, not_activated and failed are retried later by the site. For resend: list of {need, status, issue}, in the same statuses.',
                        'properties' => [
                            'status' => ['type' => 'string'],
                            'issue' => ['type' => ['string', 'null']],
                            'message' => ['type' => 'string'],
                        ],
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'need' => ['type' => 'string'],
                                'status' => ['type' => 'string'],
                                'issue' => ['type' => ['string', 'null']],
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
                'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false],
            ],
        ];
    }

    public function execute(array $input): array
    {
        $need = trim(is_string($input['need'] ?? null) ? $input['need'] : '');

        if ($need === '' && ($input['resend'] ?? false) === true) {
            $resent = GapSender::resend();
            GapSender::ensureScheduled();

            return ['ok' => true, 'sent' => $resent];
        }

        $kind = ($input['kind'] ?? 'limit') === 'bug' ? 'bug' : 'limit';
        $block = trim(is_string($input['block'] ?? null) ? $input['block'] : '');
        $workaround = trim(is_string($input['workaround'] ?? null) ? $input['workaround'] : '');

        $result = Gaps::report(
            $need,
            $block,
            $workaround,
            is_string($input['page'] ?? null) ? $input['page'] : '',
            $kind,
        );
        if (is_wp_error($result)) {
            return ['ok' => false, 'error' => ['code' => $result->get_error_code(), 'message' => $result->get_error_message()]];
        }

        // Una lacuna già segnalata come issue non si reinvia: il team la vede già.
        $issue = null;
        foreach (Gaps::all() as $gap) {
            if ($gap['block'] === $block && mb_strtolower($gap['need']) === mb_strtolower($need)) {
                $issue = $gap['issue'];
                break;
            }
        }

        $sent = $issue !== null
            ? ['status' => 'duplicate', 'issue' => $issue, 'message' => 'Already reported.']
            : GapSender::send($kind, $need, $block, $workaround);

        GapSender::ensureScheduled();

        return ['ok' => true, 'count' => $result['count'], 'sent' => $sent];
    }

    public function permitted(array $input): bool
    {
        return current_user_can('edit_pages');
    }
}
