<?php

declare(strict_types=1);

namespace Nucleo\Policy;

defined('ABSPATH') || exit;

use WP_Error;

/**
 * Registro delle politiche del sito: valore di serie, minimo e tetto nel codice, valore del sito nell'opzione nucleo_policy.
 * Nessun hook, nessuna lettura sulle pagine pubbliche: si legge dove si leggeva la costante. Vedi docs/contracts/policy.md.
 */
final class Policies
{
    /** Opzione autoload: mappa chiave → intero, solo le chiavi impostate dal sito. */
    public const OPTION = 'nucleo_policy';

    /** @var array<string,PolicyKey>|null */
    private static ?array $configurable = null;

    /** @return array<string,PolicyKey> tutte le chiavi, configurabili e in sola lettura, nell'ordine del contratto */
    public static function all(): array
    {
        return self::configurable() + self::readonlyKeys();
    }

    /**
     * Chiave per nome. Le configurabili non caricano altre classi; quelle in sola lettura leggono le costanti di origine.
     * @throws \InvalidArgumentException chiave sconosciuta
     */
    private static function find(string $key): PolicyKey
    {
        return self::configurable()[$key] ?? self::readonlyKeys()[$key] ?? throw new \InvalidArgumentException('Unknown policy key: ' . preg_replace('/[^a-zA-Z.]/', '', $key)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- chiave ridotta a lettere e punti
    }

    /** @return array<string,PolicyKey> */
    private static function configurable(): array
    {
        return self::$configurable ??= self::index([
            new PolicyKey('otp.ttl', 15, 5, 30, 'minutes', 'preference', 'Minutes an emailed verification code of a native form stays valid.', null, 'default', 'nc/native-form settings.otp.ttl'),
            new PolicyKey('otp.attempts', 5, 1, 10, 'count', 'budget', 'Wrong attempts allowed on a verification code before it is discarded.'),
            new PolicyKey('otp.sendLimit', 3, 1, 10, 'count', 'budget', 'Verification codes sent to one address within the window, across all forms.', 900),
            new PolicyKey('otp.dailyLimit', 0, 0, 50, 'count', 'budget', 'Daily verification codes per address and form; 0 means unlimited.', 86400, 'default', 'nc/native-form settings.otpDailyLimit'),
            new PolicyKey('otp.resendAfter', 600, 0, 3600, 'seconds', 'preference', 'Longest wait in seconds a form can set in settings.resendAfter before a code can be sent again.', null, 'cap', 'nc/native-form settings.resendAfter'),
            new PolicyKey('forms.submitLimit', 5, 1, 30, 'count', 'budget', 'Form submissions allowed per visitor within the window.', 60),
            new PolicyKey('forms.verifyLimit', 10, 1, 30, 'count', 'budget', 'Verification requests allowed per visitor within the window.', 60),
            new PolicyKey('forms.maxFiles', 5, 1, 20, 'count', 'budget', 'Files a visitor can attach to one file field.'),
            new PolicyKey('forms.fileSize', 5, 1, 64, 'megabytes', 'preference', 'Largest file in megabytes a form file field accepts by default.', null, 'default', 'nc/native-form fields[].maxSize (file fields)'),
            new PolicyKey('users.loginLimit', 10, 3, 30, 'count', 'budget', 'Login attempts allowed per visitor within the window.', 900),
            new PolicyKey('users.lostPasswordLimit', 3, 1, 10, 'count', 'budget', 'Password reset requests allowed per visitor within the window.', 900),
            new PolicyKey('users.registerLimit', 5, 1, 20, 'count', 'budget', 'Registrations allowed per visitor within the window.', 3600),
            new PolicyKey('users.passwordCheckLimit', 10, 1, 30, 'count', 'budget', 'Checks of the current password allowed per user within the window (profile form).', 900),
            new PolicyKey('media.maxSize', 64, 10, 64, 'megabytes', 'budget', 'Largest file in megabytes media-upload and media-import accept, never above the WordPress upload limit.'),
            new PolicyKey('collection.perPage', 48, 1, 100, 'count', 'budget', 'Cards per page in a paginated collection.', null, 'cap', 'nc/collection settings.perPage'),
            new PolicyKey('collection.perPageAll', 200, 1, 500, 'count', 'budget', 'Cards per page in a collection without paging.', null, 'cap', 'nc/collection settings.perPage'),
            new PolicyKey('query.perPage', 24, 1, 100, 'count', 'budget', 'Items per page in a query block.', null, 'cap', 'nc/query settings.perPage'),
            new PolicyKey('sections.maxList', 30, 1, 100, 'count', 'budget', 'Items allowed in a list parameter of a section.'),
            new PolicyKey('catalog.namesBudget', 30000, 8000, 80000, 'characters', 'preference', 'Characters of a catalog-get response with names; blocks beyond it return in remaining.'),
            new PolicyKey('css.customWarn', 16384, 1024, 65536, 'bytes', 'budget', 'Bytes of style.custom on one page above which the quality engine warns.'),
            new PolicyKey('css.customBlock', 49152, 4096, 131072, 'bytes', 'budget', 'Bytes of style.custom on one page above which the quality engine gives an error.'),
            new PolicyKey('css.siteBudget', 40960, 4096, 262144, 'bytes', 'budget', 'Bytes of the published site stylesheet above which the quality engine warns.'),
            new PolicyKey('budget.css', 76800, 10240, 512000, 'bytes', 'budget', 'Bytes of CSS served by Nucleo on one page above which the quality engine warns.'),
            new PolicyKey('budget.js', 102400, 10240, 1048576, 'bytes', 'budget', 'Bytes of JavaScript served by Nucleo on one page, site scripts included, above which the quality engine warns.'),
            new PolicyKey('budget.dom', 1500, 200, 10000, 'count', 'budget', 'Estimated DOM nodes of one page above which the quality engine warns.'),
            new PolicyKey('expr.pageCost', 200, 50, 2000, 'cost', 'budget', 'Read cost of the expressions of one page above which the quality engine warns.'),
        ]);
    }

    /**
     * Confini di sicurezza: valore, minimo e tetto sono la costante di origine.
     * @return array<string,PolicyKey>
     */
    private static function readonlyKeys(): array
    {
        return self::index([
            new PolicyKey('expr.maxLength', \Nucleo\Expr\Limits::MAX_LENGTH, \Nucleo\Expr\Limits::MAX_LENGTH, \Nucleo\Expr\Limits::MAX_LENGTH, 'bytes', 'security', 'Longest expression accepted, in bytes.'),
            new PolicyKey('expr.maxNodes', \Nucleo\Expr\Limits::MAX_NODES, \Nucleo\Expr\Limits::MAX_NODES, \Nucleo\Expr\Limits::MAX_NODES, 'count', 'security', 'Most nodes an expression tree may contain.'),
            new PolicyKey('expr.maxDepth', \Nucleo\Expr\Limits::MAX_DEPTH, \Nucleo\Expr\Limits::MAX_DEPTH, \Nucleo\Expr\Limits::MAX_DEPTH, 'count', 'security', 'Deepest nesting an expression may reach.'),
            new PolicyKey('expr.maxHops', \Nucleo\Expr\Limits::MAX_HOPS, \Nucleo\Expr\Limits::MAX_HOPS, \Nucleo\Expr\Limits::MAX_HOPS, 'count', 'security', 'Relation hops an expression may follow.'),
            new PolicyKey('expr.maxSpread', \Nucleo\Expr\Limits::MAX_SPREAD, \Nucleo\Expr\Limits::MAX_SPREAD, \Nucleo\Expr\Limits::MAX_SPREAD, 'count', 'security', 'Items an expression may spread from one list.'),
            new PolicyKey('expr.maxReads', \Nucleo\Expr\Limits::MAX_READS, \Nucleo\Expr\Limits::MAX_READS, \Nucleo\Expr\Limits::MAX_READS, 'count', 'security', 'Field reads an expression may perform.'),
            new PolicyKey('query.extraJoins', \Nucleo\Runtime\Collection\ExprWhere::MAX_EXTRA_JOINS, \Nucleo\Runtime\Collection\ExprWhere::MAX_EXTRA_JOINS, \Nucleo\Runtime\Collection\ExprWhere::MAX_EXTRA_JOINS, 'count', 'security', 'Extra joins a query condition may add.'),
            new PolicyKey('css.customRules', \Nucleo\Css\CustomRules::MAX_RULES, \Nucleo\Css\CustomRules::MAX_RULES, \Nucleo\Css\CustomRules::MAX_RULES, 'count', 'security', 'Rules allowed in style.custom of one node.'),
            new PolicyKey('css.sheetFiles', \Nucleo\Css\Sheet\Limits::MAX_FILES, \Nucleo\Css\Sheet\Limits::MAX_FILES, \Nucleo\Css\Sheet\Limits::MAX_FILES, 'count', 'security', 'Files in styles/ of the site stylesheet.'),
            new PolicyKey('css.sheetFileBytes', \Nucleo\Css\Sheet\Limits::MAX_FILE_BYTES, \Nucleo\Css\Sheet\Limits::MAX_FILE_BYTES, \Nucleo\Css\Sheet\Limits::MAX_FILE_BYTES, 'bytes', 'security', 'Bytes allowed per stylesheet file.'),
            new PolicyKey('css.sheetTotalBytes', \Nucleo\Css\Sheet\Limits::MAX_TOTAL_BYTES, \Nucleo\Css\Sheet\Limits::MAX_TOTAL_BYTES, \Nucleo\Css\Sheet\Limits::MAX_TOTAL_BYTES, 'bytes', 'security', 'Bytes allowed across all stylesheet files.'),
            new PolicyKey('users.minPassword', \Nucleo\Forms\UserAuthActions::MIN_PASSWORD, \Nucleo\Forms\UserAuthActions::MIN_PASSWORD, \Nucleo\Forms\UserAuthActions::MIN_PASSWORD, 'characters', 'security', 'Shortest password a user may set.'),
        ]);
    }

    /**
     * @param list<PolicyKey> $keys
     * @return array<string,PolicyKey>
     */
    private static function index(array $keys): array
    {
        $map = [];
        foreach ($keys as $policy) {
            $map[$policy->key] = $policy;
        }

        return $map;
    }

    /** Valore corrente: quello del sito tra min e max, il valore di serie se assente, non intero, in sola lettura o senza WordPress. */
    public static function get(string $key): int
    {
        $stored = function_exists('get_option') ? get_option(self::OPTION, []) : [];

        return self::resolve($key, is_array($stored) ? $stored : []);
    }

    /**
     * Stessa regola di get() su una mappa data.
     * @param array<string,mixed> $stored
     * @throws \InvalidArgumentException chiave sconosciuta
     */
    public static function resolve(string $key, array $stored): int
    {
        $policy = self::find($key);

        $value = $stored[$key] ?? null;
        if ($policy->readonly() || !is_int($value)) {
            return $policy->default;
        }

        return max($policy->min, min($policy->max, $value));
    }

    /** Valore di un nodo (chiavi con node 'default'): intero tra min e max, altrimenti il valore del sito. */
    public static function clampNode(string $key, mixed $value): int
    {
        $policy = self::find($key);

        if (!is_int($value)) {
            return self::get($key);
        }

        return max($policy->min, min($policy->max, $value));
    }

    /** @return array<string,int> mappa salvata, ripulita: solo chiavi note, configurabili, con valore intero */
    public static function stored(): array
    {
        $raw = function_exists('get_option') ? get_option(self::OPTION, []) : [];
        if (!is_array($raw)) {
            return [];
        }

        $known = self::configurable();
        $clean = [];
        foreach ($raw as $key => $value) {
            if (!is_string($key) || !isset($known[$key]) || !is_int($value)) {
                continue;
            }
            $clean[$key] = $value;
        }

        return $clean;
    }

    /** Controlla l'intera mappa prima di scrivere; null se valida. Codici: invalid_input, policy_unknown, policy_readonly, policy_out_of_range. */
    public static function check(mixed $input): ?WP_Error
    {
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            return new WP_Error('invalid_input', __('The policy must be an object of whole numbers.', 'nucleo'));
        }

        $all = self::all();
        foreach ($input as $key => $value) {
            $name = (string) $key;
            if (!isset($all[$name])) {
                /* translators: %s: policy key. */
                return new WP_Error('policy_unknown', sprintf(__('Unknown policy key: %s.', 'nucleo'), $name));
            }

            $policy = $all[$name];
            if ($policy->readonly()) {
                /* translators: %s: policy key. */
                return new WP_Error('policy_readonly', sprintf(__('%s is a security limit and cannot be changed.', 'nucleo'), $name));
            }

            if (!is_int($value)) {
                /* translators: %s: policy key. */
                return new WP_Error('invalid_input', sprintf(__('%s must be a whole number.', 'nucleo'), $name));
            }

            if ($value < $policy->min || $value > $policy->max) {
                /* translators: 1: policy key, 2: requested value, 3: minimum allowed value, 4: maximum allowed value. */
                $message = sprintf(__('%1$s: %2$d is outside the allowed range %3$d–%4$d.', 'nucleo'), $name, $value, $policy->min, $policy->max);

                return new WP_Error('policy_out_of_range', $message);
            }
        }

        return null;
    }

    /**
     * Sostituisce l'intera mappa (chiave assente = valore di serie). Chiamata solo dopo check().
     * @param array<string,int> $input
     */
    public static function save(array $input): void
    {
        if ($input === []) {
            delete_option(self::OPTION);

            return;
        }

        update_option(self::OPTION, $input, true);
    }

    /**
     * Una voce per chiave, per site-describe.
     * @return list<array{key:string,value:int,default:int,min:int,max:int,unit:string,window:?int,class:string,readonly:bool,set:bool,node:?string,nodeSetting:?string,description:string}>
     */
    public static function describe(): array
    {
        $set = self::stored();

        $rows = [];
        foreach (self::all() as $policy) {
            $rows[] = [
                'key' => $policy->key,
                'value' => self::get($policy->key),
                'default' => $policy->default,
                'min' => $policy->min,
                'max' => $policy->max,
                'unit' => $policy->unit,
                'window' => $policy->window,
                'class' => $policy->class,
                'readonly' => $policy->readonly(),
                'set' => array_key_exists($policy->key, $set),
                'node' => $policy->node,
                'nodeSetting' => $policy->nodeSetting,
                'description' => $policy->description,
            ];
        }

        return $rows;
    }
}
