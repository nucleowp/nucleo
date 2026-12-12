<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

use Nucleo\Users\MailText;
use Nucleo\Users\PendingUsers;
use Nucleo\Users\Registration;
use Nucleo\Users\RolePolicy;
use Nucleo\Users\UserActivation;
use Nucleo\Users\UserFields;
use Nucleo\Users\UserPages;
use WP_Error;
use WP_User;

/** user.login, user.register, user.lostPassword, user.resetPassword (ADR-013). Esiti come UserActions::fail() / internal() / null. */
final class UserAuthActions
{
    /** Errori di wp_signon per credenziali sbagliate o mancanti (core e multisite). */
    private const CREDENTIAL_ERRORS = [
        'invalid_username', 'invalid_email', 'incorrect_password', 'empty_username', 'empty_password', 'spammer_account',
    ];

    /** Finestra dei tentativi di accesso per login (riusciti o no); il numero è la policy users.loginLimit. */
    public const LOGIN_WINDOW = 900;
    /** Finestra delle richieste di recupero per indirizzo o login; il numero è la policy users.lostPasswordLimit. */
    public const LOST_WINDOW = 900;
    /** Finestra delle registrazioni per IP; il numero è la policy users.registerLimit. */
    public const REGISTER_WINDOW = 3600;
    /** Intervallo minimo tra due link di attivazione per lo stesso account. */
    public const ACTIVATION_RESEND = 600;
    /** Lunghezza minima di una password scelta in un modulo, oltre a minLength del campo. */
    public const MIN_PASSWORD = 8;
    /** Codice dell'accesso rifiutato dalla condizione allow. */
    public const DENIED = 'nucleo_user_denied';

    /**
     * @param array<string,mixed> $action
     * @return array{detail:string, message:string, errors:array<string,string>}|null
     */
    public static function login(FormSubmission $submission, array $action): ?array
    {
        $labels = $submission->config->labels;
        $login = UserActions::value($submission, $action, 'login');
        // Il conteggio segue l'account: nome utente ed email dello stesso utente condividono il tetto.
        $account = get_user_by('login', $login);
        if (!$account instanceof WP_User && is_email($login)) {
            $account = get_user_by('email', $login);
        }
        $key = $account instanceof WP_User ? 'login|' . $account->ID : 'login|' . UserActions::identity($login);
        if (!UserActions::allow($key, \Nucleo\Policy\Policies::get('users.loginLimit'), self::LOGIN_WINDOW)) {
            return UserActions::fail($labels['rateLimit']);
        }

        // La rotta del modulo è REST: senza questo filtro wp_signon accetterebbe una password per applicazione
        // e ne farebbe una sessione con cookie, che wp-login.php rifiuta e che la revoca non chiude.
        $noAppPasswords = static fn (): bool => false;
        add_filter('application_password_is_api_request', $noAppPasswords, PHP_INT_MAX);
        // allow si valuta dopo la password e dopo l'attesa (PendingUsers, 99): prima del cookie, e chi non conosce
        // la password non ne vede l'esito.
        $guard = static fn (mixed $user): mixed => $user instanceof WP_User && !UserActions::allowed($submission, $action, $user)
            ? new WP_Error(self::DENIED, 'denied')
            : $user;
        add_filter('authenticate', $guard, 100);
        try {
            $user = wp_signon([
                'user_login' => $login,
                'user_password' => UserActions::secret($submission, $action, 'password'),
                'remember' => UserActions::value($submission, $action, 'remember') === '1',
            ], is_ssl());
        } finally {
            remove_filter('application_password_is_api_request', $noAppPasswords, PHP_INT_MAX);
            remove_filter('authenticate', $guard, 100);
        }
        if ($user instanceof WP_Error) {
            $code = $user->get_error_code();
            if ($code === PendingUsers::ERROR) {
                return UserActions::fail($labels['pending']);
            }
            if ($code === UserActivation::ERROR) {
                return UserActions::fail($labels['inactive']);
            }
            if ($code === self::DENIED) {
                return UserActions::fail($labels['denied']);
            }

            // Stesso messaggio per utente inesistente e password sbagliata. Un altro codice viene da un plugin di
            // sicurezza (2FA, blocco tentativi) che ferma l'accesso fuori da wp-login.php: lì il visitatore può entrare.
            return in_array($code, self::CREDENTIAL_ERRORS, true)
                ? UserActions::fail($labels['loginFailed'])
                : UserActions::fail($labels['loginBlocked']);
        }
        wp_set_current_user($user->ID);

        return null;
    }

    /**
     * @param array<string,mixed> $action
     * @return array{detail:string, message:string, errors:array<string,string>}|null
     */
    public static function register(FormSubmission $submission, array $action): ?array
    {
        $labels = $submission->config->labels;
        $messages = FormMessages::all();
        if (!Registration::open()) {
            return UserActions::fail($labels['registerClosed']);
        }
        if (!UserActions::allow('register|' . $submission->ip, \Nucleo\Policy\Policies::get('users.registerLimit'), self::REGISTER_WINDOW)) {
            return UserActions::fail($labels['rateLimit']);
        }

        $email = UserActions::value($submission, $action, 'email');
        if (!is_email($email)) {
            return UserActions::fail($messages['email'], [UserActions::fieldName($action, 'email') => $messages['email']]);
        }
        $role = self::role($submission, $action);
        if ($role === '') {
            return UserActions::internal('role not allowed');
        }
        // Con la password l'account nasce inattivo: il link della mail di attivazione prova la casella (ADR-014).
        // Senza, il link di WordPress per impostarla fa la stessa prova.
        $password = UserActions::secret($submission, $action, 'password');
        if ($password !== '' && mb_strlen($password) < self::MIN_PASSWORD) {
            return UserActions::fail($labels['error'], [UserActions::fieldName($action, 'password') => $messages['passwordShort']]);
        }
        // Solo pagine del sito: il link finisce nelle mail di attivazione e di approvazione.
        $loginUrl = is_string($action['loginUrl'] ?? null) ? wp_validate_redirect(FormRest::redirectUrl($action['loginUrl']) ?? '', '') : '';
        $existing = email_exists($email);
        if ($existing !== false) {
            // Risposta come a una riuscita: un account mai attivato riceve un nuovo link, gli altri l'avviso al titolare.
            if (UserActivation::isInactive((int) $existing)) {
                self::restartActivation($submission, (int) $existing);
            } else {
                self::notifyOwner($submission, (int) $existing, $email);
            }

            return null;
        }

        $login = self::freeLogin($email);
        $errors = new WP_Error();
        do_action('register_post', $login, $email, $errors);
        $errors = apply_filters('registration_errors', $errors, $login, $email);
        if ($errors instanceof WP_Error && $errors->has_errors()) {
            return UserActions::fail(wp_strip_all_tags($errors->get_error_message()));
        }

        $fixed = [];
        $meta = [];
        foreach (UserActions::filledFields($submission, $action) as $key => $value) {
            if (!UserFields::declarable($key)) {
                continue;
            }
            if (in_array($key, UserFields::FIXED, true)) {
                $fixed[$key] = UserFields::clean($key, $value);
            } else {
                $meta[$key] = $value;
            }
        }
        $name = trim(($fixed['first_name'] ?? '') . ' ' . ($fixed['last_name'] ?? ''));
        $approval = ($action['approval'] ?? false) === true;
        $userId = wp_insert_user(array_merge([
            'user_login' => $login,
            'user_email' => $email,
            'user_pass' => $password !== '' ? $password : wp_generate_password(24),
            'role' => $approval ? '' : $role,
            'display_name' => $name !== '' ? $name : $login,
        ], $fixed));
        if ($userId instanceof WP_Error) {
            return UserActions::internal($userId->get_error_message());
        }
        if ($approval) {
            update_user_meta($userId, PendingUsers::META, $role);
            // L'approvazione arriva dopo, fuori dal modulo: testi e pagina di accesso si salvano già risolti.
            update_user_meta($userId, PendingUsers::MAIL_META, [
                'subject' => $submission->fill($labels['approvedMailSubject']),
                'body' => $submission->fill($labels['approvedMailBody']),
                'loginUrl' => $loginUrl,
            ]);
        }
        if ($meta !== []) {
            self::writeMeta($userId, $meta);
        }
        if ($password !== '') {
            UserActions::allow('activation|' . $userId, 1, self::ACTIVATION_RESEND);
            UserActivation::start(
                $userId,
                $submission->fill($labels['activationMailSubject']),
                $submission->fill($labels['activationMailBody']),
                $loginUrl ?: (UserPages::url('login') ?? home_url('/')),
            );
            wp_new_user_notification($userId, null, 'admin');
        } else {
            wp_new_user_notification($userId, null, 'both');
        }

        return null;
    }

    /**
     * Sempre null: la risposta non dice se l'indirizzo esiste.
     * @param array<string,mixed> $action
     */
    public static function lostPassword(FormSubmission $submission, array $action): null
    {
        $login = UserActions::value($submission, $action, 'login');
        if ($login === '') {
            return null;
        }
        if (!UserActions::allow('lost|' . UserActions::identity($login), \Nucleo\Policy\Policies::get('users.lostPasswordLimit'), self::LOST_WINDOW)) {
            return null;
        }
        $user = get_user_by('email', $login) ?: get_user_by('login', $login);
        if ($user instanceof WP_User) {
            self::sendReset($submission, $user);
        }

        return null;
    }

    /**
     * Imposta la password con la chiave della mail di recupero (check_password_reset_key). Una chiave sbagliata o
     * scaduta dà resetInvalid. Chi riceve la mail ha provato la casella: un account inattivo si attiva.
     * @param array<string,mixed> $action
     * @return array{detail:string, message:string, errors:array<string,string>}|null
     */
    public static function resetPassword(FormSubmission $submission, array $action): ?array
    {
        $labels = $submission->config->labels;
        $messages = FormMessages::all();
        if (!UserActions::allow('reset|' . $submission->ip, \Nucleo\Policy\Policies::get('users.lostPasswordLimit'), self::LOST_WINDOW)) {
            return UserActions::fail($labels['rateLimit']);
        }

        $login = UserActions::value($submission, $action, 'login');
        $key = UserActions::value($submission, $action, 'key');
        $user = check_password_reset_key($key, $login);
        if ($user instanceof WP_Error) {
            return UserActions::fail($labels['resetInvalid']);
        }

        $password = UserActions::secret($submission, $action, 'password');
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            return UserActions::fail($labels['error'], [UserActions::fieldName($action, 'password') => $messages['passwordShort']]);
        }
        reset_password($user, $password);
        if (UserActivation::isInactive($user->ID)) {
            delete_user_meta($user->ID, UserActivation::META);
        }

        return null;
    }

    /**
     * Ruolo per user.register: action.role fisso, "field:<nome>" con il valore dentro action.roles, o default_role.
     * '' se il ruolo non è assegnabile (Nucleo\Users\RolePolicy).
     * @param array<string,mixed> $action
     */
    public static function role(FormSubmission $submission, array $action): string
    {
        $ref = $action['role'] ?? '';
        if ($ref === '') {
            return RolePolicy::defaultRole();
        }
        if (!is_string($ref)) {
            return '';
        }
        if (UserActions::fieldName($action, 'role') === '') {
            return RolePolicy::allowed($ref) ? $ref : '';
        }

        $chosen = UserActions::value($submission, $action, 'role');
        $roles = is_array($action['roles'] ?? null) ? $action['roles'] : [];
        $offered = in_array($chosen, array_filter($roles, 'is_string'), true);

        return $offered && RolePolicy::allowed($chosen) ? $chosen : '';
    }

    /**
     * Nuova registrazione sull'email di un account mai attivato. Nessuna password inviata vale: chiunque può inviarne
     * una, e il titolare attiverebbe quella di un altro. La password diventa casuale, il link di attivazione decade
     * e la casella riceve la mail di recupero del modulo per sceglierne una: decide solo chi la legge.
     * Un invio ogni ACTIVATION_RESEND secondi per account: dentro l'intervallo non cambia nulla.
     */
    private static function restartActivation(FormSubmission $submission, int $userId): void
    {
        if (!UserActions::allow('activation|' . $userId, 1, self::ACTIVATION_RESEND)) {
            return;
        }
        wp_set_password(wp_generate_password(24), $userId);
        delete_user_meta($userId, UserActivation::META);
        $user = get_userdata($userId);
        if ($user instanceof WP_User) {
            self::sendReset($submission, $user);
        }
    }

    /**
     * Mail di recupero password con i testi del modulo e il link alla pagina resetPassword (o a wp-login.php).
     * Senza chiave valida non invia nulla.
     */
    private static function sendReset(FormSubmission $submission, WP_User $user): void
    {
        $key = get_password_reset_key($user);
        if ($key instanceof WP_Error) {
            return;
        }
        $labels = $submission->config->labels;
        $link = UserPages::resetUrl($user->user_login, $key);
        $subject = MailText::render($submission->fill($labels['resetMailSubject']), $user->ID, ['link' => $link]);
        $body = MailText::render($submission->fill($labels['resetMailBody']), $user->ID, ['link' => $link]);
        DevMail::send($user->user_email, $subject, $body, ['Content-Type: text/plain; charset=UTF-8']);
    }

    /** Avviso al titolare di un indirizzo già registrato: accesso o recupero password, testi dal modulo. */
    private static function notifyOwner(FormSubmission $submission, int $userId, string $email): void
    {
        $labels = $submission->config->labels;
        $subject = MailText::render($submission->fill($labels['existingMailSubject']), $userId);
        $body = MailText::render($submission->fill($labels['existingMailBody']), $userId);
        DevMail::send($email, $subject, $body, ['Content-Type: text/plain; charset=UTF-8']);
    }

    /** Login dalla parte locale dell'email, con -2, -3… se occupato o non valido. */
    private static function freeLogin(string $email): string
    {
        $base = sanitize_user((string) strstr($email, '@', true), true);
        if ($base === '') {
            $base = 'user';
        }
        $illegal = array_map('strtolower', (array) apply_filters('illegal_user_logins', []));
        $login = $base;
        $n = 1;
        while (username_exists($login) || !validate_username($login) || in_array(strtolower($login), $illegal, true)) {
            $login = $base . '-' . (++$n);
        }

        return $login;
    }

    /**
     * Scrive i meta:<chiave> come l'utente nuovo, così edit_user_meta e auth_callback valgono per lui; poi ripristina
     * l'utente precedente.
     * @param array<string,string> $meta
     */
    private static function writeMeta(int $userId, array $meta): void
    {
        $previous = get_current_user_id();
        wp_set_current_user($userId);
        try {
            foreach ($meta as $key => $value) {
                if (UserFields::canWrite($key, $userId)) {
                    update_user_meta($userId, substr($key, 5), UserFields::clean($key, $value));
                }
            }
        } finally {
            wp_set_current_user($previous);
        }
    }
}
