<?php

declare(strict_types=1);

namespace Nucleo\Content\Csv;

defined('ABSPATH') || exit;

/** Dialetto e I/O dei CSV (RFC 4180), solo stdlib. Funzioni pure: nessuna chiamata a WordPress. */
final class CsvCodec
{
    /** Caratteri che fanno iniziare una formula in un foglio di calcolo. */
    public const FORMULA_START = ['=', '+', '-', '@', "\t", "\r"];

    /** Rileva BOM UTF-8, codifica e delimitatore dai primi byte del file. */
    public static function detect(string $sample): CsvDialect
    {
        $bom = str_starts_with($sample, "\xEF\xBB\xBF");
        $body = $bom ? substr($sample, 3) : $sample;
        $encoding = preg_match('//u', $body) === 1 ? 'UTF-8' : 'Windows-1252';

        return new CsvDialect(self::sniffDelimiter($body), $encoding, $bom);
    }

    /**
     * Legge al massimo $limit record da $offset (byte). Offset 0 salta il BOM. Celle convertite in UTF-8 e
     * passate da restore(). Righe vuote saltate.
     *
     * @return array{rows:list<list<string>>, next:int, eof:bool}
     */
    public static function readRows(string $path, CsvDialect $dialect, int $offset, int $limit): array
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- lettura a flusso del file CSV: WP_Filesystem carica il file intero in memoria.
        $fp = is_file($path) ? fopen($path, 'rb') : false;
        if ($fp === false) {
            return ['rows' => [], 'next' => $offset, 'eof' => true];
        }

        $start = $offset;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- lettura a flusso del file CSV: WP_Filesystem carica il file intero in memoria.
        if ($offset === 0 && fread($fp, 3) === "\xEF\xBB\xBF") {
            $start = 3;
        }
        fseek($fp, $start);

        $rows = [];
        $next = $start;
        while (count($rows) < $limit) {
            $record = fgetcsv($fp, null, $dialect->delimiter, '"', '');
            if ($record === false) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- lettura a flusso del file CSV: WP_Filesystem carica il file intero in memoria.
                fclose($fp);
                return ['rows' => $rows, 'next' => $next, 'eof' => true];
            }
            $next = (int) ftell($fp);
            if (self::isBlank($record)) {
                continue;
            }
            $rows[] = array_map(
                static fn (?string $cell): string => self::decodeCell($cell, $dialect->encoding),
                $record,
            );
        }

        // Il chunk è pieno: eof vale solo se non resta alcun record non vuoto dopo $next.
        $eof = true;
        while (($record = fgetcsv($fp, null, $dialect->delimiter, '"', '')) !== false) {
            if (!self::isBlank($record)) {
                $eof = false;
                break;
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- lettura a flusso del file CSV: WP_Filesystem carica il file intero in memoria.
        fclose($fp);

        return ['rows' => $rows, 'next' => $next, 'eof' => $eof];
    }

    /**
     * Righe in testo CSV: CRLF, celle passate da neutralize(), BOM UTF-8 in testa se $bom.
     *
     * @param list<list<string|int|float|bool|null>> $rows
     */
    public static function serialize(array $rows, string $delimiter = ',', bool $bom = false): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- buffer in memoria (php://temp), non un file.
        $fp = fopen('php://temp', 'w+b');
        if ($fp === false) {
            throw new \RuntimeException('Could not open the CSV buffer.');
        }
        foreach ($rows as $row) {
            fputcsv($fp, array_map(static fn (string|int|float|bool|null $value): string => self::cellText($value), $row), $delimiter, '"', '', "\r\n");
        }
        rewind($fp);
        $text = (string) stream_get_contents($fp);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- buffer in memoria (php://temp), non un file.
        fclose($fp);

        return ($bom ? "\xEF\xBB\xBF" : '') . $text;
    }

    /** Antepone ' a una cella non numerica che inizia con un carattere di FORMULA_START. */
    public static function neutralize(string $cell): string
    {
        if ($cell === '' || is_numeric($cell)) {
            return $cell;
        }

        return preg_match('/\A\'*[=+\-@\t\r]/', $cell) === 1 ? "'" . $cell : $cell;
    }

    /** Toglie il ' iniziale se è seguito da un carattere di FORMULA_START (anche dopo altri ' di escape). */
    public static function restore(string $cell): string
    {
        return preg_match('/\A\'+[=+\-@\t\r]/', $cell) === 1 ? substr($cell, 1) : $cell;
    }

    /**
     * Delimitatore più frequente fuori dalle virgolette nel primo record non vuoto.
     * Pareggio o nessun delimitatore → ','.
     */
    private static function sniffDelimiter(string $body): string
    {
        $counts = array_fill_keys(CsvDialect::DELIMITERS, 0);
        $inQuotes = false;
        $hasContent = false;
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $c = $body[$i];
            if ($c === '"') {
                $inQuotes = !$inQuotes;
                $hasContent = true;
            } elseif (!$inQuotes && ($c === "\n" || $c === "\r")) {
                if ($hasContent) {
                    break;
                }
                $counts = array_fill_keys(CsvDialect::DELIMITERS, 0);
            } else {
                if (!$inQuotes && isset($counts[$c])) {
                    $counts[$c]++;
                }
                if (!in_array($c, [' ', "\t", "\r", "\n"], true)) {
                    $hasContent = true;
                }
            }
        }

        if (!$hasContent) {
            return ',';
        }
        $max = max($counts);
        if ($max === 0) {
            return ',';
        }
        $top = array_keys($counts, $max, true);

        return count($top) === 1 ? (string) $top[0] : ',';
    }

    /** Record vuoto come lo restituisce fgetcsv su una riga vuota. */
    /** @param array<int,string|null> $record */
    private static function isBlank(array $record): bool
    {
        return $record === [null] || $record === [''];
    }

    private static function decodeCell(?string $cell, string $encoding): string
    {
        $cell ??= '';
        // La detection guarda solo i primi 64 KB: una cella non UTF-8 è comunque Windows-1252.
        if ($encoding === 'Windows-1252' || !mb_check_encoding($cell, 'UTF-8')) {
            $cell = mb_convert_encoding($cell, 'UTF-8', 'Windows-1252');
        }

        return self::restore($cell);
    }

    private static function cellText(string|int|float|bool|null $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_string($value)) {
            return self::neutralize($value);
        }

        return (string) $value;
    }
}
