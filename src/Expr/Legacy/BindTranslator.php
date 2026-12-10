<?php

declare(strict_types=1);

namespace Nucleo\Expr\Legacy;

defined('ABSPATH') || exit;

use Nucleo\Expr\Type;
use Nucleo\Expr\TypeKind;

/** Bind vecchio (source, field, format, equals, map, case, template, parts, separator, via) → espressione. */
final class BindTranslator
{
    /** Separatore di parts quando il bind non ne scrive uno (come BindSlot). */
    private const SEPARATOR = ' · ';

    /** @param array<mixed> $bind @throws Untranslatable */
    public static function translate(array $bind, Typing $t): string
    {
        if (($bind['parts'] ?? null) !== null) {
            return self::parts($bind, $t);
        }

        return self::single($bind, $t);
    }

    /**
     * join([parte, parte], separatore): ogni parte è un bind senza parts; le altre chiavi del bind si ignorano.
     *
     * @param array<mixed> $bind
     * @throws Untranslatable
     */
    private static function parts(array $bind, Typing $t): string
    {
        $parts = $bind['parts'];
        if (!is_array($parts) || $parts === [] || !array_is_list($parts)) {
            throw Untranslatable::invalid('parts must be a list with at least one item');
        }
        $separator = $bind['separator'] ?? self::SEPARATOR;
        if (!is_string($separator)) {
            throw Untranslatable::invalid('separator is not a string');
        }

        $items = [];
        foreach ($parts as $part) {
            if (!is_array($part)) {
                throw Untranslatable::invalid('a part is not an array');
            }
            if (($part['parts'] ?? null) !== null) {
                throw Untranslatable::invalid('a part cannot have parts');
            }
            // Gli argomenti di un filtro sono avidi: senza parentesi la virgola della lista andrebbe al filtro.
            $item = self::single($part, $t);
            $items[] = str_contains($item, ' | ') ? "($item)" : $item;
        }

        return 'join([' . implode(', ', $items) . '], ' . Lit::string($separator) . ')';
    }

    /**
     * Un campo con la sua catena di trasformazioni: date, equals, map, case, template.
     * Un parametro (source param, come applyParamBind) ha solo equals e map: format, date, case e template si ignorano.
     *
     * @param array<mixed> $bind
     * @throws Untranslatable
     */
    private static function single(array $bind, Typing $t): string
    {
        $source = $bind['source'] ?? null;
        $field = $bind['field'] ?? null;
        if (!is_string($source) || !is_string($field)) {
            throw Untranslatable::invalid('source and field must be strings');
        }
        $via = $bind['via'] ?? null;
        if ($via !== null && !is_string($via)) {
            throw Untranslatable::invalid('via is not a string');
        }

        $ref = FieldPath::resolve($source, $field, $via);
        $expr = $ref->expr;
        $param = $source === 'param';

        // date: il format del bind sostituisce il filtro del campo (ref->date). Il parametro non ha data (ref->date è null).
        $format = $param ? null : ($bind['format'] ?? null);
        if ($format !== null && !is_string($format)) {
            throw Untranslatable::invalid('format is not a string');
        }

        // equals: il valore diventa un booleano. Con format il lato è il testo formattato, altrimenti il tipo del campo.
        if (array_key_exists('equals', $bind)) {
            $equals = $bind['equals'];
            if ($equals === null || !is_scalar($equals)) {
                throw Untranslatable::invalid('equals is not a scalar');
            }
            if ($format !== null) {
                $left = '(' . $expr . ' | date:' . Lit::string($format) . ')';
                $type = Type::of(TypeKind::Text);
            } else {
                [$left, $type] = $t->comparable($ref);
            }
            $expr = $left . ' == ' . $t->literal($equals, $type);
            if (($bind['map'] ?? null) === null) {
                return $expr;
            }
        } elseif ($format !== null) {
            $expr .= ' | date:' . Lit::string($format);
        } elseif ($ref->date === '') {
            $expr .= ' | date';
        } elseif ($ref->date !== null) {
            $expr .= ' | date:' . Lit::string($ref->date);
        }

        $map = $bind['map'] ?? null;
        if ($map !== null) {
            if (!is_array($map)) {
                throw Untranslatable::invalid('map is not an array');
            }
            $expr .= ' | map:' . Lit::map($map);
        }

        if ($param) {
            return $expr;
        }

        $case = $bind['case'] ?? null;
        if ($case !== null) {
            if (!in_array($case, ['lower', 'upper', 'capitalize'], true)) {
                throw Untranslatable::invalid('case is not lower, upper or capitalize');
            }
            $expr .= ' | ' . $case;
        }

        $template = $bind['template'] ?? null;
        if (is_string($template)) {
            // {value} in un parametro dell'URL: come nel percorso vecchio (BindTransform), il valore si codifica.
            $expr .= (\Nucleo\Expr\Eval\Builtins::queryTemplate($template) ? ' | urlencode' : '') . ' | template:' . Lit::string($template);
        } elseif (is_array($template)) {
            $expr .= self::plural($template, $expr, $t);
        } elseif ($template !== null) {
            throw Untranslatable::invalid('template is neither a string nor an array');
        }

        return $expr;
    }

    /**
     * Forme plurali: one (se manca, other), other obbligatorio, zero facoltativo. Solo su un numero: $chain ha tipo
     * Number o Any.
     *
     * @param array<mixed> $forms
     * @throws Untranslatable
     */
    private static function plural(array $forms, string $chain, Typing $t): string
    {
        $kind = $t->typeOf($chain)?->kind;
        if ($kind !== TypeKind::Number && $kind !== TypeKind::Any) {
            throw Untranslatable::gap('plural forms need a number');
        }

        $other = $forms['other'] ?? null;
        if (!is_string($other)) {
            throw Untranslatable::invalid('template has no text for other');
        }
        $one = $forms['one'] ?? $other;
        if (!is_string($one)) {
            throw Untranslatable::invalid('template one is not a string');
        }

        $out = ' | plural:' . Lit::string($one) . ',' . Lit::string($other);
        $zero = $forms['zero'] ?? null;
        if (is_string($zero)) {
            $out .= ',' . Lit::string($zero);
        }

        return $out;
    }
}
