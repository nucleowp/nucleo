<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

/**
 * Valori dei moduli cifrati nei transient, con la libreria sodium inclusa in WordPress.
 * La chiave nasce dal ticket o dal token del visitatore, di cui il sito salva solo un hash, e dalle chiavi segrete
 * di WordPress: una copia del database da sola non basta a leggere i valori.
 */
final class SealedValues
{
    /** @param array<string,mixed> $data */
    public static function seal(array $data, string $token): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox((string) wp_json_encode($data), $nonce, self::key($token)));
    }

    /**
     * Valori in chiaro; null se il token è diverso o il dato è alterato.
     * Un array è un transient salvato in chiaro prima della cifratura (0.8.25 e precedenti): vale fino alla sua scadenza.
     * @return array<string,mixed>|null
     */
    public static function open(mixed $sealed, string $token): ?array
    {
        if (is_array($sealed)) {
            return $sealed;
        }
        $raw = is_string($sealed) ? base64_decode($sealed, true) : false;
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $json = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::key($token),
        );
        $data = $json === false ? null : json_decode($json, true);

        return is_array($data) ? $data : null;
    }

    private static function key(string $token): string
    {
        return hash_hmac('sha256', 'nucleo-form-values|' . $token, wp_salt('secure_auth'), true);
    }
}
