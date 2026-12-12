<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

use Nucleo\Users\EmailChange;
use Nucleo\Users\UserFields;

/** user.update (ADR-013): profilo dell'utente collegato. Esiti come UserActions::fail() / internal() / null. */
final class UserProfileAction
{
    /** Finestra delle verifiche della password attuale per utente; il numero è la policy users.passwordCheckLimit. */
    public const CHECK_WINDOW = 900;

    /**
     * @param array<string,mixed> $action
     * @return array{detail:string, message:string, errors:array<string,string>}|null
     */
    public static function update(FormSubmission $submission, array $action): ?array
    {
        $user = wp_get_current_user();
        if ($user->ID === 0) {
            return UserActions::internal('login required');
        }
        $id = $user->ID;
        $labels = $submission->config->labels;
        $messages = FormMessages::all();

        // Anche all'invio, per un documento scritto senza la validazione: solo valori compilati dal visitatore.
        if (!UserActions::allowed($submission, $action, $user)) {
            return UserActions::fail($labels['denied']);
        }

        foreach (is_array($action['fields'] ?? null) ? $action['fields'] : [] as $template) {
            if (!UserActionRules::typedTemplate($template, $submission->config->fields)) {
                return UserActions::internal('value not typed by the visitor');
            }
        }
        $emailRef = UserActions::fieldName($action, 'email');
        if ($emailRef !== '' && !UserActionRules::typedByVisitor($emailRef, $submission->config->fields, UserActionRules::NOT_TYPED)) {
            return UserActions::internal('email not typed by the visitor');
        }

        // Tutte le chiavi si controllano prima di scrivere qualsiasi cosa.
        $fields = UserActions::filledFields($submission, $action);
        foreach (array_keys($fields) as $key) {
            if (!UserFields::canWrite($key, $id)) {
                return UserActions::internal('field not allowed: ' . $key);
            }
        }

        $emailField = UserActions::fieldName($action, 'email');
        $passwordField = UserActions::fieldName($action, 'password');
        $currentField = UserActions::fieldName($action, 'currentPassword');

        $email = UserActions::value($submission, $action, 'email');
        $newEmail = $emailField !== '' && strcasecmp($email, $user->user_email) !== 0 ? $email : '';
        $newPassword = UserActions::secret($submission, $action, 'password');

        // Email e password cambiano solo con la password attuale, verificata con un tetto di tentativi.
        if ($newEmail !== '' || $newPassword !== '') {
            if (!UserActions::allow('check|' . $id, \Nucleo\Policy\Policies::get('users.passwordCheckLimit'), self::CHECK_WINDOW)) {
                return UserActions::fail($labels['rateLimit']);
            }
            $current = UserActions::secret($submission, $action, 'currentPassword');
            if (!wp_check_password($current, $user->user_pass, $id)) {
                return UserActions::fail(
                    $labels['error'],
                    $currentField !== '' ? [$currentField => $messages['passwordWrong']] : [],
                );
            }
        }

        $errors = [];
        if ($newEmail !== '' && !is_email($newEmail)) {
            $errors[$emailField] = $messages['email'];
        }
        if ($newPassword !== '' && mb_strlen($newPassword) < UserAuthActions::MIN_PASSWORD) {
            $errors[$passwordField] = $messages['passwordShort'];
        }
        if ($errors !== []) {
            return UserActions::fail($labels['error'], $errors);
        }

        // Campi fissi e password. user_email non passa mai da qui: lo cambia la conferma di EmailChange.
        $data = ['ID' => $id];
        foreach ($fields as $key => $value) {
            if (in_array($key, UserFields::FIXED, true)) {
                $data[$key] = UserFields::clean($key, $value);
            }
        }
        if ($newPassword !== '') {
            $data['user_pass'] = $newPassword;
        }
        $updated = wp_update_user($data);
        if (is_wp_error($updated)) {
            return UserActions::internal($updated->get_error_message());
        }
        foreach ($fields as $key => $value) {
            if (str_starts_with($key, 'meta:')) {
                update_user_meta($id, substr($key, 5), UserFields::clean($key, $value));
            }
        }

        // Il cambio di password chiude le altre sessioni; quella di questa richiesta resta aperta.
        if ($newPassword !== '') {
            \WP_Session_Tokens::get_instance($id)->destroy_others(wp_get_session_token());
        }

        if ($newEmail !== '' && !email_exists($newEmail)) {
            if (!EmailChange::request($user, $newEmail)) {
                return UserActions::internal('email change mail failed');
            }
        }

        return null;
    }
}
