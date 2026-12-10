<?php

declare(strict_types=1);

namespace Nucleo\Site;

defined('ABSPATH') || exit;

/** Invio delle lacune al team Nucleo (filtro nucleo/agent_report) e nuovi tentativi per quelle che il server non ha accettato. */
final class GapSender
{
    public const CRON = 'nucleo_gap_retry';

    /** Lacune reinviate a ogni esecuzione del cron o a ogni resend. */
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
        if (in_array($result['status'], ['failed', 'rate_limited', 'not_activated'], true) && !wp_next_scheduled(self::CRON)) {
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

    /**
     * Reinvia subito fino a BATCH lacune in attesa, anche quelle con il tentativo ancora nel futuro. Chiamata da gap-report con resend.
     * @return list<array{need:string, status:string, issue:?string}>
     */
    public static function resend(): array
    {
        return self::sendAll(Gaps::due(PHP_INT_MAX, self::BATCH));
    }

    /**
     * Conferma le lacune con queste chiavi sulla versione installata e le invia subito, fino a BATCH. Le altre confermate
     * partono con il cron. Chiamata da gap-report con resend e un elenco di chiavi.
     * @param list<string> $keys
     * @return list<array{need:string, status:string, issue:?string}>
     */
    public static function resendKeys(array $keys): array
    {
        return self::sendAll(array_slice(Gaps::confirm($keys), 0, self::BATCH));
    }

    /** Cron: reinvia le lacune dovute e programma il giro successivo, se ce ne sono ancora in attesa. */
    public static function retry(): void
    {
        $results = self::sendAll(Gaps::due(time(), self::BATCH));
        $limited = in_array('rate_limited', array_column($results, 'status'), true);

        // Tutte le voci in attesa, anche quelle con il tentativo ancora nel futuro.
        $waiting = Gaps::due(PHP_INT_MAX, PHP_INT_MAX);
        if ($waiting === []) {
            return;
        }

        // Dopo un rate_limited il giro successivo è tra un'ora, qualunque sia il tentativo delle altre voci.
        $at = $limited ? time() + HOUR_IN_SECONDS : max(min(array_column($waiting, 'next')), time() + 15 * MINUTE_IN_SECONDS);
        wp_clear_scheduled_hook(self::CRON);
        wp_schedule_single_event($at, self::CRON);
    }

    /**
     * Invia le lacune in ordine e si ferma al primo rate_limited: il server non accetta altro per ora.
     * @param list<array{need:string,block:string,workaround:string,page:string,count:int,first:string,last:string,kind:string,sent:?string,issue:?string,attempts:int,next:int,version:string}> $gaps
     * @return list<array{need:string, status:string, issue:?string}>
     */
    private static function sendAll(array $gaps): array
    {
        $results = [];
        foreach ($gaps as $gap) {
            $sent = self::send($gap['kind'], $gap['need'], $gap['block'], $gap['workaround']);
            $results[] = ['need' => $gap['need'], 'status' => $sent['status'], 'issue' => $sent['issue']];
            if ($sent['status'] === 'rate_limited') {
                break;
            }
        }

        return $results;
    }
}
