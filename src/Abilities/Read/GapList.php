<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Read;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Site\GapSender;
use Nucleo\Site\Gaps;

/** nucleo/gap-list: lacune di Nucleo segnalate dagli agenti, dalla più recente. */
final class GapList implements AbilityDefinition
{
    public function name(): string
    {
        return 'nucleo/gap-list';
    }

    public function args(): array
    {
        return [
            'label' => __('Nucleo gaps', 'nucleo'),
            'description' => 'Things the design needed that Nucleo could not do, reported with gap-report: need, block, workaround, page, count (times reported), first and last date (Y-m-d), kind (limit, bug or pattern: a fallback that worked, counted here and never sent), sent (status of the last delivery to the Nucleo team, null if never sent), issue (URL of the issue or null), issueNumber, version (the Nucleo version the gap was last reported with), key (stable id for gap-report resend and discard) and stale (true when the gap has no issue and comes from an older Nucleo version). A stale gap is not sent again, since it may be fixed: check it on this version, then send it with gap-report resend: [key] or remove it with discard: [key]. Newest first. patterns: number of pattern entries; their count says how many times each fallback was used. queue: waiting (gaps waiting to be sent again), nextRun (UTC time of the next retry, or null) and overdue (true if the retry is more than 15 minutes late, because WP-Cron did not run).',
            'input_schema' => [
                'type' => 'object',
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok', 'gaps', 'patterns', 'queue'],
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'gaps' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'required' => ['need', 'block', 'workaround', 'page', 'count', 'first', 'last'],
                            'properties' => [
                                'need' => ['type' => 'string'],
                                'block' => ['type' => 'string'],
                                'workaround' => ['type' => 'string'],
                                'page' => ['type' => 'string'],
                                'count' => ['type' => 'integer', 'minimum' => 1],
                                'first' => ['type' => 'string'],
                                'last' => ['type' => 'string'],
                                'kind' => ['type' => 'string', 'enum' => ['limit', 'bug', 'pattern']],
                                'sent' => ['type' => ['string', 'null']],
                                'issue' => ['type' => ['string', 'null']],
                                'issueNumber' => ['type' => ['integer', 'null'], 'minimum' => 1],
                                'version' => ['type' => 'string'],
                                'key' => ['type' => 'string'],
                                'stale' => ['type' => 'boolean'],
                            ],
                        ],
                    ],
                    'patterns' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Entries of kind pattern: fallbacks that worked, counted on this site and never sent.'],
                    'queue' => [
                        'type' => 'object',
                        'required' => ['waiting', 'nextRun', 'overdue'],
                        'properties' => [
                            'waiting' => ['type' => 'integer', 'minimum' => 0],
                            'stale' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Gaps not delivered from an older Nucleo version: check them, then resend or discard them.'],
                            'nextRun' => ['type' => ['string', 'null'], 'description' => 'ISO 8601 UTC, or null when no retry is scheduled.'],
                            'overdue' => ['type' => 'boolean'],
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
        GapSender::ensureScheduled();

        $gaps = array_map(static function (array $gap): array {
            $gap['issueNumber'] = $gap['issue'] !== null && preg_match('~/issues/(\d+)$~', $gap['issue'], $match) === 1
                ? (int) $match[1]
                : null;
            $gap['key'] = Gaps::key($gap);
            $gap['stale'] = Gaps::isStale($gap);

            return $gap;
        }, Gaps::all());

        $next = wp_next_scheduled(GapSender::CRON);

        return [
            'ok' => true,
            'gaps' => $gaps,
            'patterns' => count(array_filter($gaps, static fn (array $gap): bool => $gap['kind'] === 'pattern')),
            'queue' => [
                'waiting' => count(Gaps::due(PHP_INT_MAX, PHP_INT_MAX)),
                'stale' => count(array_filter($gaps, static fn (array $gap): bool => $gap['stale'])),
                'nextRun' => $next === false ? null : gmdate('Y-m-d\TH:i:s\Z', $next),
                // WP-Cron gira alle visite del sito: un giro passato da oltre un quarto d'ora non è ancora partito.
                'overdue' => $next !== false && $next < time() - 15 * MINUTE_IN_SECONDS,
            ],
        ];
    }

    public function permitted(array $input): bool
    {
        return current_user_can('edit_posts');
    }
}
