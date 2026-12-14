<?php

declare(strict_types=1);

namespace Nucleo\Content\Csv;

defined('ABSPATH') || exit;

/**
 * Conversione cella ↔ valore per tipo di colonna (CsvColumn::fieldType). Funzioni pure: nessuna chiamata a WordPress
 * tranne __(). I riferimenti (media:, <tipo>:<slug>, URL, termini) restano stringhe: li risolve chi importa.
 */
final class CsvCells
{
    /** Valore letto (ContentReader::item, colonne extra dell'export) → cella. */
    public static function export(CsvColumn $column, mixed $value, CsvCellOptions $options): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }
        if ($column->fieldType === 'repeater') {
            return (string) wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (is_array($value)) {
            return implode($options->separator, array_map('strval', $value));
        }

        return match ($column->fieldType) {
            'boolean' => $value ? '1' : '0',
            'number', 'integer' => str_replace('.', $options->decimal, (string) $value),
            // Forma salvata 'Y-m-d\TH:i' o 'Y-m-d\TH:i:s': nella cella si usa lo spazio.
            'datetime', 'postdate' => str_replace('T', ' ', (string) $value),
            default => (string) $value,
        };
    }

    /**
     * Cella non vuota → valore per ContentWriter::upsert. Con un errore restituisce null e riempie $error.
     *
     * @param array{code:string,message:string}|null $error
     * @param-out array{code:string,message:string}|null $error
     */
    public static function import(CsvColumn $column, string $cell, CsvCellOptions $options, ?array &$error = null): mixed
    {
        $cell = trim($cell);

        switch ($column->fieldType) {
            case 'integer':
                if (!ctype_digit($cell)) {
                    return self::fail($error, 'invalid_number', __('Invalid number.', 'nucleo'));
                }

                return (int) $cell;

            case 'number':
                if ($options->decimal === ',') {
                    $cell = str_replace(',', '.', $cell);
                }
                if (!is_numeric($cell)) {
                    return self::fail($error, 'invalid_number', __('Invalid number.', 'nucleo'));
                }

                return $cell + 0;

            case 'boolean':
                $lower = mb_strtolower($cell);
                if (in_array($lower, ['1', 'true', 'yes', "s\u{EC}", 'si', 'x'], true)) {
                    return true;
                }
                if (in_array($lower, ['0', 'false', 'no'], true)) {
                    return false;
                }

                return self::fail($error, 'invalid_boolean', __('Invalid boolean: use yes or no.', 'nucleo'));

            case 'date':
                $date = self::parseDate($cell, [$options->dateFormat, 'Y-m-d']);
                if ($date === null) {
                    return self::fail($error, 'invalid_date', __('Invalid date.', 'nucleo'));
                }

                return $date->format('Y-m-d');

            case 'datetime':
                $date = self::parseDate($cell, [$options->datetimeFormat, 'Y-m-d H:i', 'Y-m-d\TH:i']);
                if ($date === null) {
                    return self::fail($error, 'invalid_date', __('Invalid date.', 'nucleo'));
                }

                return $date->format('Y-m-d\TH:i');

            case 'time':
                $time = self::parseDate($cell, [$options->timeFormat, 'H:i']);
                if ($time === null) {
                    return self::fail($error, 'invalid_date', __('Invalid date.', 'nucleo'));
                }

                return $time->format('H:i');

            case 'postdate':
                $date = self::parseDate($cell, ['Y-m-d H:i:s', $options->datetimeFormat, 'Y-m-d\TH:i:s', $options->dateFormat]);
                if ($date === null) {
                    return self::fail($error, 'invalid_date', __('Invalid date.', 'nucleo'));
                }

                return $date->format('Y-m-d H:i:s');

            case 'status':
                if (in_array($cell, ['draft', 'publish', 'private', 'future', 'pending'], true)) {
                    return $cell;
                }

                return self::fail($error, 'invalid_status', __('Invalid status.', 'nucleo'));

            case 'select':
                $values = [];
                foreach (self::cellPieces($column, $cell, $options) as $piece) {
                    $value = self::selectValue($column, $piece);
                    if ($value === null) {
                        return self::fail($error, 'invalid_option', __('Invalid option.', 'nucleo'));
                    }
                    $values[] = $value;
                }

                return $column->multiple ? $values : $values[0];

            case 'relation':
                return self::references($column, $cell, $options, false, $error);

            case 'image':
            case 'file':
                return self::references($column, $cell, $options, true, $error);

            case 'taxonomy':
                return self::pieces($cell, $options->separator);

            case 'repeater':
                $data = json_decode($cell, true);
                if (!is_array($data) || !array_is_list($data)) {
                    return self::fail($error, 'invalid_json', __('Invalid JSON: expected a list of objects.', 'nucleo'));
                }
                foreach ($data as $item) {
                    if (!is_array($item)) {
                        return self::fail($error, 'invalid_json', __('Invalid JSON: expected a list of objects.', 'nucleo'));
                    }
                }

                return $data;

            default:
                // text, textarea, richtext, email, url, slug, parent e i tipi non elencati: la stringa.
                return $cell;
        }
    }

    /** Valore che svuota la colonna (regola empty 'clear'), o null se la colonna non si svuota (chiave omessa). */
    public static function clearValue(CsvColumn $column): mixed
    {
        if ($column->exportOnly || in_array($column->id, ['slug', 'title', 'status', 'date', 'id'], true)) {
            return null;
        }
        if (str_starts_with($column->id, 'field:')) {
            return '';
        }
        if (str_starts_with($column->id, 'tax:')) {
            return [];
        }
        if ($column->id === 'menuOrder') {
            return 0;
        }

        // excerpt, body, featuredImage, parent: stringa vuota (featuredImage e parent li converte chi importa).
        return '';
    }

    /** Vero per un URL http o https. */
    public static function isUrl(string $value): bool
    {
        return preg_match('~^https?://~i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Imposta l'errore e restituisce null.
     *
     * @param array{code:string,message:string}|null $error
     * @param-out array{code:string,message:string} $error
     */
    private static function fail(?array &$error, string $code, string $message): null
    {
        $error = ['code' => $code, 'message' => $message];

        return null;
    }

    /**
     * Pezzi di una cella: per le colonne multiple spezzata dal separatore (senza pezzi vuoti), altrimenti la cella intera.
     *
     * @return list<string>
     */
    private static function cellPieces(CsvColumn $column, string $cell, CsvCellOptions $options): array
    {
        return $column->multiple ? self::pieces($cell, $options->separator) : [$cell];
    }

    /**
     * Pezzi non vuoti di una cella spezzata dal separatore.
     *
     * @return list<string>
     */
    private static function pieces(string $cell, string $separator): array
    {
        $pieces = [];
        // Separatore vuoto: nessuno spezzamento (CsvCellOptions accetta solo separatori non vuoti, ma il tipo è string).
        $parts = $separator === '' ? [$cell] : explode($separator, $cell);
        foreach ($parts as $piece) {
            $piece = trim($piece);
            if ($piece !== '') {
                $pieces[] = $piece;
            }
        }

        return $pieces;
    }

    /** Valore dell'opzione per valore esatto, o per etichetta senza distinzione di maiuscole; null se nessuna. */
    private static function selectValue(CsvColumn $column, string $piece): ?string
    {
        $options = $column->field['options'] ?? [];
        foreach ($options as $option) {
            if ((string) $option['value'] === $piece) {
                return (string) $option['value'];
            }
        }
        foreach ($options as $option) {
            if (mb_strtolower((string) ($option['label'] ?? '')) === mb_strtolower($piece)) {
                return (string) $option['value'];
            }
        }

        return null;
    }

    /**
     * Riferimenti di relation (type:slug o id) e di image/file (media:<file>, URL o id).
     *
     * @param array{code:string,message:string}|null $error
     * @param-out array{code:string,message:string}|null $error
     */
    private static function references(CsvColumn $column, string $cell, CsvCellOptions $options, bool $media, ?array &$error): mixed
    {
        $refs = [];
        foreach (self::cellPieces($column, $cell, $options) as $piece) {
            if (ctype_digit($piece)) {
                $refs[] = (int) $piece;
            } elseif ($media ? (str_starts_with($piece, 'media:') || self::isUrl($piece)) : str_contains($piece, ':')) {
                $refs[] = $piece;
            } else {
                return self::fail($error, 'invalid_reference', __('Invalid reference.', 'nucleo'));
            }
        }

        return $column->multiple ? $refs : $refs[0];
    }

    /**
     * Primo formato che legge la cella in modo esatto (riformattato dà di nuovo la cella), o null.
     *
     * @param list<string> $formats
     */
    private static function parseDate(string $cell, array $formats): ?\DateTimeImmutable
    {
        foreach ($formats as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $cell);
            if ($date !== false && $date->format($format) === $cell) {
                return $date;
            }
        }

        return null;
    }
}
