<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

use Nucleo\Compiler\DocumentService;
use Nucleo\Expr\Wp\Destination;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Schema\ValidationError;
use Nucleo\Users\RolePolicy;
use Nucleo\Users\UserFields;

/** Controlli al salvataggio delle azioni user.* di nc/native-form (ADR-013), chiamati da NativeFormRenderer. */
final class UserActionRules
{
    /** Tipi che il visitatore non scrive: il valore lo decide la configurazione, o non è un testo. */
    public const NOT_TYPED = ['hidden', 'context', 'note', 'consent', 'password'];

    /**
     * Campo da cui user.update prende un valore del profilo: il template è un solo {field:x} o {field:x.value} e x
     * è compilato dal visitatore. Nome del campo, o '' se il valore lo sceglierebbe chi ha scritto il modulo.
     * @param array<mixed> $fields campi del modulo (impostazioni o FormConfig::$fields)
     */
    public static function typedField(mixed $template, array $fields): string
    {
        if (!is_string($template) || preg_match('/^\{field:([^{}.]+)(?:\.value)?\}$/', $template, $match) !== 1) {
            return '';
        }

        return self::typedByVisitor($match[1], $fields, self::NOT_TYPED) ? $match[1] : '';
    }

    /**
     * Valore di fields che user.update può scrivere: un solo {field:x} compilato dal visitatore o un valore derivato.
     * @param array<mixed> $fields
     */
    public static function typedTemplate(mixed $template, array $fields): bool
    {
        return self::typedField($template, $fields) !== '' || (is_array($template) && self::derivedProblem($template, $fields) === null);
    }

    /**
     * Valore derivato di fields ({"expr": "..."}): legge solo form.<campo> di campi compilati dal visitatore, e i suoi
     * testi fissi sono separatori (spazi e punteggiatura, al massimo 3 caratteri). Null se va bene, altrimenti il motivo.
     * @param array<mixed> $template
     * @param array<mixed> $fields
     */
    public static function derivedProblem(array $template, array $fields): ?string
    {
        $source = $template['expr'] ?? null;
        if (array_keys($template) !== ['expr'] || !is_string($source) || trim($source) === '') {
            return 'write the value as {"expr": "..."}';
        }
        try {
            $ast = Expr::service()->compile($source, FormExpr::scope(array_values($fields)), Destination::for('user.field'))->ast;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        $roots = 0;
        $read = 0;
        foreach (FormExpr::nodes($ast) as $node) {
            $kind = $node['k'] ?? null;
            $name = FormExpr::formMember($node);
            if ($kind === 'root') {
                ++$roots;
            } elseif ($name !== null) {
                if (!self::typedByVisitor($name, $fields, self::NOT_TYPED)) {
                    return "form.$name is not typed by the visitor";
                }
                ++$read;
            } elseif (
                $kind === 'lit' && (is_array($node['v'] ?? null)
                || (is_string($node['v'] ?? null) && preg_match('/^[\s\p{P}]{0,3}$/u', $node['v']) !== 1))
            ) {
                return 'fixed text can only be a separator, such as a space or a comma';
            }
        }

        return $roots === $read ? null : 'read only form.<field>';
    }

    /**
     * allow ({"expr": "..."}): condizione sull'utente dopo la password (user.login) o sull'utente collegato
     * (user.update). Le altre azioni non la ammettono.
     * @param array<string,mixed> $action
     * @param array<string,mixed> $settings
     */
    private static function allowRule(array $action, string $base, array $settings): ?ValidationError
    {
        if (!array_key_exists('allow', $action)) {
            return null;
        }
        $allow = $action['allow'];
        if (!in_array($action['type'] ?? null, ['user.login', 'user.update'], true)) {
            return self::error("$base/allow", __('allow is available only on user.login and user.update', 'nucleo'), $allow, __('remove allow', 'nucleo'), 'allow_not_supported');
        }
        $source = is_array($allow) ? ($allow['expr'] ?? null) : null;
        if (!is_array($allow) || array_keys($allow) !== ['expr'] || !is_string($source) || trim($source) === '') {
            return self::error("$base/allow", __('allow must be an expression object', 'nucleo'), $allow, 'write {"expr": "not (\'pending\' in user.roles)"}', 'invalid_allow');
        }
        $fields = is_array($settings['fields'] ?? null) ? array_values($settings['fields']) : [];

        return Expr::service()->check($source, FormExpr::scope($fields), Destination::for('form.when'), "$base/allow/expr")[0] ?? null;
    }

    /**
     * Il campo $name esiste, non è di un tipo in $deny e non ha un value fisso.
     * @param array<mixed> $fields
     * @param list<string> $deny
     */
    public static function typedByVisitor(string $name, array $fields, array $deny): bool
    {
        foreach ($fields as $field) {
            if (is_array($field) && ($field['name'] ?? null) === $name) {
                return !in_array($field['type'] ?? '', $deny, true) && (string) ($field['value'] ?? '') === '';
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $action azione user.*
     * @param string $base percorso dell'azione, es. /root/settings/actions/1
     * @param array<string,string> $types nome campo => tipo, dei campi del modulo
     * @param array<string,mixed> $settings impostazioni del modulo (audience, fields)
     * @return list<ValidationError>
     */
    public static function validate(array $action, string $base, array $types, array $settings): array
    {
        $allow = self::allowRule($action, $base, $settings);
        if ($allow !== null) {
            return [$allow];
        }

        return match ($action['type'] ?? null) {
            'user.login' => self::login($action, $base, $types),
            'user.lostPassword' => self::lostPassword($action, $base, $types),
            'user.resetPassword' => self::resetPassword($action, $base, $types),
            'user.register' => self::register($action, $base, $types, $settings),
            'user.update' => self::update($action, $base, $types, $settings),
            default => [],
        };
    }

    /**
     * @param array<string,mixed> $action
     * @param array<string,string> $types
     * @return list<ValidationError>
     */
    private static function login(array $action, string $base, array $types): array
    {
        return self::present([
            self::ref($action['login'] ?? null, "$base/login", $types, ['email', 'text']),
            self::ref($action['password'] ?? null, "$base/password", $types, ['password']),
            self::optional($action, 'remember', $base, $types, ['checkbox']),
        ]);
    }

    /**
     * @param array<string,mixed> $action
     * @param array<string,string> $types
     * @return list<ValidationError>
     */
    private static function lostPassword(array $action, string $base, array $types): array
    {
        return self::present([
            self::ref($action['login'] ?? null, "$base/login", $types, ['email', 'text']),
        ]);
    }

    /**
     * Il modulo di reset riceve key e login dall'URL (prefill param.*), quindi accetta campi hidden.
     * @param array<string,mixed> $action
     * @param array<string,string> $types
     * @return list<ValidationError>
     */
    private static function resetPassword(array $action, string $base, array $types): array
    {
        return self::present([
            self::ref($action['key'] ?? null, "$base/key", $types, ['hidden', 'text']),
            self::ref($action['login'] ?? null, "$base/login", $types, ['hidden', 'text']),
            self::ref($action['password'] ?? null, "$base/password", $types, ['password']),
        ]);
    }

    /**
     * @param array<string,mixed> $action
     * @param array<string,string> $types
     * @param array<string,mixed> $settings
     * @return list<ValidationError>
     */
    private static function register(array $action, string $base, array $types, array $settings): array
    {
        return [
            ...self::present([
                self::ref($action['email'] ?? null, "$base/email", $types, ['email']),
                // Con la password l'account nasce inattivo fino al link della mail (ADR-014).
                self::optional($action, 'password', $base, $types, ['password']),
                array_key_exists('loginUrl', $action) && (!is_string($action['loginUrl']) || trim($action['loginUrl']) === '') ? self::error(
                    "$base/loginUrl",
                    __('loginUrl must be a link: home, page:<slug> or a URL', 'nucleo'),
                    $action['loginUrl'],
                    __('use page:<slug> of the login page, or remove loginUrl', 'nucleo'),
                    'invalid_login_url',
                ) : null,
                self::role($action, $base, $types, $settings),
                self::approval($action, $base),
                self::promotion($action, $base),
            ]),
            ...self::undeclared($action, $base),
            ...self::derivedValues($action, $base, $settings),
        ];
    }

    /**
     * user.register: i valori derivati seguono la regola di user.update; gli altri template restano liberi.
     * @param array<string,mixed> $action
     * @param array<string,mixed> $settings
     * @return list<ValidationError>
     */
    private static function derivedValues(array $action, string $base, array $settings): array
    {
        $fields = is_array($settings['fields'] ?? null) ? $settings['fields'] : [];
        $errors = [];
        foreach (is_array($action['fields'] ?? null) ? $action['fields'] : [] as $key => $template) {
            $problem = is_array($template) ? self::derivedProblem($template, $fields) : null;
            if ($problem !== null) {
                $errors[] = self::error("$base/fields/$key", __('derived value not allowed', 'nucleo'), $template, $problem, 'value_not_typed');
            }
        }

        return $errors;
    }

    /**
     * @param array<string,mixed> $action
     * @param array<string,string> $types
     * @param array<string,mixed> $settings
     * @return list<ValidationError>
     */
    private static function update(array $action, string $base, array $types, array $settings): array
    {
        $audience = null;
        if (($settings['audience'] ?? null) !== 'loggedIn') {
            $audience = self::error(
                "$base/type",
                __('user.update needs the loggedIn audience', 'nucleo'),
                $settings['audience'] ?? null,
                __('set the audience of the form to loggedIn', 'nucleo'),
                'audience_required',
            );
        }

        $changes = ($action['email'] ?? null) !== null || ($action['password'] ?? null) !== null;
        $current = null;
        if (($action['currentPassword'] ?? null) !== null) {
            $current = self::ref($action['currentPassword'], "$base/currentPassword", $types, ['password']);
        } elseif ($changes) {
            $current = self::error(
                "$base/currentPassword",
                __('changing email or password needs the current password', 'nucleo'),
                null,
                __('add a password field as currentPassword', 'nucleo'),
                'current_password_required',
            );
        }

        return [
            ...self::present([
                $audience,
                self::optional($action, 'email', $base, $types, ['email']),
                self::optional($action, 'password', $base, $types, ['password']),
                $current,
            ]),
            ...self::undeclared($action, $base),
            ...self::typedValues($action, $base, $settings),
        ];
    }

    /**
     * user.update scrive sul profilo di chi invia: ogni valore deve venire da un campo che il visitatore compila.
     * Un testo fisso, un campo hidden o un value dell'autore finirebbero nel profilo di un altro utente.
     * @param array<string,mixed> $action
     * @param array<string,mixed> $settings
     * @return list<ValidationError>
     */
    private static function typedValues(array $action, string $base, array $settings): array
    {
        $fields = is_array($settings['fields'] ?? null) ? $settings['fields'] : [];
        $errors = [];
        foreach (is_array($action['fields'] ?? null) ? $action['fields'] : [] as $key => $template) {
            if (!self::typedTemplate($template, $fields)) {
                $problem = is_array($template) ? self::derivedProblem($template, $fields) : null;
                $errors[] = self::error(
                    "$base/fields/$key",
                    __('user.update writes only values typed by the visitor', 'nucleo'),
                    $template,
                    $problem ?? __('use {field:<name>} of a text, email, url, tel, number, date or choice field with no value, or {"expr": "..."} on such fields', 'nucleo'),
                    'value_not_typed',
                );
            }
        }
        $email = $action['email'] ?? null;
        if (is_string($email) && str_starts_with($email, 'field:') && !self::typedByVisitor(substr($email, 6), $fields, self::NOT_TYPED)) {
            $errors[] = self::error(
                "$base/email",
                __('user.update writes only values typed by the visitor', 'nucleo'),
                $email,
                __('use an email field with no value', 'nucleo'),
                'value_not_typed',
            );
        }

        return $errors;
    }

    /**
     * Riferimento "field:<nome>" a un campo di un tipo in $allowed; unknown_field se manca o non esiste nel modulo.
     * @param array<string,string> $types
     * @param list<string> $allowed
     */
    private static function ref(mixed $value, string $path, array $types, array $allowed): ?ValidationError
    {
        $name = is_string($value) && str_starts_with($value, 'field:') ? substr($value, 6) : '';
        if ($name === '' || !isset($types[$name])) {
            return new ValidationError(
                $path,
                __('field not declared in the form', 'nucleo'),
                $value,
                [],
                __('use field:<name> with the name of a field of the form', 'nucleo'),
                'unknown_field',
            );
        }
        if (!in_array($types[$name], $allowed, true)) {
            return new ValidationError(
                $path,
                __('field of a type not allowed for this action', 'nucleo'),
                $value,
                $allowed,
                __('use a field of one of the allowed types', 'nucleo'),
                'bad_field_type',
            );
        }

        return null;
    }

    /**
     * Come ref(), ma il riferimento è facoltativo: assente o null non dà errori.
     * @param array<string,mixed> $action
     * @param array<string,string> $types
     * @param list<string> $allowed
     */
    private static function optional(array $action, string $key, string $base, array $types, array $allowed): ?ValidationError
    {
        return ($action[$key] ?? null) === null ? null : self::ref($action[$key], "$base/$key", $types, $allowed);
    }

    /**
     * Ruolo della registrazione: default del sito, un ruolo fisso o un campo con l'elenco roles.
     * @param array<string,mixed> $action
     * @param array<string,string> $types
     * @param array<string,mixed> $settings
     */
    private static function role(array $action, string $base, array $types, array $settings): ?ValidationError
    {
        $path = "$base/role";
        $role = $action['role'] ?? null;
        if ($role === null || $role === '') {
            return RolePolicy::defaultRole() === ''
                ? self::error(
                    $path,
                    __('the site default role cannot be given to new users', 'nucleo'),
                    $role,
                    __('set a role in the action, with no capability beyond read and level_0', 'nucleo'),
                    'role_not_allowed',
                )
                : null;
        }
        if (is_string($role) && str_starts_with($role, 'field:')) {
            $ref = self::ref($role, $path, $types, ['select', 'radio']);
            if ($ref !== null) {
                return $ref;
            }

            return self::roleList($action['roles'] ?? null, $base, $settings, substr($role, 6));
        }
        if (!is_string($role) || !RolePolicy::allowed($role)) {
            return self::error(
                $path,
                __('role not allowed for registration', 'nucleo'),
                $role,
                __('use a role with no capability beyond read and level_0', 'nucleo'),
                'role_not_allowed',
            );
        }

        return null;
    }

    /**
     * Elenco roles di un campo di ruolo: non vuoto, di ruoli assegnabili, e con ogni opzione del campo dentro.
     * @param array<string,mixed> $settings
     */
    private static function roleList(mixed $roles, string $base, array $settings, string $field): ?ValidationError
    {
        $path = "$base/roles";
        $message = __('roles of the registration not allowed', 'nucleo');
        $fix = __('list every option of the field in roles, using only roles that can just read', 'nucleo');
        if (!is_array($roles) || $roles === [] || !array_is_list($roles)) {
            return self::error($path, $message, $roles, $fix, 'role_not_allowed');
        }
        foreach ($roles as $slug) {
            if (!is_string($slug) || !RolePolicy::allowed($slug)) {
                return self::error($path, $message, $slug, $fix, 'role_not_allowed');
            }
        }
        foreach (self::optionValues($settings, $field) as $value) {
            if (!in_array($value, $roles, true)) {
                return self::error($path, $message, $value, $fix, 'role_not_allowed');
            }
        }

        return null;
    }

    /**
     * Valori delle opzioni del campo $name nelle impostazioni del modulo; un'opzione senza valore dà null.
     * @param array<string,mixed> $settings
     * @return list<mixed>
     */
    private static function optionValues(array $settings, string $name): array
    {
        $values = [];
        $fields = is_array($settings['fields'] ?? null) ? $settings['fields'] : [];
        foreach ($fields as $field) {
            if (!is_array($field) || ($field['name'] ?? null) !== $name || !is_array($field['options'] ?? null)) {
                continue;
            }
            foreach ($field['options'] as $option) {
                $values[] = is_array($option) ? ($option['value'] ?? null) : null;
            }
        }

        return $values;
    }

    /**
     * Un ruolo diverso dal predefinito del sito, dato subito senza approvazione, è una promozione: chi salva deve
     * avere promote_users, come chi approva da wp-admin. Con approval:true decide chi approva. Come per i blocchi di codice libero,
     * una ricompilazione non ricontrolla e senza WordPress il controllo si salta.
     * @param array<string,mixed> $action
     */
    private static function promotion(array $action, string $base): ?ValidationError
    {
        if (
            ($action['approval'] ?? false) === true
            || !function_exists('current_user_can')
            || DocumentService::recompiling()
            || current_user_can('promote_users')
        ) {
            return null;
        }
        $role = $action['role'] ?? null;
        $roles = is_string($role) && str_starts_with($role, 'field:') ? ($action['roles'] ?? []) : [$role];
        $default = (string) get_option('default_role', 'subscriber');
        foreach (is_array($roles) ? $roles : [] as $slug) {
            if ($slug !== null && $slug !== '' && $slug !== $default) {
                return self::error(
                    "$base/role",
                    __('giving a role other than the site default without approval needs the promote_users capability', 'nucleo'),
                    $slug,
                    __('set approval to true, use the default role, or ask a user who can promote users', 'nucleo'),
                    'role_not_allowed',
                );
            }
        }

        return null;
    }

    /**
     * Approvazione: se presente, vero o falso.
     * @param array<string,mixed> $action
     */
    private static function approval(array $action, string $base): ?ValidationError
    {
        if (!array_key_exists('approval', $action) || is_bool($action['approval'])) {
            return null;
        }

        return self::error(
            "$base/approval",
            __('approval must be true or false', 'nucleo'),
            $action['approval'],
            __('use true or false', 'nucleo'),
            'bad_value',
        );
    }

    /**
     * Chiavi di action.fields da scrivere sull'utente: solo quelle che UserFields dichiara ammesse.
     * @param array<string,mixed> $action
     * @return list<ValidationError>
     */
    private static function undeclared(array $action, string $base): array
    {
        if (!is_array($action['fields'] ?? null)) {
            return [];
        }
        $errors = [];
        foreach (array_keys($action['fields']) as $key) {
            $name = (string) $key;
            if (!UserFields::declarable($name)) {
                $errors[] = self::error(
                    "$base/fields/$name",
                    __('field not allowed in a user action', 'nucleo'),
                    $name,
                    __('use first_name, last_name, display_name, description, user_url or meta:<key> registered with show_in_rest', 'nucleo'),
                    'user_field_not_allowed',
                );
            }
        }

        return $errors;
    }

    /**
     * @param array<int,?ValidationError> $errors
     * @return list<ValidationError>
     */
    private static function present(array $errors): array
    {
        return array_values(array_filter($errors));
    }

    private static function error(string $path, string $message, mixed $got, string $fix, string $code): ValidationError
    {
        return new ValidationError($path, $message, $got, [], $fix, $code);
    }
}
