<?php

declare(strict_types=1);

namespace Nucleo\Runtime;

defined('ABSPATH') || exit;

/**
 * Chi guarda la pagina, per il rendering di Nucleo. Senza simulazione delega a WordPress.
 * Con una Persona attiva l'utente WordPress corrente è l'utente 0 (mai più privilegi) e solo Nucleo legge ruolo e dati simulati.
 * Mai cookie, sessioni o utenti creati. Vedi docs/22-anteprima-come-visitatore.md, sezione 2.
 */
final class Viewer
{
    /** Meta utente che segna un utente di prova; si imposta solo da wp-admin o WP-CLI. */
    public const PERSONA_META = '_nucleo_preview_persona';

    private static ?Persona $persona = null;
    private static int $requester = 0;

    /**
     * Esegue $fn con la Persona attiva e l'utente WordPress 0, poi ripristina utente e Persona precedenti (anche su eccezione, anche annidato).
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function run(Persona $persona, callable $fn): mixed
    {
        $requester = self::$persona === null ? get_current_user_id() : self::$requester;
        $saved = self::save();
        self::enter($persona, $requester);
        try {
            return $fn();
        } finally {
            self::restore($saved);
        }
    }

    /** Come run, ma fino alla fine della richiesta (pagina firmata dell'anteprima, aperta anche senza sessione). */
    public static function begin(Persona $persona, int $requesterId): void
    {
        self::enter($persona, $requesterId);
    }

    /** Utente reale che ha chiesto l'anteprima; senza simulazione l'utente corrente. */
    public static function requesterId(): int
    {
        return self::$persona === null ? get_current_user_id() : self::$requester;
    }

    public static function simulated(): bool
    {
        return self::$persona !== null;
    }

    public static function persona(): ?Persona
    {
        return self::$persona;
    }

    public static function loggedIn(): bool
    {
        if (self::$persona === null) {
            return is_user_logged_in();
        }

        return self::$persona->as !== Persona::ANONYMOUS;
    }

    /** @return list<string> */
    public static function roles(): array
    {
        if (self::$persona === null) {
            return array_values(wp_get_current_user()->roles);
        }
        if (self::$persona->as === Persona::ROLE) {
            return [self::$persona->role];
        }
        if (self::$persona->as === Persona::USER) {
            $user = get_userdata(self::$persona->userId);

            return $user instanceof \WP_User ? array_values($user->roles) : [];
        }

        return [];
    }

    public static function id(): int
    {
        if (self::$persona === null) {
            return get_current_user_id();
        }

        return self::$persona->userId;
    }

    public static function user(): ?\WP_User
    {
        if (self::$persona === null) {
            $user = wp_get_current_user();

            return $user->ID > 0 ? $user : null;
        }
        if (self::$persona->as !== Persona::USER) {
            return null;
        }

        $user = get_userdata(self::$persona->userId);

        return $user instanceof \WP_User ? $user : null;
    }

    /**
     * Se $requesterId può vedere la pagina come $persona: true, oppure il codice dell'errore
     * ('unknown_role', 'not_persona', 'cannot_edit_user', 'more_caps').
     */
    public static function allowed(Persona $persona, int $requesterId): true|string
    {
        if ($persona->as === Persona::ANONYMOUS) {
            return true;
        }
        if ($persona->as === Persona::ROLE) {
            return wp_roles()->is_role($persona->role) ? true : 'unknown_role';
        }

        $target = get_userdata($persona->userId);
        if (!$target instanceof \WP_User || get_user_meta($persona->userId, self::PERSONA_META, true) !== '1') {
            return 'not_persona';
        }
        if (!user_can($requesterId, 'edit_user', $persona->userId)) {
            return 'cannot_edit_user';
        }

        $requester = get_userdata($requesterId);
        $have = $requester instanceof \WP_User ? $requester->allcaps : [];
        foreach ($target->allcaps as $cap => $granted) {
            if (!$granted || wp_roles()->is_role((string) $cap)) {
                continue;
            }
            if (empty($have[$cap])) {
                return 'more_caps';
            }
        }

        return true;
    }

    /** @return array{persona:?Persona,requester:int,hadUser:bool,user:mixed} */
    private static function save(): array
    {
        return [
            'persona' => self::$persona,
            'requester' => self::$requester,
            'hadUser' => array_key_exists('current_user', $GLOBALS),
            'user' => $GLOBALS['current_user'] ?? null,
        ];
    }

    /** @param array{persona:?Persona,requester:int,hadUser:bool,user:mixed} $saved */
    private static function restore(array $saved): void
    {
        self::$persona = $saved['persona'];
        self::$requester = $saved['requester'];
        if ($saved['hadUser']) {
            $GLOBALS['current_user'] = $saved['user'];
        } else {
            unset($GLOBALS['current_user']);
        }
    }

    private static function enter(Persona $persona, int $requesterId): void
    {
        self::$persona = $persona;
        self::$requester = $requesterId;
        $GLOBALS['current_user'] = new \WP_User(0);
    }
}
