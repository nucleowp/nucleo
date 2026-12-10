<?php

declare(strict_types=1);

namespace Nucleo\Users;

defined('ABSPATH') || exit;

/**
 * Campi utente che un modulo può scrivere (ADR-013): FIXED, oppure meta:<chiave> registrata per user con show_in_rest
 * e non protetta. Alla scrittura serve anche edit_user_meta per l'utente (auth_callback compreso): vedi canWrite().
 */
final class UserFields
{
    public const FIXED = ['first_name', 'last_name', 'display_name', 'description', 'user_url'];

    /** La chiave si può dichiarare in fields di user.register e user.update (controllo al salvataggio). */
    public static function declarable(string $key): bool
    {
        if (in_array($key, self::FIXED, true)) {
            return true;
        }
        if (!str_starts_with($key, 'meta:') || strlen($key) <= 5) {
            return false;
        }
        $meta = substr($key, 5);
        $registered = get_registered_meta_keys('user');

        return isset($registered[$meta]) && is_array($registered[$meta])
            && !empty($registered[$meta]['show_in_rest'])
            && !is_protected_meta($meta, 'user');
    }

    /** L'utente collegato può scrivere la chiave sull'utente $userId (declarable e, per le meta, edit_user_meta). */
    public static function canWrite(string $key, int $userId): bool
    {
        if (!self::declarable($key)) {
            return false;
        }

        return in_array($key, self::FIXED, true) || current_user_can('edit_user_meta', $userId, substr($key, 5));
    }

    /** Valore ripulito per la chiave: url con esc_url_raw, description multilinea, il resto testo su una riga. */
    public static function clean(string $key, string $value): string
    {
        return match ($key) {
            'user_url' => esc_url_raw($value, ['http', 'https']),
            'description' => sanitize_textarea_field($value),
            default => sanitize_text_field($value),
        };
    }
}
