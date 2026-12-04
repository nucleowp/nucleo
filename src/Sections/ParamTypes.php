<?php

declare(strict_types=1);

namespace Nucleo\Sections;

defined('ABSPATH') || exit;

/** Tipi dei parametri di sezione (@types): nome del parametro e valore ammesso per ciascun tipo. */
final class ParamTypes
{
    /** @var list<string> */
    public const TYPES = ['text', 'html', 'link', 'color', 'boolean', 'image', 'list'];

    /** Tipi dei campi di un parametro list di oggetti (dichiarazione "fields"). */
    /** @var list<string> */
    public const FIELD_TYPES = ['text', 'html', 'link', 'color', 'boolean', 'image'];

    /** Numero massimo di voci di un parametro list. */
    public const MAX_LIST = 30;

    public static function known(mixed $type): bool
    {
        return is_string($type) && in_array($type, self::TYPES, true);
    }

    public static function validName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,31}\z/', $name) === 1;
    }

    /** Dichiarazione "fields" di un list: oggetto nome → tipo, con nomi validi e tipi in FIELD_TYPES. */
    public static function validFields(mixed $fields): bool
    {
        if (!is_array($fields)) {
            return false;
        }
        foreach ($fields as $name => $type) {
            if (!is_string($name) || !self::validName($name) || !in_array($type, self::FIELD_TYPES, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Il valore è ammesso per il tipo (il tipo deve essere noto, vedi known()).
     * Per un list, $fields sono i campi degli oggetti; null vuol dire campi liberi.
     *
     * @param array<string,string>|null $fields
     */
    public static function matches(string $type, mixed $value, ?array $fields = null): bool
    {
        return match ($type) {
            'text', 'html', 'link' => is_string($value),
            'color' => is_string($value) && str_starts_with($value, '$color.'),
            'boolean' => is_bool($value),
            'image' => self::isImage($value),
            'list' => is_array($value)
                && array_values($value) === $value
                && count($value) <= self::MAX_LIST
                && self::itemsMatch($value, $fields),
            default => false,
        };
    }

    private static function isImage(mixed $value): bool
    {
        return is_array($value)
            && is_string($value['src'] ?? null)
            && (!array_key_exists('alt', $value) || is_string($value['alt']));
    }

    /**
     * Voci di una lista: tutte stringhe, oppure tutti oggetti. Ogni campo di un oggetto è ammesso se ha il tipo dichiarato;
     * senza dichiarazione un campo è testo, booleano o immagine. Un campo non dichiarato è errore.
     *
     * @param list<mixed> $items
     * @param array<string,string>|null $fields
     */
    private static function itemsMatch(array $items, ?array $fields): bool
    {
        if (count(array_filter($items, 'is_string')) === count($items)) {
            return true;
        }
        foreach ($items as $item) {
            if (!is_array($item)) {
                return false;
            }
            foreach ($item as $name => $value) {
                if (!is_string($name)) {
                    return false;
                }
                if ($fields === null) {
                    if (!is_string($value) && !is_bool($value) && !self::isImage($value)) {
                        return false;
                    }
                    continue;
                }
                if (!array_key_exists($name, $fields) || !self::matches($fields[$name], $value)) {
                    return false;
                }
            }
        }

        return true;
    }
}
