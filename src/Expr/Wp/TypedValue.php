<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp;

defined('ABSPATH') || exit;

use Nucleo\Expr\Day;
use Nucleo\Expr\Entity;
use Nucleo\Expr\Limits;
use Nucleo\Expr\Option;

/**
 * Valore grezzo di un campo del modello (meta salvata) → valore tipizzato del DataReader.
 * Funzione pura: le verifiche su WordPress arrivano come callable.
 */
final class TypedValue
{
    /** @var \WeakMap<Entity, array<string,mixed>>|null definizione del ripetitore di ogni riga creata da repeater(), per rowDef() */
    private static ?\WeakMap $rowDefs = null;

    /**
     * @param array<string,mixed>  $def        definizione del campo del modello (key, type, options, multiple, fields…)
     * @param callable(int): bool  $visiblePost contenuto pubblicato, senza password, di tipo ammesso
     * @param callable(int): bool  $mediaExists allegato esistente
     */
    public static function convert(array $def, mixed $raw, \DateTimeZone $tz, callable $visiblePost, callable $mediaExists): mixed
    {
        $type = (string) ($def['type'] ?? '');
        if ($type !== 'boolean' && ($raw === null || $raw === '' || $raw === [])) {
            return null;
        }

        return match ($type) {
            'number' => self::number($raw),
            'boolean' => self::boolean($raw),
            'date' => self::date($raw, $tz),
            'datetime' => self::datetime($raw, $tz),
            'select' => self::select($def, $raw),
            'image', 'file' => self::media($raw, $mediaExists),
            'relation' => self::relation($raw, $visiblePost),
            'repeater' => self::repeater($def, $raw),
            // text, textarea, email, time, url, richtext, unknown e ogni tipo non riconosciuto
            default => is_scalar($raw) ? (string) $raw : null,
        };
    }

    /**
     * Definizione del ripetitore da cui viene una riga creata da convert(); null per le altre entità.
     * @return array<string,mixed>|null
     */
    public static function rowDef(Entity $row): ?array
    {
        $map = self::rowDefs();

        return isset($map[$row]) ? $map[$row] : null;
    }

    /** @return \WeakMap<Entity, array<string,mixed>> */
    private static function rowDefs(): \WeakMap
    {
        return self::$rowDefs ??= new \WeakMap();
    }

    private static function number(mixed $raw): int|float|null
    {
        if (is_int($raw) || is_float($raw)) {
            return $raw;
        }
        if (!is_string($raw) || !is_numeric(trim($raw))) {
            return null;
        }
        $s = trim($raw);
        $int = filter_var($s, FILTER_VALIDATE_INT);

        return $int !== false ? $int : (float) $s;
    }

    private static function boolean(mixed $raw): bool
    {
        return $raw === true || $raw === 1 || $raw === '1' || $raw === 'true' || $raw === 'on';
    }

    private static function date(mixed $raw, \DateTimeZone $tz): ?Day
    {
        if (!is_string($raw) || preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T ].*)?$/s', $raw, $m) !== 1) {
            return null;
        }
        $day = Day::createFromFormat('!Y-m-d', $m[1], $tz);

        return $day !== false && $day->format('Y-m-d') === $m[1] ? $day : null;
    }

    private static function datetime(mixed $raw, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        if (!is_string($raw)) {
            return null;
        }
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/i';
        if (preg_match($pattern, $raw, $m) !== 1) {
            return null;
        }
        // Il costruttore fa scorrere le date impossibili (30 febbraio): le scarto prima
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) ($m[6] ?? 0) > 59) {
            return null;
        }
        try {
            return new \DateTimeImmutable($raw, $tz);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param array<string,mixed> $def
     * @return list<Option>|Option|null
     */
    private static function select(array $def, mixed $raw): Option|array|null
    {
        if (!empty($def['multiple'])) {
            $list = [];
            foreach (is_array($raw) ? $raw : [$raw] as $item) {
                if (is_scalar($item) && $item !== '') {
                    $list[] = self::option($def, (string) $item);
                }
            }

            return $list;
        }
        $item = is_array($raw) ? (array_values($raw)[0] ?? null) : $raw;

        return is_scalar($item) && $item !== '' ? self::option($def, (string) $item) : null;
    }

    /** @param array<string,mixed> $def */
    private static function option(array $def, string $value): Option
    {
        foreach (is_array($def['options'] ?? null) ? $def['options'] : [] as $opt) {
            if (is_array($opt) && isset($opt['value']) && (string) $opt['value'] === $value) {
                return new Option($value, isset($opt['label']) ? (string) $opt['label'] : $value);
            }
        }

        return new Option($value, $value);
    }

    private static function media(mixed $raw, callable $mediaExists): ?Entity
    {
        $id = self::id($raw);

        return $id !== null && $mediaExists($id) ? new Entity('media', $id) : null;
    }

    /** @return list<Entity> */
    private static function relation(mixed $raw, callable $visiblePost): array
    {
        $list = [];
        $seen = [];
        foreach (is_array($raw) ? $raw : [$raw] as $item) {
            $id = self::id($item);
            if ($id === null || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            if ($visiblePost($id)) {
                $list[] = new Entity('post', $id);
                if (count($list) >= Limits::MAX_SPREAD) {
                    break;
                }
            }
        }

        return $list;
    }

    /**
     * @param array<string,mixed> $def
     * @return list<Entity>
     */
    private static function repeater(array $def, mixed $raw): array
    {
        $map = self::rowDefs();
        $rows = [];
        foreach (is_array($raw) ? $raw : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $entity = new Entity('row', 0, $row);
            $map[$entity] = $def;
            $rows[] = $entity;
        }

        return $rows;
    }

    /** Intero positivo da un id grezzo (intero o stringa intera); null per il resto. */
    private static function id(mixed $raw): ?int
    {
        if (is_string($raw)) {
            $raw = trim($raw);
        }
        if (!is_int($raw) && !is_string($raw)) {
            return null;
        }
        $id = filter_var($raw, FILTER_VALIDATE_INT);

        return $id !== false && $id > 0 ? $id : null;
    }
}
