<?php

declare(strict_types=1);

namespace Nucleo\Site;

defined('ABSPATH') || exit;

/** Invio delle lacune al team Nucleo (filtro nucleo/agent_report) e nuovi tentativi per quelle che il server non ha accettato. */
final class GapSender
{
    public const CRON = 'nucleo_gap_retry';

    /** Lacune reinviate a ogni esecuzione del cron. */
    private const BATCH = 5;

    public static function register(): void
    {
        add_action(self::CRON, [self::class, 'retry']);
    }

    /**
     * Invia una lacuna e salva l'esito. Senza il filtro (pacchetti Free) resta sul sito.
     * @return array{status:string, issue:?string, message:string}
     */
    public static function send(string $kind, string $need, string $block, string $workaround): array
    {
        $sent = apply_filters('nucleo/agent_report', null, $kind, $need, $block, $workaround);
        if (is_array($sent) && is_string($sent['status'] ?? null) && is_string($sent['message'] ?? null)) {
            $result = ['status' => $sent['status'], 'issue' => is_string($sent['issue'] ?? null) ? $sent['issue'] : null, 'message' => $sent['message']];
        } else {
            $result = ['status' => 'local', 'issue' => null, 'message' => 'Saved on this site only.'];
        }

        Gaps::markSent($need, $block, $result);
        if (in_array($result['status'], ['failed', 'rate_limited'], true) && !wp_next_scheduled(self::CRON)) {
            wp_schedule_single_event(time() + HOUR_IN_SECONDS, self::CRON);
        }

        return $result;
    }

    /**
     * Programma il cron se ci sono lacune in attesa e nessun giro previsto: copre le voci salvate
     * prima della coda (mai inviate) e un cron perso. Chiamata da gap-report e gap-list.
     */
    public static function ensureScheduled(): void
    {
        if (!wp_next_scheduled(self::CRON) && Gaps::due(PHP_INT_MAX, 1) !== []) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::CRON);
        }
    }

    /** Cron: reinvia le lacune dovute e programma il giro successivo, se ce ne sono ancora in attesa. */
    public static function retry(): void
    {
        foreach (Gaps::due(time(), self::BATCH) as $gap) {
            self::send($gap['kind'], $gap['need'], $gap['block'], $gap['workaround']);
        }

        // Tutte le voci in attesa, anche quelle con il tentativo ancora nel futuro.
        $waiting = Gaps::due(PHP_INT_MAX, PHP_INT_MAX);
        if ($waiting === []) {
            return;
        }

        $at = max(min(array_column($waiting, 'next')), time() + 15 * MINUTE_IN_SECONDS);
        wp_clear_scheduled_hook(self::CRON);
        wp_schedule_single_event($at, self::CRON);
    }
}
