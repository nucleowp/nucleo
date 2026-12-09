<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

use Nucleo\Expr\ExprException;
use Nucleo\Expr\Parse\Codec;
use Nucleo\Expr\Parse\Parser;
use Nucleo\Expr\Wp\Destination;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Expr\Wp\RuntimeContext;
use Nucleo\Expr\Wp\ScopeContext;
use Nucleo\Schema\ValidationError;

/**
 * Condizione `when` di un campo del modulo come espressione (when.expr) o come forma vecchia (FieldCondition).
 * Una condizione che legge solo i valori del modulo e le variabili si valuta anche nel browser (client);
 * le altre si valutano sul server con la pagina.
 */
final class FormExpr
{
    /** Radici lette dal modulo: si valutano anche nel browser. */
    private const CLIENT_ROOTS = ['form', 'var'];

    /** Lunghezza massima di un valore del modulo letto da una condizione, se il campo non ne dichiara una. */
    private const MAX_TEXTAREA = 2000;
    private const MAX_DEFAULT = 200;

    /** Operatori e funzioni che il browser sa valutare (vedi clientNode). */
    private const CLIENT_BINARY = ['==', '!=', 'in', 'not in', 'and', 'or'];

    private const CLIENT_CALLS = ['filled', 'empty'];
    private const CLIENT_FILTERS = ['lower', 'upper'];

    /**
     * Scope del punto form: campi del modulo e variabili dichiarate dalle condizioni.
     *
     * @param list<mixed> $fields
     */
    public static function scope(array $fields): ScopeContext
    {
        $formFields = [];
        foreach ($fields as $field) {
            if (is_array($field) && is_string($field['name'] ?? null) && is_string($field['type'] ?? null)) {
                $formFields[$field['name']] = $field['type'];
            }
        }

        return new ScopeContext(place: 'form', formFields: $formFields, vars: self::varNames($fields));
    }

    /**
     * Nomi delle variabili lette dalle condizioni dei campi, senza duplicati.
     *
     * @param list<mixed> $fields
     * @return list<string>
     */
    public static function varNames(array $fields): array
    {
        $names = [];
        foreach ($fields as $field) {
            $when = is_array($field) ? ($field['when'] ?? null) : null;
            if (!is_array($when)) {
                continue;
            }
            if (is_string($when['field'] ?? null) && str_starts_with($when['field'], 'var:')) {
                $names[] = substr($when['field'], 4);
            }
            if (is_string($when['expr'] ?? null)) {
                $ast = self::parse($when['expr']);
                foreach ($ast === null ? [] : self::nodes($ast) as $node) {
                    if (self::isMember($node, 'var')) {
                        $names[] = (string) $node['name'];
                    }
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Radici usate nell'albero, nell'ordine in cui compaiono.
     *
     * @param array<string,mixed> $ast
     * @return list<string>
     */
    public static function roots(array $ast): array
    {
        $names = [];
        foreach (self::nodes($ast) as $node) {
            if (($node['k'] ?? null) === 'root' && is_string($node['name'] ?? null)) {
                $names[] = $node['name'];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Span [inizio, fine] del primo nodo (in pre-ordine) che il browser non sa valutare; null se tutto è valutabile.
     *
     * @param array<string,mixed> $ast
     * @return array{0:int,1:int}|null
     */
    public static function clientViolation(array $ast): ?array
    {
        foreach (self::nodes($ast) as $node) {
            if (!self::clientNode($node)) {
                return [(int) $node['s'], (int) $node['e']];
            }
        }

        return null;
    }

    /**
     * Controlla la condizione di un campo prima del salvataggio. Si ferma al primo errore.
     *
     * @param list<mixed> $fields
     * @return list<ValidationError>
     */
    public static function validate(mixed $when, string $name, array $fields, string $path): array
    {
        if (!is_array($when)) {
            return [self::error('invalid_when', $path, __('The condition must be an object.', 'nucleo'), 'Write the condition as {"expr": "..."}.')];
        }
        if (array_diff(array_keys($when), ['expr']) !== []) {
            return [self::error(
                'expr_mixed_form',
                $path,
                __('A condition cannot mix the expr key with other keys.', 'nucleo'),
                'Keep only the "expr" key, or rewrite the condition as an expression.',
            )];
        }

        $source = $when['expr'] ?? null;
        if (!is_string($source) || trim($source) === '') {
            return [self::error(
                'invalid_when',
                "$path/expr",
                __('Write the condition as an expression string.', 'nucleo'),
                "Write an expression, for example form.contact == 'phone'.",
            )];
        }

        $errors = Expr::service()->check($source, self::scope($fields), Destination::for('form.when'), "$path/expr");
        if ($errors !== []) {
            return $errors;
        }
        $ast = self::parse($source);
        if ($ast === null) {
            return [self::error('invalid_when', "$path/expr", __('The expression cannot be parsed.', 'nucleo'), 'Check the syntax of the expression.')];
        }

        $roots = self::roots($ast);
        $inner = array_intersect($roots, self::CLIENT_ROOTS) !== [];
        $span = [0, strlen($source)];
        if ($inner && array_diff($roots, self::CLIENT_ROOTS) !== []) {
            return [self::error(
                'expr_form_mixed',
                "$path/expr",
                __('A condition cannot read form values together with page or site data.', 'nucleo'),
                'Use only form.* and var.* in this condition, or only page data.',
                $span,
            )];
        }
        if ($inner) {
            $violation = self::clientViolation($ast);
            if ($violation !== null) {
                return [self::error(
                    'expr_client_unsupported',
                    "$path/expr",
                    __('This condition reads form values in the browser, and it uses an operator or function the browser does not support.', 'nucleo'),
                    'Use only ==, !=, in, and, or, not, filled(), empty(), lower() or upper() on form values.',
                    $violation,
                )];
            }
        }
        foreach (self::nodes($ast) as $node) {
            if (self::formMember($node) === $name) {
                return [self::error(
                    'invalid_when',
                    "$path/expr",
                    __('A field cannot depend on its own value.', 'nucleo'),
                    'Refer to another field.',
                    [(int) $node['s'], (int) $node['e']],
                )];
            }
        }

        return [];
    }

    /**
     * Forma compilata della condizione, o null se non c'è una sorgente (ni expr, ni forma vecchia valida).
     * Se la compilazione fallisce o l'albero non è ammesso, ast è vuoto e client è false: la condizione non passa.
     *
     * @param list<mixed> $fields
     * @return array{expr:string,ast:array<string,mixed>,client:bool,max:array<string,int>}|null
     */
    public static function compile(mixed $when, string $name, array $fields): ?array
    {
        $source = self::source($when, $fields);
        if ($source === null) {
            return null;
        }

        // Una condizione legacy che non si compila resta sul percorso FieldCondition (null), non chiude la condizione.
        $fromExpr = is_array($when) && is_string($when['expr'] ?? null) && $when['expr'] !== '';

        try {
            /** @var array<string,mixed> $ast */
            $ast = Expr::service()->compile($source, self::scope($fields), Destination::for('form.when'))->ast;
        } catch (\Throwable) {
            return $fromExpr ? self::closed($source) : null;
        }

        $roots = self::roots($ast);
        $inner = array_intersect($roots, self::CLIENT_ROOTS) !== [];
        if ($inner && (array_diff($roots, self::CLIENT_ROOTS) !== [] || self::clientViolation($ast) !== null)) {
            return $fromExpr ? self::closed($source) : null;
        }

        return ['expr' => $source, 'ast' => $ast, 'client' => $inner, 'max' => self::maxima($ast, $fields)];
    }

    /**
     * La condizione salvata: la forma compilata (con max filtrato) o la forma vecchia normalizzata.
     *
     * @return array<string,mixed>|null
     */
    public static function normalize(mixed $when): ?array
    {
        if (!is_array($when)) {
            return null;
        }
        if (!self::isCompiled($when)) {
            return FieldCondition::normalize($when);
        }

        return [
            'expr' => is_string($when['expr'] ?? null) ? $when['expr'] : '',
            'ast' => is_array($when['ast']) ? $when['ast'] : [],
            'client' => ($when['client'] ?? false) === true,
            'max' => self::maxOf($when['max'] ?? null),
        ];
    }

    /**
     * Vero se la condizione è in forma compilata (ha la chiave ast).
     *
     * @param array<string,mixed> $when
     */
    public static function isCompiled(array $when): bool
    {
        return array_key_exists('ast', $when);
    }

    /**
     * Vero se il campo si mostra e si controlla nel browser sui soli valori del modulo, senza la pagina.
     *
     * @param array<string,mixed> $when
     */
    public static function onPage(array $when): bool
    {
        if (self::isCompiled($when)) {
            return ($when['client'] ?? false) !== true;
        }
        $legacy = FieldCondition::normalize($when);

        return $legacy !== null && FieldCondition::onPost($legacy);
    }

    /**
     * Dato da mandare al browser: la forma vecchia così com'è, ast e max per una condizione client, null per una di pagina.
     *
     * @param array<string,mixed> $when
     * @return array<string,mixed>|null
     */
    public static function attribute(array $when): ?array
    {
        if (!self::isCompiled($when)) {
            return self::onPage($when) ? null : $when;
        }
        $compiled = self::normalize($when);
        if ($compiled === null || $compiled['client'] !== true) {
            return null;
        }

        return ['ast' => $compiled['ast'], 'max' => $compiled['max']];
    }

    /**
     * Valori del modulo tagliati a max: solo i nomi in $max; stringhe, scalari e liste di scalari.
     *
     * @param array<string,mixed> $input
     * @param array<string,int> $max
     * @return array<string,mixed>
     */
    public static function values(array $input, array $max): array
    {
        $values = [];
        foreach ($max as $name => $limit) {
            if (!array_key_exists($name, $input)) {
                continue;
            }
            $value = $input[$name];
            if (is_scalar($value)) {
                $values[$name] = self::cut($value, $limit);
            } elseif (is_array($value) && array_is_list($value) && self::allScalar($value)) {
                $values[$name] = array_map(static fn (mixed $item): string => self::cut($item, $limit), $value);
            }
        }

        return $values;
    }

    /**
     * Esito della condizione per una richiesta. Per la forma vecchia vale FieldCondition::holds.
     *
     * @param array<string,mixed> $when
     * @param array<string,mixed> $input
     * @param array<string,mixed> $vars
     */
    public static function test(array $when, array $input, int $contextId, array $vars): bool
    {
        if (!self::isCompiled($when)) {
            $legacy = FieldCondition::normalize($when);

            return $legacy !== null && FieldCondition::holds($legacy, $input, $contextId);
        }
        $compiled = self::normalize($when);
        if ($compiled === null) {
            return false;
        }

        return Expr::service()->holds($compiled['ast'], new RuntimeContext(
            postId: $contextId > 0 ? $contextId : null,
            formValues: self::values($input, $compiled['max']),
            vars: self::varValues($vars),
        ));
    }

    /**
     * Variabili dall'input: le chiavi var:<nome> con valore scalare.
     *
     * @param array<string,mixed> $input
     * @return array<string,string>
     */
    public static function varsFromInput(array $input): array
    {
        $vars = [];
        foreach ($input as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'var:') && is_scalar($value)) {
                $vars[$key] = (string) $value;
            }
        }

        return $vars;
    }

    /**
     * Sorgente della condizione: l'espressione, o la forma vecchia tradotta.
     *
     * @param list<mixed> $fields
     */
    private static function source(mixed $when, array $fields): ?string
    {
        if (!is_array($when)) {
            return null;
        }
        if (is_string($when['expr'] ?? null) && $when['expr'] !== '') {
            return $when['expr'];
        }
        $normalized = FieldCondition::normalize($when);
        if ($normalized === null) {
            return null;
        }
        $translated = Expr::service()->translate('fieldCondition', $normalized, self::scope($fields));

        return $translated['kind'] === 'ok' ? $translated['expr'] : null;
    }

    /**
     * Forma compilata che non passa: nessun albero, non client.
     *
     * @return array{expr:string,ast:array<string,mixed>,client:bool,max:array<string,int>}
     */
    private static function closed(string $source): array
    {
        return ['expr' => $source, 'ast' => [], 'client' => false, 'max' => []];
    }

    /**
     * Lunghezza massima di ogni campo del modulo letto dalla condizione.
     *
     * @param array<string,mixed> $ast
     * @param list<mixed> $fields
     * @return array<string,int>
     */
    private static function maxima(array $ast, array $fields): array
    {
        $max = [];
        foreach (self::nodes($ast) as $node) {
            $field = self::formMember($node);
            if ($field !== null && !isset($max[$field])) {
                $max[$field] = self::maxLength($field, $fields);
            }
        }

        return $max;
    }

    /** @param array<mixed> $fields */
    private static function maxLength(string $name, array $fields): int
    {
        foreach ($fields as $field) {
            if (is_array($field) && ($field['name'] ?? null) === $name) {
                $length = $field['maxLength'] ?? null;
                if (is_int($length) && $length >= 1) {
                    return $length;
                }

                return ($field['type'] ?? null) === 'textarea' ? self::MAX_TEXTAREA : self::MAX_DEFAULT;
            }
        }

        return self::MAX_DEFAULT;
    }

    /**
     * @return array<string,int>
     */
    private static function maxOf(mixed $raw): array
    {
        $max = [];
        if (is_array($raw)) {
            foreach ($raw as $key => $value) {
                if (is_string($key) && is_int($value) && $value >= 1) {
                    $max[$key] = $value;
                }
            }
        }

        return $max;
    }

    /**
     * @param array<string,mixed> $vars
     * @return array<string,mixed>
     */
    private static function varValues(array $vars): array
    {
        $values = [];
        foreach ($vars as $key => $value) {
            if (is_scalar($value)) {
                $name = str_starts_with((string) $key, 'var:') ? substr((string) $key, 4) : (string) $key;
                $values[$name] = (string) $value;
            }
        }

        return $values;
    }

    /** @return array<string,mixed>|null */
    private static function parse(string $source): ?array
    {
        try {
            return Codec::toArray((new Parser())->parse($source));
        } catch (ExprException) {
            return null;
        }
    }

    /**
     * Tutti i nodi dell'albero in pre-ordine, radice compresa.
     *
     * @param array<string,mixed> $node
     * @return list<array<string,mixed>>
     */
    private static function nodes(array $node): array
    {
        $out = [$node];
        foreach (self::children($node) as $child) {
            $out = [...$out, ...self::nodes($child)];
        }

        return $out;
    }

    /**
     * Figli diretti di un nodo, nell'ordine delle chiavi.
     *
     * @param array<string,mixed> $node
     * @return list<array<string,mixed>>
     */
    private static function children(array $node): array
    {
        $out = [];
        foreach ($node as $key => $value) {
            if (!in_array($key, ['k', 's', 'e', 'v', 'name', 'op'], true)) {
                $out = [...$out, ...self::found($value)];
            }
        }

        return $out;
    }

    /**
     * Nodi dentro un valore: il valore stesso se è un nodo, altrimenti quelli delle sue voci.
     *
     * @return list<array<string,mixed>>
     */
    private static function found(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        if (isset($value['k'])) {
            return [$value];
        }
        $out = [];
        foreach ($value as $item) {
            $out = [...$out, ...self::found($item)];
        }

        return $out;
    }

    /** @param array<string,mixed> $node */
    private static function isMember(array $node, string $root): bool
    {
        return ($node['k'] ?? null) === 'member'
            && is_array($node['o'] ?? null)
            && ($node['o']['k'] ?? null) === 'root'
            && ($node['o']['name'] ?? null) === $root
            && is_string($node['name'] ?? null);
    }

    /**
     * Nome del campo se il nodo è form.<nome>, altrimenti null.
     *
     * @param array<string,mixed> $node
     */
    private static function formMember(array $node): ?string
    {
        return self::isMember($node, 'form') ? (string) $node['name'] : null;
    }

    /** @param array<string,mixed> $node */
    private static function clientNode(array $node): bool
    {
        return match ($node['k'] ?? null) {
            'lit', 'list', 'member' => true,
            'root' => in_array($node['name'] ?? null, self::CLIENT_ROOTS, true),
            'unary' => ($node['op'] ?? null) === 'not',
            'binary' => in_array($node['op'] ?? null, self::CLIENT_BINARY, true),
            'call' => in_array($node['name'] ?? null, self::CLIENT_CALLS, true),
            'filter' => in_array($node['name'] ?? null, self::CLIENT_FILTERS, true),
            default => false,
        };
    }

    /** Il valore scalare tagliato a limit caratteri (testo). */
    private static function cut(mixed $value, int $limit): string
    {
        return mb_substr((string) $value, 0, $limit);
    }

    /** @param list<mixed> $items */
    private static function allScalar(array $items): bool
    {
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Errore di validazione con il codice stabile e il suo span (vuoto se non c'è).
     *
     * @param array{0:int,1:int}|null $span
     */
    private static function error(string $code, string $path, string $message, string $fix, ?array $span = null): ValidationError
    {
        return new ValidationError($path, $message, null, [], $fix, $code, $span);
    }
}
