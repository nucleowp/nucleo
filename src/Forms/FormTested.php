<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

/**
 * Moduli nc/native-form con un invio riuscito: "<doc>:<nodo>" => data dell'ultimo invio. Opzione senza autoload,
 * limitata ai invii più recenti.
 */
final class FormTested
{
    public const OPTION = 'nucleo_forms_tested';

    private const LIMIT = 500;

    /** Registra un invio riuscito; i documenti non validi non si registrano. */
    public static function record(int $doc, string $node): void
    {
        if ($doc <= 0) {
            return;
        }
        $entries = get_option(self::OPTION, []);
        $entries = is_array($entries) ? $entries : [];
        // Chiave tolta e riaggiunta: in coda, così l'ordine resta quello degli invii.
        unset($entries[$doc . ':' . $node]);
        $entries[$doc . ':' . $node] = time();
        update_option(self::OPTION, array_slice($entries, -self::LIMIT, null, true), false);
    }

    /** @return list<string> */
    public static function keys(): array
    {
        $entries = get_option(self::OPTION, []);

        return is_array($entries) ? array_map('strval', array_keys($entries)) : [];
    }
}
