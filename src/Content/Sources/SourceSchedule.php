<?php

declare(strict_types=1);

namespace Nucleo\Content\Sources;

defined('ABSPATH') || exit;

/**
 * Pianificazione delle fonti in wp-cron (#346): un evento per fonte, con argomento [id], eseguito con i permessi dell'owner.
 */
final class SourceSchedule
{
    public static function register(): void
    {
        add_action(Sources::HOOK, [self::class, 'handle']);
    }

    /**
     * Allinea gli eventi alle fonti salvate: crea o riprogramma quello di ciascuna, rimuove quelli di fonti non più salvate.
     */
    public static function sync(): void
    {
        $sources = SourceStore::all();
        foreach ($sources as $key => $source) {
            $id = (string) $key;
            $event = wp_get_scheduled_event(Sources::HOOK, [$id]);
            if (!$event instanceof \stdClass || $event->schedule !== $source->schedule) {
                wp_clear_scheduled_hook(Sources::HOOK, [$id]);
                wp_schedule_event(time(), $source->schedule, Sources::HOOK, [$id]);
            }
        }

        $crons = _get_cron_array();
        foreach (is_array($crons) ? $crons : [] as $timestamp => $hooks) {
            foreach ($hooks[Sources::HOOK] ?? [] as $event) {
                $args = $event['args'] ?? [];
                $id = $args[0] ?? null;
                if (!is_string($id) || !isset($sources[$id])) {
                    wp_unschedule_event((int) $timestamp, Sources::HOOK, array_values((array) $args));
                }
            }
        }
    }

    /**
     * Esegue una fonte dal cron con i permessi del suo owner; senza owner valido registra l'errore nello stato.
     */
    public static function handle(string $id): void
    {
        $source = SourceStore::get($id);
        if ($source === null) {
            wp_clear_scheduled_hook(Sources::HOOK, [$id]);

            return;
        }

        if ($source->owner === 0 || !user_can($source->owner, 'manage_options')) {
            SourceStore::setStatus($id, [
                'at' => time(),
                'ok' => false,
                'dryRun' => false,
                'counts' => ['rows' => 0, 'updated' => 0, 'unchanged' => 0, 'notFound' => 0, 'failed' => 0],
                'errors' => [],
                'error' => ['code' => 'owner_missing', 'message' => __('The owner of this source is missing or cannot manage options.', 'nucleo')],
            ]);

            return;
        }

        $previous = get_current_user_id();
        wp_set_current_user($source->owner);
        try {
            (new SourceRunner())->run($source);
        } finally {
            wp_set_current_user($previous);
        }
    }
}
