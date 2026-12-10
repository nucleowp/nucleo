<?php

declare(strict_types=1);

namespace Nucleo\Users;

defined('ABSPATH') || exit;

use Nucleo\Forms\DevMail;
use Nucleo\Forms\UserActions;
use Nucleo\Support\ClientIp;

/**
 * Attivazione di un account registrato con password dal modulo (ADR-014). Finché il meta META esiste l'account
 * non entra: il filtro authenticate restituisce WP_Error(ERROR). Il link della mail porta a
 * GET nucleo/v1/user/activate?user=<id>&key=<token>: token monouso, salvato in hash, valido TTL secondi.
 */
final class UserActivation
{
    public const META = '_nucleo_activation';
    public const ERROR = 'nucleo_inactive';
    public const TTL = 2 * DAY_IN_SECONDS;
    public const ROUTE = '/user/activate';
    /** Attivazione già fatta: il link resta valido fino alla scadenza, per gli scanner che lo aprono prima. */
    private const DONE = '_nucleo_activation_done';

    /** Registra la rotta REST di attivazione (pubblica: la prova è il token). */
    public static function register(): void
    {
        register_rest_route('nucleo/v1', self::ROUTE, [
            'methods' => 'GET',
            'callback' => [self::class, 'handle'],
            // Pubblica di proposito: il token nel link è la prova, e vale una volta sola.
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Nuovo token per $userId (sostituisce quello precedente), salvato in hash con scadenza e $redirect; invia la mail.
     * $subject e $body sono testi semplici risolti con MailText; nel corpo {link} diventa il link di attivazione.
     * False se l'utente non esiste o l'invio fallisce.
     */
    public static function start(int $userId, string $subject, string $body, string $redirect): bool
    {
        $user = get_userdata($userId);
        if (!$user instanceof \WP_User) {
            return false;
        }

        $token = wp_generate_password(32, false);
        update_user_meta($userId, self::META, [
            'hash' => hash_hmac('sha256', $token, wp_salt('auth')),
            'expires' => time() + self::TTL,
            'redirect' => $redirect,
        ]);

        $link = add_query_arg(
            ['user' => $userId, 'key' => $token],
            rest_url('nucleo/v1' . self::ROUTE),
        );
        $message = MailText::render($body, $userId, ['link' => $link]);

        return DevMail::send($user->user_email, MailText::render($subject, $userId), $message, ['Content-Type: text/plain; charset=UTF-8']);
    }

    public static function isInactive(int $userId): bool
    {
        $meta = get_user_meta($userId, self::META, true);

        return is_array($meta) && isset($meta['hash']);
    }

    /** Attiva l'account se il token è giusto e non scaduto: toglie META. */
    public static function confirm(int $userId, string $key): bool
    {
        if (preg_match('/\A[A-Za-z0-9]{32}\z/', $key) !== 1) {
            return false;
        }
        $hash = hash_hmac('sha256', $key, wp_salt('auth'));

        $meta = get_user_meta($userId, self::META, true);
        if (is_array($meta) && is_string($meta['hash'] ?? null) && hash_equals($meta['hash'], $hash)) {
            $expires = (int) ($meta['expires'] ?? 0);
            // Scaduto: l'account resta inattivo, una nuova start() invia un nuovo link.
            if ($expires < time()) {
                return false;
            }

            delete_user_meta($userId, self::META);
            update_user_meta($userId, self::DONE, [
                'hash' => $hash,
                'expires' => $expires,
                'redirect' => is_string($meta['redirect'] ?? null) ? $meta['redirect'] : '',
            ]);

            return true;
        }

        // Link già usato: resta valido fino alla scadenza, senza cambiare nulla.
        $done = get_user_meta($userId, self::DONE, true);

        return is_array($done)
            && is_string($done['hash'] ?? null)
            && hash_equals($done['hash'], $hash)
            && (int) ($done['expires'] ?? 0) >= time();
    }

    /** Controllo per il filtro authenticate, chiamato da PendingUsers::authenticate: un WP_User inattivo diventa WP_Error(ERROR). */
    public static function authenticate(mixed $user): mixed
    {
        if ($user instanceof \WP_User && self::isInactive($user->ID)) {
            return new \WP_Error(self::ERROR, __('Activate your account from the link in the email we sent you.', 'nucleo'));
        }

        return $user;
    }

    /** GET della rotta: confirm(), poi redirect 303 al redirect salvato con nc_activation=done o nc_activation=invalid. */
    public static function handle(\WP_REST_Request $request): \WP_REST_Response
    {
        $allowed = UserActions::allow('activate|' . ClientIp::get(), 10, 60);
        $userId = (int) $request->get_param('user');
        $done = $allowed && self::confirm($userId, (string) $request->get_param('key'));

        $response = new \WP_REST_Response(null, 303);
        $response->header(
            'Location',
            add_query_arg('nc_activation', $done ? 'done' : 'invalid', self::target($userId)),
        );
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Pagina d'arrivo assoluta: il redirect salvato se valido, poi la pagina login di users.pages, poi la home.
     * Mai relativa: una Location relativa tornerebbe alla rotta REST.
     */
    private static function target(int $userId): string
    {
        $saved = self::redirectOf($userId);
        $saved = $saved === '' ? '' : wp_validate_redirect($saved, '');

        return $saved !== '' ? $saved : (UserPages::url('login') ?? home_url('/'));
    }

    /** Redirect salvato con la richiesta: dal meta in corso o, dopo l'attivazione, da quello chiuso. */
    private static function redirectOf(int $userId): string
    {
        foreach ([self::META, self::DONE] as $key) {
            $meta = get_user_meta($userId, $key, true);
            if (is_array($meta) && is_string($meta['redirect'] ?? null)) {
                return $meta['redirect'];
            }
        }

        return '';
    }
}
