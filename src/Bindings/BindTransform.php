<?php

declare(strict_types=1);

namespace Nucleo\Bindings;

defined('ABSPATH') || exit;

use DateTimeImmutable;

/**
 * Trasformazione del valore letto da un bind: format (data), equals (vero/falso), map (valore per chiave).
 * Ordine: format, equals, map. Senza chiavi il valore resta com'è.
 */
final class BindTransform
{
    /**
     * $stored: valori salvati del campo (BindSlot::stored). equals e map li provano prima del testo: un select si
     * confronta con il valore dell'opzione oppure con la sua etichetta.
     *
     * @param array<string,mixed> $spec chiavi del bind: format, equals, map
     * @param list<string> $stored
     */
    public static function apply(string $value, array $spec, array $stored = []): string|bool|null
    {
        if (is_string($spec['format'] ?? null)) {
            $value = self::format($value, $spec['format']);
        }
        if (array_key_exists('equals', $spec) && is_scalar($spec['equals'])) {
            $value = in_array(self::text(is_bool($spec['equals']) ? $spec['equals'] : (string) $spec['equals']), [$value, ...$stored], true);
            $stored = [];
        }
        if (is_array($spec['map'] ?? null)) {
            // Chiave: un valore salvato o la stringa stessa, oppure 'true'/'false' per un booleano; chiave assente = null.
            $mapped = null;
            foreach ([...$stored, is_bool($value) ? ($value ? 'true' : 'false') : $value] as $key) {
                if (array_key_exists($key, $spec['map'])) {
                    $mapped = $spec['map'][$key];
                    break;
                }
            }

            return is_bool($mapped) || is_string($mapped) ? $mapped : (is_scalar($mapped) ? (string) $mapped : null);
        }

        return $value;
    }

    /** Testo di un valore trasformato: true è '1', false e null sono vuoti. */
    public static function text(string|bool|null $v): string
    {
        if ($v === null || $v === false) {
            return '';
        }

        return $v === true ? '1' : $v;
    }

    /** Data Y-m-d o Y-m-d\TH:i formattata con wp_date; un valore che non è una data valida resta com'è. */
    private static function format(string $value, string $format): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/', $value) !== 1) {
            return $value;
        }
        $pattern = str_contains($value, 'T') ? 'Y-m-d\TH:i' : 'Y-m-d';
        $date = DateTimeImmutable::createFromFormat('!' . $pattern, $value, wp_timezone());
        if ($date === false || $date->format($pattern) !== $value) {
            return $value;
        }

        $out = wp_date($format, $date->getTimestamp());

        return is_string($out) ? $out : $value;
    }
}
