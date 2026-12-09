<?php

declare(strict_types=1);

namespace Nucleo\Users;

defined('ABSPATH') || exit;

/**
 * Ruoli che un modulo può assegnare a un utente nuovo (ADR-013): esistono, e ogni capacità concessa sta in CEILING.
 * Il tetto è fisso nel codice: vale anche se default_role del sito è stato alzato.
 */
final class RolePolicy
{
    /** Capacità massime di un ruolo assegnabile alla registrazione. */
    public const CEILING = ['read', 'level_0'];

    public static function allowed(string $role): bool
    {
        $object = $role === '' ? null : get_role($role);
        if (!$object instanceof \WP_Role) {
            return false;
        }
        foreach ($object->capabilities as $cap => $granted) {
            if ($granted && !in_array((string) $cap, self::CEILING, true)) {
                return false;
            }
        }

        return true;
    }

    /** Ruolo di serie del sito se assegnabile, altrimenti ''. */
    public static function defaultRole(): string
    {
        $role = (string) get_option('default_role', 'subscriber');

        return self::allowed($role) ? $role : '';
    }
}
