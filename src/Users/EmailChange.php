<?php

declare(strict_types=1);

namespace Nucleo\Users;

defined('ABSPATH') || exit;

use Nucleo\Forms\DevMail;
use Nucleo\Forms\UserActions;
use Nucleo\Support\ClientIp;

/**
 * Cambio email con conferma dal nuovo indirizzo (ADR-013). Token casuale monouso, salvato in hash nel meta META,
 * valido TTL secondi. Il link porta a GET nucleo/v1/user/email?user=<id>&key=<token>.
 * La richiesta è legata alla password e all'email dell'account al momento della richiesta: un cambio di password
 * (anche da reset) o di email per qualsiasi via la annulla, senza hook sul front-end.
 */
final class EmailChange
{
    public const META = '_nucleo_new_email';
    public const TTL = DAY_IN_SECONDS;
    public const ROUTE = '/user/email';

    /** Registra la rotta REST di conferma (pubblica: la prova è il token). */
    public static function register(): void
    {
        register_rest_route('nucleo/v1', self::ROUTE, [
            'methods' => 'GET',
            'callback' => [self::class, 'handle'],
            // Pubblica di proposito: il token nel link è la prova, e vale una volta sola.
            'permission_callback' => '__return_true',
        ]);
    }

    /** Salva la richiesta e invia il link a $email. False se l'email non è valida, è già usata o l'invio fallisce. */
    public static function request(\WP_User $user, string $email): bool
    {
        if (!is_email($email) || email_exists($email)) {
            return false;
        }

        $token = wp_generate_password(32, false);
        update_user_meta($user->ID, self::META, [
            'email' => $email,
            'hash' => hash_hmac('sha256', $token, wp_salt('auth')),
            'account' => self::account($user),
            'expires' => time() + self::TTL,
        ]);

        $link = add_query_arg(
            ['user' => $user->ID, 'key' => $token],
            rest_url('nucleo/v1' . self::ROUTE),
        );
        $body = sprintf(
            /* translators: %s: site name. */
            __('Open this link to confirm the new email address of your account on %s:', 'nucleo'),
            get_bloginfo('name'),
        ) . "\n\n" . $link . "\n\n"
            . __('The link works once and expires in 24 hours. If you did not ask for this change, ignore this message.', 'nucleo');

        return DevMail::send($email, __('Confirm your new email address', 'nucleo'), $body, ['Content-Type: text/plain; charset=UTF-8']);
    }

    /** Applica il cambio se il token è giusto, non scaduto e l'email è ancora libera. Il token vale una volta. */
    public static function confirm(int $userId, string $key): bool
    {
        if (preg_match('/\A[A-Za-z0-9]{32}\z/', $key) !== 1) {
            return false;
        }
        $meta = get_user_meta($userId, self::META, true);
        if (
            !is_array($meta)
            || !is_string($meta['hash'] ?? null)
            || !hash_equals($meta['hash'], hash_hmac('sha256', $key, wp_salt('auth')))
        ) {
            return false;
        }

        $expires = (int) ($meta['expires'] ?? 0);
        // Già confermato: il link resta valido fino alla scadenza, senza cambiare nulla (gli scanner dei link lo aprono prima).
        if (!empty($meta['done'])) {
            return $expires >= time();
        }

        // Il token è monouso: anche se la verifica successiva fallisce, la richiesta si chiude.
        $email = is_string($meta['email'] ?? null) ? $meta['email'] : '';
        $user = get_userdata($userId);
        $account = is_string($meta['account'] ?? null) ? $meta['account'] : '';
        if (
            $expires < time() || !is_email($email) || email_exists($email)
            || !$user instanceof \WP_User || !hash_equals($account, self::account($user))
        ) {
            delete_user_meta($userId, self::META);

            return false;
        }

        // WordPress avvisa il vecchio indirizzo.
        if (is_wp_error(wp_update_user(['ID' => $userId, 'user_email' => $email]))) {
            delete_user_meta($userId, self::META);

            return false;
        }
        update_user_meta($userId, self::META, ['hash' => $meta['hash'], 'done' => true, 'expires' => $expires]);

        return true;
    }

    /** Impronta di password ed email correnti: cambia se l'una o l'altra cambia dopo la richiesta. */
    private static function account(\WP_User $user): string
    {
        return hash_hmac('sha256', $user->user_pass . '|' . strtolower($user->user_email), wp_salt('auth'));
    }

    /** GET della rotta: confirm(), poi redirect 303 alla home con nc_email=confirmed o nc_email=invalid. */
    public static function handle(\WP_REST_Request $request): \WP_REST_Response
    {
        $allowed = UserActions::allow('confirm|' . ClientIp::get(), 10, 60);
        $done = $allowed && self::confirm((int) $request->get_param('user'), (string) $request->get_param('key'));

        $response = new \WP_REST_Response(null, 303);
        $response->header('Location', add_query_arg('nc_email', $done ? 'confirmed' : 'invalid', home_url('/')));
        $response->header('Cache-Control', 'no-store');

        return $response;
    }
}
