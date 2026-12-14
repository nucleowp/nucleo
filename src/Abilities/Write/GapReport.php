<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Write;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Docs\Reference;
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
            'description' => 'Call this when no level of Nucleo covers what the design needs, or when Nucleo does it wrong. Levels, in order: ' . Reference::LEVELS . '. A need solved at a level before components is not a gap: do not report it as limit. need: what is missing (1-2000 characters), required unless resend is true. block: the nc/... block concerned, or a lowercase area word (cli, tokens, guide), if any. workaround: what you did instead (at most 1000 characters); the workaround stays inside the levels of Nucleo (for example style.roles, style.parts, style.custom, the site stylesheet), never in mu-plugins, theme code or wp_head. page: the page concerned (at most 200 characters). Repeating the same block and need increases the count. kind: limit (default, no level covers it), bug (Nucleo does it wrong) or pattern (a fallback that worked at a level before components: saved and counted on this site only, never sent to the Nucleo team; repeated patterns help choose future presets). resend: true without need sends now the gaps waiting for a retry (up to 5) and returns them in sent as a list; with need it is ignored. resend can also be a list of gap keys (key from gap-list): it confirms those gaps on the installed version, also the stale ones of an older version that you checked are still true, and sends them now (up to 5, the rest by the site retry). discard: list of gap keys to remove from this site, for example stale gaps already fixed. A gap from an older Nucleo version is never sent on its own: check it, then resend it by key or discard it. Report only real, verified problems, one call per problem.'
                ,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'need' => ['type' => 'string', 'description' => 'What Nucleo cannot do, at most 2000 characters. Required unless resend is true.'],
                    'block' => ['type' => 'string', 'description' => 'Nucleo block concerned, such as nc/section-ref, or the area when no block is involved: a lowercase word such as cli, tokens, guide or forms.'],
                    'workaround' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'What was done instead, inside the levels of Nucleo (for example style.roles, style.custom, the site stylesheet). For kind pattern: the fallback that worked.'],
                    'page' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Page concerned. Stays on this site.'],
                    'kind' => ['type' => 'string', 'enum' => ['limit', 'bug', 'pattern'], 'description' => 'limit (default), bug, or pattern (a fallback that worked: counted on this site, never sent).'],
                    'resend' => [
                        'type' => ['boolean', 'array'],
                        'items' => ['type' => 'string', 'pattern' => '^[a-f0-9]{10}$'],
                        'maxItems' => 50,
                        'description' => 'true without need: send now the gaps waiting for a retry (up to 5). A list of gap keys: confirm those gaps on the installed version and send them. Ignored when need is given.',
                    ],
                    'discard' => [
                        'type' => 'array',
                        'items' => ['type' => 'string', 'pattern' => '^[a-f0-9]{10}$'],
                        'maxItems' => 200,
                        'description' => 'Gap keys to remove from this site. Ignored when need is given.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok'],
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Times this gap has been reported.'],
                    'discarded' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Keys removed by discard.'],
                    'unknown' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Keys of resend or discard that match no gap, or a gap that already has an issue.'],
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

        $keysOf = static fn (mixed $raw): array => is_array($raw)
            ? array_values(array_unique(array_filter($raw, static fn (mixed $k): bool => is_string($k) && preg_match('/^[a-f0-9]{10}$/D', $k) === 1)))
            : [];
        $resendKeys = $keysOf($input['resend'] ?? null);
        $discardKeys = $keysOf($input['discard'] ?? null);
        if ($need === '' && ($resendKeys !== [] || $discardKeys !== [])) {
            $out = ['ok' => true];
            $unknown = [];
            if ($discardKeys !== []) {
                $out['discarded'] = Gaps::discard($discardKeys);
                $unknown = array_diff($discardKeys, $out['discarded']);
            }
            if ($resendKeys !== []) {
                $confirmed = array_map([Gaps::class, 'key'], array_filter(Gaps::all(), static fn (array $gap): bool => $gap['issue'] === null && $gap['kind'] !== 'pattern'));
                $unknown = array_merge($unknown, array_diff($resendKeys, $confirmed));
                $out['sent'] = GapSender::resendKeys($resendKeys);
            }
            if ($unknown !== []) {
                $out['unknown'] = array_values(array_unique($unknown));
            }
            GapSender::ensureScheduled();

            return $out;
        }

        if ($need === '' && ($input['resend'] ?? false) === true) {
            $resent = GapSender::resend();
            GapSender::ensureScheduled();

            return ['ok' => true, 'sent' => $resent];
        }

        $kind = in_array($input['kind'] ?? null, ['bug', 'pattern'], true) ? $input['kind'] : 'limit';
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

        // Un pattern è un ripiego riuscito: si conta sul sito e non parte mai.
        if ($kind === 'pattern') {
            return ['ok' => true, 'count' => $result['count'], 'sent' => ['status' => 'local', 'issue' => null, 'message' => 'Pattern counted on this site, never sent.']];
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
