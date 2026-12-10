<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

use Nucleo\Abilities\RateLimiter;
use Nucleo\Expr\Wp\Destination;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Expr\Wp\RuntimeContext;
use Nucleo\OAuth\CurrentToken;

/**
 * Azioni user.* di nc/native-form (ADR-013): smista a UserAuthActions e UserProfileAction e offre gli aiuti comuni.
 * Esito come le azioni component: null se riuscita, altrimenti {detail, message, errors}; message non vuoto o errors
 * non vuoti sono per il visitatore (422), altrimenti guasto interno (500 con l'etichetta di errore).
 */
final class UserActions
{
    public const TYPES = ['user.login', 'user.register', 'user.update', 'user.lostPassword', 'user.resetPassword'];

    /**
     * @param array<string,mixed> $action
     * @return array{detail:string, message:string, errors:array<string,string>}|null
     */
    public static function run(FormSubmission $submission, array $action): ?array
    {
        $type = (string) ($action['type'] ?? '');

        return match ($type) {
            'user.login' => UserAuthActions::login($submission, $action),
            'user.register' => UserAuthActions::register($submission, $action),
            'user.lostPassword' => UserAuthActions::lostPassword($submission, $action),
            'user.resetPassword' => UserAuthActions::resetPassword($submission, $action),
            'user.update' => UserProfileAction::update($submission, $action),
            default => self::internal('unknown action type'),
        };
    }

    /**
     * Anteprima: l'azione descritta, mai eseguita. Le password non compaiono.
     * @param array<string,mixed> $action
     * @return array<string,mixed>
     */
    public static function preview(FormSubmission $submission, array $action): array
    {
        $entry = ['type' => (string) ($action['type'] ?? ''), 'ran' => false];
        $fields = self::filledFields($submission, $action);
        if ($fields !== []) {
            $entry['fields'] = $fields;
        }
        if (($action['type'] ?? null) === 'user.register') {
            $entry['role'] = UserAuthActions::role($submission, $action);
            $entry['approval'] = ($action['approval'] ?? false) === true;
        }

        return $entry;
    }

    /**
     * Nome del campo di un riferimento "field:<nome>" in $action[$key]; '' se assente.
     * @param array<string,mixed> $action
     */
    public static function fieldName(array $action, string $key): string
    {
        $ref = $action[$key] ?? null;

        return is_string($ref) && str_starts_with($ref, 'field:') ? substr($ref, 6) : '';
    }

    /**
     * Valore (non password) del campo citato da $action[$key], rifilato; '' se assente.
     * @param array<string,mixed> $action
     */
    public static function value(FormSubmission $submission, array $action, string $key): string
    {
        $value = $submission->values[self::fieldName($action, $key)] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Password del campo citato da $action[$key], esatta; '' se assente.
     * @param array<string,mixed> $action
     */
    public static function secret(FormSubmission $submission, array $action, string $key): string
    {
        return $submission->secrets[self::fieldName($action, $key)] ?? '';
    }

    /**
     * action.fields: chiave utente => template passato da fill(). Solo chiavi testuali con template testuale.
     * @param array<string,mixed> $action
     * @return array<string,string>
     */
    public static function filledFields(FormSubmission $submission, array $action): array
    {
        $out = [];
        $fields = $action['fields'] ?? null;
        if (!is_array($fields)) {
            return $out;
        }
        foreach ($fields as $key => $template) {
            if (is_string($key) && is_string($template)) {
                $out[$key] = $submission->fill($template);
            } elseif (is_string($key) && is_array($template) && is_string($template['expr'] ?? null)) {
                $out[$key] = self::derived($submission, $template['expr']);
            }
        }

        return $out;
    }

    /** Valore derivato ({"expr"}) sui valori del modulo: testo, o '' se l'espressione non si valuta. */
    private static function derived(FormSubmission $submission, string $source): string
    {
        try {
            $ast = Expr::service()->compile($source, FormExpr::scope($submission->config->fields), Destination::for('user.field'))->ast;
            $value = Expr::service()->evaluate($ast, new RuntimeContext(formValues: $submission->values));
        } catch (\Throwable) {
            return '';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Esito della condizione allow per $user (ADR-013). Senza allow vale true; un'espressione che non si valuta
     * chiude l'accesso. Per leggere user.* l'utente diventa per un momento quello corrente.
     * @param array<string,mixed> $action
     */
    public static function allowed(FormSubmission $submission, array $action, \WP_User $user): bool
    {
        $allow = $action['allow'] ?? null;
        if ($allow === null) {
            return true;
        }
        $source = is_array($allow) ? ($allow['expr'] ?? null) : null;
        if (!is_string($source)) {
            return false;
        }
        $previous = get_current_user_id();
        $switch = $previous !== $user->ID;
        try {
            if ($switch) {
                wp_set_current_user($user->ID);
            }
            $ast = Expr::service()->compile($source, FormExpr::scope($submission->config->fields), Destination::for('form.when'))->ast;

            return Expr::service()->holds($ast, new RuntimeContext(formValues: $submission->values));
        } catch (\Throwable) {
            return false;
        } finally {
            if ($switch) {
                wp_set_current_user($previous);
            }
        }
    }

    /** Conta un tentativo per $key: false se il tetto è superato nella finestra. */
    public static function allow(string $key, int $limit, int $window): bool
    {
        return RateLimiter::hit('user|' . $key, $limit, $window);
    }

    /** Chiave di frequenza per un login o un'email: minuscole, senza spazi, in hash. */
    public static function identity(string $login): string
    {
        return md5(strtolower(trim($login)));
    }

    /**
     * Controllo di run() prima della prima azione di un modulo con un'azione user.*: niente cache della risposta;
     * accesso e registrazione solo dallo stesso sito (login CSRF). user.update usa il nonce wp_rest.
     * @param list<array<string,mixed>> $actions
     * @return array{detail:string, message:string, errors:array<string,string>}|null
     */
    public static function guard(array $actions): ?array
    {
        $types = array_map(static fn (array $action): string => (string) ($action['type'] ?? ''), $actions);
        if (array_intersect($types, self::TYPES) === []) {
            return null;
        }
        if (!headers_sent()) {
            // Risposta con dati dell'utente o cookie di sessione: mai in cache.
            nocache_headers();
        }
        // Un token OAuth di Nucleo autentica le rotte nucleo/v1, ma i suoi scope non coprono l'account WordPress.
        if (CurrentToken::scopes() !== null) {
            return self::internal('user actions need a WordPress session');
        }
        if (array_intersect($types, ['user.login', 'user.register']) !== [] && !self::sameOrigin()) {
            return self::internal('cross-site request');
        }

        return null;
    }

    /**
     * Richiesta dallo stesso sito: Sec-Fetch-Site assente, same-origin o none; Origin assente o con l'host del sito.
     * same-site è rifiutato: un sottodominio non deve poter far accedere un visitatore a un altro account.
     */
    public static function sameOrigin(): bool
    {
        $fetch = strtolower(sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''))));
        if ($fetch !== '' && !in_array($fetch, ['same-origin', 'none'], true)) {
            return false;
        }
        $origin = sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_ORIGIN'] ?? '')));
        if ($origin === '' || $origin === 'null') {
            return $origin === '';
        }

        return strtolower((string) wp_parse_url($origin, PHP_URL_HOST)) === strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
    }

    /**
     * Esito pubblico: messaggio per il visitatore ed eventuali errori per campo.
     * @param array<string,string> $errors
     * @return array{detail:string, message:string, errors:array<string,string>}
     */
    public static function fail(string $message, array $errors = [], string $detail = ''): array
    {
        return ['detail' => $detail !== '' ? $detail : $message, 'message' => $message, 'errors' => $errors];
    }

    /**
     * Guasto interno: il visitatore vede l'etichetta di errore del modulo.
     * @return array{detail:string, message:string, errors:array<string,string>}
     */
    public static function internal(string $detail): array
    {
        return ['detail' => $detail, 'message' => '', 'errors' => []];
    }
}
