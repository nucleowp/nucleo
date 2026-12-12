<?php

declare(strict_types=1);

namespace Nucleo\Messages;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Registry;

/** messages del sito: blocco → chiave → testo, opzione nucleo_messages, esportata in site.json → site.messages. */
final class SiteMessages
{
    public const OPTION = 'nucleo_messages';

    /** @return array<string,array<string,string>> */
    public static function all(): array
    {
        // Fuori da WordPress (compilazione nei test unitari) non ci sono messaggi del sito.
        if (!function_exists('get_option')) {
            return [];
        }
        $stored = get_option(self::OPTION, []);
        if (!is_array($stored)) {
            return [];
        }

        $messages = [];
        foreach ($stored as $block => $keys) {
            if (!is_string($block) || !is_array($keys)) {
                continue;
            }
            foreach ($keys as $key => $text) {
                if (is_string($key) && is_string($text)) {
                    $messages[$block][$key] = $text;
                }
            }
        }

        return $messages;
    }

    /** Messaggio di errore in inglese tradotto, o null se $value è valido. */
    public static function check(mixed $value, Registry $registry): ?string
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return __('"messages" must be an object from block name to an object from message key to text.', 'nucleo');
        }

        foreach ($value as $block => $keys) {
            $block = (string) $block;
            $manifest = $registry->get($block);
            if ($manifest === null) {
                /* translators: %s: block name. */
                return sprintf(__('Block "%s" is not registered.', 'nucleo'), $block);
            }
            if (!is_array($keys)) {
                /* translators: %s: block name. */
                return sprintf(__('Messages of block "%s" must be an object from message key to text.', 'nucleo'), $block);
            }

            $allowed = array_keys($manifest->messages);
            foreach ($keys as $key => $text) {
                $key = (string) $key;
                if (!isset($manifest->messages[$key])) {
                    $fix = self::nearest($key, $allowed);
                    if ($fix !== '') {
                        /* translators: 1: message key, 2: block name, 3: nearest declared message key. */
                        return sprintf(__('Message "%1$s" is not declared by block "%2$s". Did you mean "%3$s"?', 'nucleo'), $key, $block, $fix);
                    }
                    /* translators: 1: message key, 2: block name. */
                    return sprintf(__('Message "%1$s" is not declared by block "%2$s".', 'nucleo'), $key, $block);
                }
                if (!is_string($text)) {
                    /* translators: 1: message key, 2: block name. */
                    return sprintf(__('Message "%1$s" of block "%2$s" must be a string.', 'nucleo'), $key, $block);
                }

                $spec = $manifest->messages[$key];
                if (($spec['syntax'] ?? '') === 'form') {
                    continue;
                }
                try {
                    MessageTemplate::compile($text, $spec['placeholders'], $spec['live'] ?? false);
                } catch (MessageException $e) {
                    /* translators: 1: message key, 2: block name, 3: reason. */
                    return sprintf(__('Message "%1$s" of block "%2$s" is not valid: %3$s', 'nucleo'), $key, $block, $e->getMessage());
                }
            }
        }

        return null;
    }

    /**
     * Salva i messaggi (testi vuoti tolti; nessun testo: cancella l'opzione) e, se cambiano, accoda la ricompilazione
     * di tutti i documenti.
     * @param array<string,array<string,string>> $messages
     */
    public static function save(array $messages): void
    {
        $clean = [];
        foreach ($messages as $block => $keys) {
            foreach ($keys as $key => $text) {
                if (is_string($block) && is_string($key) && is_string($text) && trim($text) !== '') {
                    $clean[$block][$key] = $text;
                }
            }
        }

        $before = self::all();
        if ($clean === []) {
            delete_option(self::OPTION);
        } else {
            update_option(self::OPTION, $clean, false);
        }

        if ($clean !== $before) {
            \Nucleo\Compiler\RebuildQueue::enqueueAll();
        }
    }

    /**
     * Chiave più vicina per distanza di Levenshtein; stringa vuota se non ce ne sono.
     * @param list<string> $allowed
     */
    private static function nearest(string $key, array $allowed): string
    {
        $best = '';
        $distance = PHP_INT_MAX;
        foreach ($allowed as $candidate) {
            $d = levenshtein($key, (string) $candidate);
            if ($d < $distance) {
                $distance = $d;
                $best = (string) $candidate;
            }
        }

        return $best;
    }
}
