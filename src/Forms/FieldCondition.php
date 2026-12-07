<?php

declare(strict_types=1);

namespace Nucleo\Forms;

use Nucleo\Bindings\BindingResolver;

defined('ABSPATH') || exit;

/**
 * Condizione `when` di un campo del modulo: {"field": "<sorgente>:<campo>" | "<nome campo>", "is": ..., "value"?: ...}.
 * Con una sorgente dei bind (post:meta:ecm, nucleo:ecm, acf:ecm, user:role...) legge il dato del contenuto
 * della pagina (il contesto del modulo); altrimenti il valore inviato di un altro campo.
 * Un campo con la condizione falsa non si mostra, non è obbligatorio e non si invia.
 */
final class FieldCondition
{
    public const OPERATORS = ['filled', 'empty', 'equals', 'not_equals', 'in'];

    /** Sorgenti dei bind ammesse come prefisso: si risolvono sul contenuto della pagina con BindingResolver. */
    public const SOURCES = ['post', 'nucleo', 'acf', 'metabox', 'jetengine', 'term', 'author', 'woo', 'site', 'user'];
    /** Nome della variabile dopo il prefisso var: (valore dato dal server, per esempio dopo la verifica del codice). */
    private const VAR_RE = '/^[a-z][A-Za-z0-9_]{0,31}$/D';

    /**
     * Condizione normalizzata, o null se non valida.
     *
     * @return array{field:string,is:string,value:string|list<string>}|null
     */
    public static function normalize(mixed $when): ?array
    {
        if (!is_array($when) || !is_string($when['field'] ?? null) || !in_array($when['is'] ?? null, self::OPERATORS, true)) {
            return null;
        }
        $field = trim($when['field']);
        $valid = str_starts_with($field, 'var:')
            ? preg_match(self::VAR_RE, substr($field, 4)) === 1
            : !(str_contains($field, ':') && self::split($field) === null);
        if ($field === '' || !$valid) {
            return null;
        }
        $raw = $when['value'] ?? '';
        $value = is_array($raw)
            ? array_values(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $raw))
            : (is_scalar($raw) ? (string) $raw : '');

        return ['field' => $field, 'is' => $when['is'], 'value' => $value];
    }

    /**
     * Vero se la condizione legge un dato del contenuto della pagina (sorgente dei bind), non un altro campo.
     *
     * @param array{field:string,is:string,value:string|list<string>} $when
     */
    public static function onPost(array $when): bool
    {
        return self::split($when['field']) !== null;
    }

    /**
     * Vero se la condizione legge una variabile del server (var:<nome>), non un campo né un dato della pagina.
     *
     * @param array{field:string,is:string,value:string|list<string>} $when
     */
    public static function onVar(array $when): bool
    {
        return str_starts_with($when['field'], 'var:');
    }

    /** @return array{0:string,1:string}|null sorgente e campo, o null se il prefisso non è una sorgente ammessa */
    private static function split(string $field): ?array
    {
        $at = strpos($field, ':');
        if ($at === false) {
            return null;
        }
        $source = substr($field, 0, $at);
        $rest = substr($field, $at + 1);

        return in_array($source, self::SOURCES, true) && $rest !== '' ? [$source, $rest] : null;
    }

    /**
     * Esito della condizione. $values sono i valori inviati del modulo; $contextId il contenuto della pagina.
     *
     * @param array{field:string,is:string,value:string|list<string>} $when
     * @param array<string,mixed> $values
     */
    public static function holds(array $when, array $values, int $contextId): bool
    {
        $bind = self::split($when['field']);
        $actual = $bind !== null
            ? ($contextId > 0 || in_array($bind[0], ['site', 'user'], true) ? (string) BindingResolver::value($bind[0], $bind[1], $contextId) : '')
            : ($values[$when['field']] ?? '');
        // Un gruppo di checkbox invia una lista: vale se uno dei valori soddisfa la condizione.
        $list = is_array($actual) ? array_map('strval', $actual) : [(string) $actual];
        $list = array_values(array_filter($list, static fn (string $v): bool => trim($v) !== ''));
        $expected = is_array($when['value']) ? $when['value'] : [$when['value']];

        return match ($when['is']) {
            'filled' => $list !== [],
            'empty' => $list === [],
            'equals', 'in' => array_intersect($list, $expected) !== [],
            'not_equals' => array_intersect($list, $expected) === [],
            default => false,
        };
    }
}
