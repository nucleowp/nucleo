<?php

declare(strict_types=1);

namespace Nucleo\Users;

defined('ABSPATH') || exit;

use Nucleo\Forms\FormRest;

/**
 * Pagine di accesso, recupero password, nuova password e uscita, impostazione users.pages di nucleo/settings-set: ogni voce è un
 * riferimento di collegamento (page:<slug>, home, archive:…) o un URL del sito. Stringa vuota = voce non impostata.
 */
final class UserPages
{
    public const OPTION = 'nucleo_user_pages';
    public const KEYS = ['login', 'lostPassword', 'resetPassword', 'afterLogout'];

    /** @return array<string,string> */
    public static function refs(): array
    {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        $refs = [];
        foreach (self::KEYS as $key) {
            $refs[$key] = is_string($stored[$key] ?? null) ? $stored[$key] : '';
        }

        return $refs;
    }

    /** URL risolto della voce, con la stessa risoluzione dei moduli; null se non impostata o non risolvibile. */
    public static function url(string $key): ?string
    {
        if (!in_array($key, self::KEYS, true)) {
            return null;
        }
        $ref = self::refs()[$key];

        return $ref === '' ? null : FormRest::redirectUrl($ref);
    }

    /**
     * Link per impostare la password con la chiave di get_password_reset_key(): la pagina resetPassword con ?key=&login=,
     * altrimenti wp-login.php?action=rp di WordPress.
     */
    public static function resetUrl(string $login, string $key): string
    {
        $page = self::url('resetPassword');
        if ($page === null) {
            return network_site_url('wp-login.php?action=rp&key=' . rawurlencode($key) . '&login=' . rawurlencode($login), 'login');
        }

        return add_query_arg(['key' => rawurlencode($key), 'login' => rawurlencode($login)], $page);
    }

    /**
     * Dopo l'uscita si va alla pagina afterLogout, a meno che la richiesta non indichi un redirect_to. Con la pagina
     * resetPassword anche le mail di WordPress (recupero password, nuovo utente) portano lì invece che a wp-login.php.
     */
    public static function register(): void
    {
        // Su un sito singolo network_site_url() passa da site_url(): servono tutti e due.
        $resetLink = static function (string $url, string $path): string {
            if (!str_starts_with($path, 'wp-login.php?') || self::url('resetPassword') === null) {
                return $url;
            }
            parse_str(substr($path, strlen('wp-login.php?')), $query);
            if (($query['action'] ?? null) !== 'rp') {
                return $url;
            }
            $key = is_string($query['key'] ?? null) ? $query['key'] : '';
            $login = is_string($query['login'] ?? null) ? $query['login'] : '';

            return $key === '' || $login === '' ? $url : self::resetUrl($login, $key);
        };
        // Solo dopo che WordPress ha creato una chiave (get_password_reset_key): le altre richieste non pagano i filtri.
        add_action('retrieve_password', static function () use ($resetLink): void {
            if (!has_filter('site_url', $resetLink)) {
                add_filter('network_site_url', $resetLink, 10, 2);
                add_filter('site_url', $resetLink, 10, 2);
            }
        });
        add_filter('logout_redirect', static function (string $redirectTo, string $requested): string {
            if ($requested !== '') {
                return $redirectTo;
            }

            return self::url('afterLogout') ?? $redirectTo;
        }, 10, 2);
    }

    public static function logoutUrl(): string
    {
        return wp_logout_url(self::url('afterLogout') ?? home_url('/'));
    }

    /**
     * Controlla le chiavi e i riferimenti prima di scrivere: restituisce il messaggio o null.
     * @param array<array-key,mixed> $pages
     */
    public static function check(array $pages): ?string
    {
        foreach ($pages as $key => $ref) {
            if (!is_string($key) || !in_array($key, self::KEYS, true)) {
                /* translators: %s: name of an unknown key of users.pages. */
                return sprintf(__('Unknown key in "users.pages": %s.', 'nucleo'), (string) $key);
            }
            if (!is_string($ref)) {
                /* translators: %s: name of a key of users.pages. */
                return sprintf(__('"users.pages.%s" must be a string.', 'nucleo'), $key);
            }
            $ref = trim($ref);
            if ($ref !== '' && FormRest::redirectUrl($ref) === null) {
                /* translators: %s: name of a key of users.pages. */
                return sprintf(__('"users.pages.%s" must be an existing page, home, archive or site URL.', 'nucleo'), $key);
            }
        }

        return null;
    }

    /**
     * Scrive solo le chiavi presenti; la stringa vuota toglie la voce. Chiamata solo dopo check().
     * @param array<string,mixed> $pages
     */
    public static function save(array $pages): void
    {
        $stored = self::refs();
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $pages)) {
                $stored[$key] = trim((string) $pages[$key]);
            }
        }
        update_option(self::OPTION, array_filter($stored, static fn (string $ref): bool => $ref !== ''), false);
    }
}
