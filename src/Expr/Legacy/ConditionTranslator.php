<?php

declare(strict_types=1);

namespace Nucleo\Expr\Legacy;

defined('ABSPATH') || exit;

use Nucleo\Expr\Type;
use Nucleo\Expr\TypeKind;

/** Condizioni vecchie (visibility.when, settings.where, when dei campi del modulo, orderby) → espressione. */
final class ConditionTranslator
{
    /** Sorgenti accettate da fieldCondition con il prefisso <sorgente>:. */
    private const FIELD_SOURCES = ['post', 'nucleo', 'acf', 'metabox', 'jetengine', 'term', 'author', 'woo', 'site', 'user'];

    /** Operatori di where con il loro simbolo di confronto. */
    private const COMPARE = ['eq' => '==', 'neq' => '!=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];

    /** Operatori di where ammessi. */
    private const WHERE_OPS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'in', 'not_in', 'filled', 'empty'];

    /** Ordinamenti di post che sono una colonna di item. */
    private const POST_COLUMNS = ['date', 'title', 'menu_order'];

    /** Ordinamenti validi che il linguaggio non esprime ancora (posts e terms). */
    private const ORDERBY_GAPS = ['name', 'slug', 'count'];

    /** @param array<mixed> $when lista di condizioni @throws Untranslatable */
    public static function when(array $when, Typing $t): string
    {
        if ($when === []) {
            throw Untranslatable::invalid('the condition list is empty');
        }
        if (array_key_exists('is', $when)) {
            throw Untranslatable::invalid('the visibility is one object, not a list of conditions');
        }

        $out = [];
        foreach ($when as $condition) {
            if (!is_array($condition)) {
                throw Untranslatable::invalid('a condition is not an object');
            }
            $out[] = self::condition($condition, $t);
        }

        return implode(' and ', $out);
    }

    /** @param array<mixed> $where @throws Untranslatable */
    public static function where(array $where, Typing $t): string
    {
        if ($where === []) {
            throw Untranslatable::invalid('the where list is empty');
        }

        $out = [];
        foreach ($where as $clause) {
            if (!is_array($clause)) {
                throw Untranslatable::invalid('a where clause is not an object');
            }
            $out[] = self::clause($clause, $t);
        }

        return implode(' and ', $out);
    }

    /** @param array<mixed> $when @throws Untranslatable */
    public static function fieldCondition(array $when, Typing $t): string
    {
        $is = $when['is'] ?? null;
        if (!is_string($is) || !in_array($is, ['filled', 'empty', 'equals', 'not_equals', 'in'], true)) {
            throw Untranslatable::invalid('the field condition has no known is');
        }
        $field = $when['field'] ?? null;
        if (!is_string($field) || $field === '') {
            throw Untranslatable::invalid('the field condition has no field');
        }

        $ref = self::formField($field);
        if ($is === 'filled' || $is === 'empty') {
            return "$is(" . self::presenceOf($ref) . ')';
        }

        $value = $when['value'] ?? null;
        if ($is === 'in') {
            if (!is_array($value)) {
                throw Untranslatable::invalid('the value of in is not a list');
            }
            // Il valore vuoto del modulo ('') si toglie dalla lista, come fa FieldCondition::holds.
            $values = array_values(array_filter($value, static fn (mixed $item): bool => $item !== ''));

            return $values === [] ? 'false' : self::comparison('in', $ref, $values, $t);
        }
        if (!is_scalar($value)) {
            throw Untranslatable::invalid('the value is not a scalar');
        }
        if ($value === '') {
            // Un valore vuoto del modulo: equals non vale mai, not_equals vale sempre.
            return $is === 'equals' ? 'false' : 'true';
        }

        return self::comparison($is, $ref, $value, $t);
    }

    /** Chiave dell'ordinamento di nc/query e nc/collection; la direzione resta fuori. @throws Untranslatable */
    public static function orderBy(string $orderby, Typing $t): string
    {
        if ($orderby === '') {
            throw Untranslatable::invalid('the orderby is empty');
        }
        if (in_array($orderby, self::POST_COLUMNS, true)) {
            return "item.$orderby";
        }
        if (in_array($orderby, self::ORDERBY_GAPS, true)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
            throw Untranslatable::gap("orderby '$orderby' is not expressed yet");
        }
        if (str_starts_with($orderby, 'field:')) {
            return FieldPath::member('item', substr($orderby, 6), true);
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
        throw Untranslatable::invalid("orderby '$orderby' is unknown");
    }

    /** @param array<mixed> $condition @throws Untranslatable */
    private static function condition(array $condition, Typing $t): string
    {
        $is = $condition['is'] ?? null;
        if (!is_string($is)) {
            throw Untranslatable::invalid('a condition has no is');
        }
        if ($is === 'logged_in') {
            return 'filled(user)';
        }
        if ($is === 'logged_out') {
            return 'empty(user)';
        }
        if (str_starts_with($is, 'role:')) {
            return self::role(substr($is, 5), true);
        }
        if (str_starts_with($is, 'not_role:')) {
            return self::role(substr($is, 9), false);
        }
        if ($is === 'filled' || $is === 'empty') {
            return self::presence($is, $condition);
        }
        if ($is === 'equals' || $is === 'not_equals' || $is === 'in') {
            return self::comparison($is, self::fieldRef($condition), $condition['value'] ?? null, $t);
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
        throw Untranslatable::invalid("condition '$is' is unknown");
    }

    /** Ruolo dell'utente: 'x' in user.roles, o 'x' not in user.roles. @throws Untranslatable */
    private static function role(string $role, bool $in): string
    {
        if ($role === '') {
            throw Untranslatable::invalid('the role is empty');
        }

        return Lit::string($role) . ($in ? ' in ' : ' not in ') . 'user.roles';
    }

    /**
     * filled e empty su un campo, o su parts: piena se una parte è piena, vuota se lo sono tutte.
     *
     * @param array<mixed> $condition
     * @throws Untranslatable
     */
    private static function presence(string $is, array $condition): string
    {
        if (!isset($condition['parts'])) {
            return "$is(" . self::presenceOf(self::fieldRef($condition)) . ')';
        }
        if (!is_array($condition['parts']) || $condition['parts'] === []) {
            throw Untranslatable::invalid('parts must be a list with at least one item');
        }

        $items = [];
        foreach ($condition['parts'] as $part) {
            if (!is_array($part)) {
                throw Untranslatable::invalid('a part is not an object');
            }
            $items[] = "$is(" . self::presenceOf(self::fieldRef($part)) . ')';
        }
        if (count($items) === 1) {
            return $items[0];
        }

        return '(' . implode($is === 'filled' ? ' or ' : ' and ', $items) . ')';
    }

    /**
     * equals, not_equals e in: il lato sinistro è il campo (con la data formattata se lo è), i valori sono letterali del
     * suo tipo.
     *
     * @param array<mixed>|mixed $value
     * @throws Untranslatable
     */
    private static function comparison(string $is, FieldRef $ref, mixed $value, Typing $t): string
    {
        [$left, $type] = $t->comparable($ref);
        if ($type?->isList()) {
            // Campo con più valori (select multiplo, caselle multiple): vale se almeno un valore salvato corrisponde.
            if ($is !== 'in') {
                return $t->literal($value, $type) . ($is === 'equals' ? ' in ' : ' not in ') . $left;
            }
            if (!is_array($value)) {
                throw Untranslatable::invalid('the value of in is not a list');
            }
            $tests = array_map(static fn (mixed $item): string => $t->literal($item, $type) . " in $left", array_values($value));
            if ($tests === []) {
                return 'false';
            }

            return count($tests) === 1 ? $tests[0] : '(' . implode(' or ', $tests) . ')';
        }
        if ($is === 'in') {
            if (!is_array($value)) {
                throw Untranslatable::invalid('the value of in is not a list');
            }

            return "$left in " . self::literals($value, $type, $t);
        }

        return $left . ($is === 'equals' ? ' == ' : ' != ') . $t->literal($value, $type);
    }

    /** @param array<mixed> $clause @throws Untranslatable */
    private static function clause(array $clause, Typing $t): string
    {
        $field = $clause['field'] ?? null;
        if (!is_string($field) || $field === '') {
            throw Untranslatable::invalid('the where clause has no field');
        }
        if (array_key_exists('is', $clause)) {
            if ($clause['is'] === 'current_user') {
                return self::currentUser($field, $t);
            }

            throw Untranslatable::invalid('the where filter is unknown');
        }
        if (str_starts_with($field, 'meta:')) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
            throw Untranslatable::gap("meta field '$field' is not expressed yet");
        }

        $op = $clause['op'] ?? null;
        if (!is_string($op) || !in_array($op, self::WHERE_OPS, true)) {
            throw Untranslatable::invalid('the where clause has no known op');
        }

        if (str_starts_with($field, 'tax:')) {
            $list = FieldPath::key('item.tax', substr($field, 4));
            if (!in_array($op, ['eq', 'neq', 'in', 'not_in'], true)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                throw Untranslatable::gap("op '$op' on a taxonomy is not expressed yet");
            }

            $value = $clause['value'] ?? null;
            if ($op === 'eq' || $op === 'neq') {
                return self::taxMembership($list, $op === 'eq', [$value], $t);
            }
            if (!is_array($value)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                throw Untranslatable::invalid("the value of '$op' is not a list");
            }

            return self::taxMembership($list, $op === 'in', $value, $t);
        }

        $expr = FieldPath::member('item', $field, true);
        if ($op === 'filled' || $op === 'empty') {
            return "$op($expr)";
        }

        $value = $clause['value'] ?? null;
        if ($op === 'in' || $op === 'not_in') {
            if (!is_array($value)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                throw Untranslatable::invalid("the value of '$op' is not a list");
            }
            [$left, $type] = $t->comparable(new FieldRef($expr));

            return $left . ($op === 'in' ? ' in ' : ' not in ') . self::literals($value, $type, $t);
        }
        if ($value === 'today' && self::isDate($t, $expr)) {
            return "$expr " . self::COMPARE[$op] . ' today';
        }
        if ($value === false && ($op === 'eq' || $op === 'neq') && $t->typeOf($expr)?->kind === TypeKind::Boolean) {
            // Un booleano vuoto non ha il campo: eq false include anche i contenuti senza il campo.
            return $expr . ($op === 'eq' ? ' != true' : ' == true');
        }

        [$left, $type] = $t->comparable(new FieldRef($expr));

        return $left . ' ' . self::COMPARE[$op] . ' ' . $t->literal($value, $type);
    }

    /**
     * Filtro current_user di where: il campo è l'utente corrente. Un campo lista contiene l'utente; uno singolo è uguale.
     *
     * @throws Untranslatable
     */
    private static function currentUser(string $field, Typing $t): string
    {
        if (str_starts_with($field, 'tax:')) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
            throw Untranslatable::gap("the current user filter on '$field' is not expressed yet");
        }
        if (str_starts_with($field, 'meta:')) {
            $key = substr($field, 5);
            if ($key === '') {
                throw Untranslatable::invalid('the meta key is empty');
            }

            return 'meta(item, ' . Lit::string($key) . ') == user.id';
        }

        $expr = FieldPath::member('item', $field, true);
        if ($t->typeOf($expr)?->isList()) {
            return "user.id in $expr";
        }

        return "$expr == user.id";
    }

    /**
     * Appartenenza a una tassonomia: un valore è 'x' in $list; più valori si uniscono con or (in) o and (not in).
     *
     * @param array<mixed> $values
     * @throws Untranslatable
     */
    private static function taxMembership(string $list, bool $in, array $values, Typing $t): string
    {
        $tests = [];
        foreach ($values as $value) {
            $tests[] = $t->literal($value, null) . ($in ? ' in ' : ' not in ') . $list;
        }
        if ($tests === []) {
            return $in ? 'false' : 'true';
        }
        if (count($tests) === 1) {
            return $tests[0];
        }

        return '(' . implode($in ? ' or ' : ' and ', $tests) . ')';
    }

    /**
     * Lista di letterali del tipo $type, come [a, b].
     *
     * @param array<mixed> $values
     * @throws Untranslatable
     */
    private static function literals(array $values, ?Type $type, Typing $t): string
    {
        $items = [];
        foreach ($values as $value) {
            $items[] = $t->literal($value, $type);
        }

        return '[' . implode(', ', $items) . ']';
    }

    /** Il campo item è una data o un'ora nello Scope: 'today' resta la parola chiave. */
    private static function isDate(Typing $t, string $expr): bool
    {
        $kind = $t->typeOf($expr)?->kind;

        return $kind === TypeKind::Date || $kind === TypeKind::DateTime;
    }

    /** Campo di fieldCondition: nome semplice (form.<nome>) o <sorgente>:<campo>. @throws Untranslatable */
    private static function formField(string $field): FieldRef
    {
        if (str_starts_with($field, 'var:')) {
            return new FieldRef(FieldPath::key('var', substr($field, 4)));
        }
        $colon = strpos($field, ':');
        if ($colon === false) {
            // Un nome che non è un identificatore (trattini, parole riservate) diventa form['nome'].
            return new FieldRef(FieldPath::key('form', $field));
        }

        $source = substr($field, 0, $colon);
        if (!in_array($source, self::FIELD_SOURCES, true)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
            throw Untranslatable::invalid("source '$source' is unknown");
        }

        return FieldPath::resolve($source, substr($field, $colon + 1));
    }

    /** @param array<mixed> $field {source, field, via?} @throws Untranslatable */
    private static function fieldRef(array $field): FieldRef
    {
        $source = $field['source'] ?? null;
        $name = $field['field'] ?? null;
        $via = $field['via'] ?? null;
        if (!is_string($source) || !is_string($name)) {
            throw Untranslatable::invalid('the condition has no source or field');
        }
        if ($via !== null && !is_string($via)) {
            throw Untranslatable::invalid('via is not a text');
        }
        if ($source === 'param') {
            throw Untranslatable::invalid('source param is not allowed in a visibility condition');
        }

        return FieldPath::resolve($source, $name, $via);
    }

    private static function presenceOf(FieldRef $ref): string
    {
        return $ref->list ?? $ref->expr;
    }
}
