<?php

declare(strict_types=1);

namespace Nucleo\Expr\Eval;

use DateTimeImmutable;
use DateTimeZone;
use Nucleo\Expr\DataReader;
use Nucleo\Expr\Day;
use Nucleo\Expr\Entity;
use Nucleo\Expr\Limits;
use Nucleo\Expr\Option;

defined('ABSPATH') || exit;

/**
 * Confronti tra valori a runtime (docs/contracts/expr.md, «Valori a runtime»).
 * Tipi non confrontabili: equals dà false, order dà null. Mai eccezioni.
 */
final class Compare
{
    /**
     * Formati accettati per le stringhe di data, senza il prefisso '!' (che azzera i campi non letti).
     * I formati con 'P' leggono l'offset ISO 8601; lo 'Z' finale è normalizzato in parseString.
     */
    private const DATE_FORMATS = ['Y-m-d', 'Y-m-d H:i', 'Y-m-d H:i:s', 'Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d\TH:iP', 'Y-m-d\TH:i:sP', 'Ymd'];

    /** Formati dei soli giorni: una stringa così vale un Day e confronta per giorno. */
    private const DAY_FORMATS = ['Y-m-d', 'Ymd'];

    /** Data da un valore: int è un timestamp, la stringa si legge nel fuso $tz e deve essere una data valida; un solo giorno è un Day. */
    public static function date(mixed $v, DateTimeZone $tz): ?DateTimeImmutable
    {
        if ($v instanceof DateTimeImmutable) {
            return $v;
        }
        if (is_int($v)) {
            return (new DateTimeImmutable('@' . $v))->setTimezone($tz);
        }
        if (!is_string($v)) {
            return null;
        }

        return self::parseString($v, self::DATE_FORMATS, $tz);
    }

    public static function equals(mixed $a, mixed $b, DataReader $r): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        if (!($a instanceof Option) && $b instanceof Option) {
            [$a, $b] = [$b, $a];
        }
        if ($a instanceof Option) {
            return self::optionEquals($a, $b, $r);
        }
        // Confronto numerico solo se almeno un lato è int o float: '0123' e '123' restano testi diversi.
        if (self::numericPair($a, $b)) {
            return $a == $b;
        }
        if (is_bool($a) && is_bool($b)) {
            return $a === $b;
        }
        if (is_bool($a) && self::isScalarValue($b)) {
            return $a === self::truthy($b);
        }
        if (is_bool($b) && self::isScalarValue($a)) {
            return $b === self::truthy($a);
        }
        if ($a instanceof DateTimeImmutable) {
            return self::dateEquals($a, $b);
        }
        if ($b instanceof DateTimeImmutable) {
            return self::dateEquals($b, $a);
        }
        if ($a instanceof Entity) {
            return self::entityEquals($a, $b, $r);
        }
        if ($b instanceof Entity) {
            return self::entityEquals($b, $a, $r);
        }
        if (is_string($a) && is_string($b)) {
            return $a === $b;
        }
        if (is_array($a) && is_array($b) && array_is_list($a) && array_is_list($b)) {
            return self::listEquals($a, $b, $r);
        }

        return false;
    }

    /** Ordine tra due valori: -1, 0, 1, o null se non sono confrontabili. */
    public static function order(mixed $a, mixed $b): ?int
    {
        if ($a instanceof Option) {
            $a = $a->value;
        }
        if ($b instanceof Option) {
            $b = $b->value;
        }
        if ($a === null || $b === null) {
            return null;
        }
        if ($a instanceof DateTimeImmutable || $b instanceof DateTimeImmutable) {
            return self::orderDates($a, $b);
        }
        if (self::numericPair($a, $b)) {
            return $a <=> $b;
        }
        if (is_string($a) && is_string($b)) {
            return strcmp($a, $b) <=> 0;
        }

        return null;
    }

    /**
     * Appartenenza per in. Uno scalare si cerca in tutta la lista. Le entità lette per testo
     * (entità contro scalare) sono al più MAX_SPREAD: le altre si saltano. Entità contro entità: kind e id.
     *
     * @param list<mixed> $list
     */
    public static function contains(mixed $needle, array $list, DataReader $r): bool
    {
        $spread = 0;
        foreach ($list as $item) {
            $read = $needle instanceof Entity ? is_string($item) : $item instanceof Entity;
            if ($read && ++$spread > Limits::MAX_SPREAD) {
                continue;
            }
            if (self::equals($needle, $item, $r)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Liste contro liste, elemento per elemento; al più MAX_SPREAD confronti tra un'entità e un testo.
     *
     * @param list<mixed> $a
     * @param list<mixed> $b
     */
    private static function listEquals(array $a, array $b, DataReader $r): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        $spread = 0;
        foreach ($a as $i => $item) {
            $other = $b[$i];
            if (($item instanceof Entity && is_string($other)) || ($other instanceof Entity && is_string($item))) {
                if (++$spread > Limits::MAX_SPREAD) {
                    return false;
                }
            }
            if (!self::equals($item, $other, $r)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Legge $v con il primo formato che lo riproduce esattamente; lo 'Z' finale vale come +00:00.
     * Un formato di soli giorni restituisce un Day.
     *
     * @param list<string> $formats
     */
    private static function parseString(string $v, array $formats, DateTimeZone $tz): ?DateTimeImmutable
    {
        $iso = preg_replace('/^(.+T\d{2}:\d{2}(?::\d{2})?)Z$/', '$1+00:00', $v) ?? $v;
        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $iso, $tz);
            // Il controllo sul formato scarta le date come 2026-02-30, che PHP fa scorrere.
            if ($date !== false && $date->format($format) === $iso) {
                $date = $date->setTimezone($tz);

                return in_array($format, self::DAY_FORMATS, true) ? Day::createFromInterface($date) : $date;
            }
        }

        return null;
    }

    private static function optionEquals(Option $o, mixed $other, DataReader $r): bool
    {
        if ($other instanceof Option) {
            return $o->value === $other->value;
        }
        if (self::equals($other, $o->value, $r)) {
            return true;
        }

        return is_scalar($other) && Stringify::text($other) === $o->label;
    }

    private static function entityEquals(Entity $e, mixed $other, DataReader $r): bool
    {
        if ($other instanceof Entity) {
            if ($e->kind !== $other->kind) {
                return false;
            }

            return $e->kind === 'row' ? $e->row === $other->row : $e->id === $other->id;
        }
        if (is_int($other)) {
            return in_array($e->kind, ['post', 'term', 'user', 'media'], true) && $e->id === $other;
        }
        if (is_string($other)) {
            if ($other === '') {
                return false;
            }
            if (Stringify::text($e, $r) === $other) {
                return true;
            }

            return in_array($e->kind, ['post', 'term', 'user'], true) && $r->field($e, 'slug') === $other;
        }

        return false;
    }

    /** Un lato è una data (DateTimeImmutable). Se uno dei due è un solo giorno (Day o stringa di giorno), confronta per giorno nel fuso $tz. */
    private static function dateEquals(DateTimeImmutable $d, mixed $other): bool
    {
        $tz = $d->getTimezone() ?: new DateTimeZone('UTC');
        $parsed = self::date($other, $tz);
        if ($parsed === null) {
            return false;
        }
        if (self::isDay($d, $tz) || self::isDay($other, $tz)) {
            return self::dayOf($d, $tz) === self::dayOf($parsed, $tz);
        }

        return $parsed->getTimestamp() === $d->getTimestamp();
    }

    private static function orderDates(mixed $a, mixed $b): ?int
    {
        $dt = $a instanceof DateTimeImmutable ? $a : $b;
        if (!$dt instanceof DateTimeImmutable) {
            return null;
        }
        $tz = $dt->getTimezone() ?: new DateTimeZone('UTC');
        $x = self::date($a, $tz);
        $y = self::date($b, $tz);
        if ($x === null || $y === null) {
            return null;
        }
        if (self::isDay($a, $tz) || self::isDay($b, $tz)) {
            return self::dayOf($x, $tz) <=> self::dayOf($y, $tz);
        }

        return $x->getTimestamp() <=> $y->getTimestamp();
    }

    /** Vale come giorno solo un Day o una stringa 'Y-m-d' o 'Ymd'; una data alle 00:00:00 non lo è. */
    private static function isDay(mixed $v, DateTimeZone $tz): bool
    {
        if ($v instanceof Day) {
            return true;
        }

        return is_string($v) && self::parseString($v, self::DAY_FORMATS, $tz) !== null;
    }

    /** Giorno Y-m-d nel fuso $tz. */
    private static function dayOf(DateTimeImmutable $d, DateTimeZone $tz): string
    {
        return $d->setTimezone($tz)->format('Y-m-d');
    }

    /** Confronto numerico: almeno un int o float, e l'altro lato numero o testo strettamente numerico. */
    private static function numericPair(mixed $a, mixed $b): bool
    {
        return self::isNumeric($a) && self::isNumeric($b) && (is_int($a) || is_float($a) || is_int($b) || is_float($b));
    }

    /** Numero, o testo numerico senza spazi: '1 ' e ' 1' non sono numeri. */
    private static function isNumeric(mixed $v): bool
    {
        return is_int($v) || is_float($v) || (is_string($v) && is_numeric($v) && preg_match('/\s/', $v) === 0);
    }

    private static function isScalarValue(mixed $v): bool
    {
        return is_string($v) || is_int($v) || is_float($v);
    }

    /** Verità di un testo o di un numero: '', '0' e 'false' sono falsi, zero è falso. */
    private static function truthy(string|int|float $v): bool
    {
        if (is_string($v)) {
            return !in_array($v, ['', '0', 'false'], true);
        }

        return $v != 0;
    }
}
