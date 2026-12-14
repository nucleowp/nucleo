<?php

declare(strict_types=1);

namespace Nucleo\Cli;

defined('ABSPATH') || exit;

use Nucleo\Content\Csv\CsvAccess;
use Nucleo\Content\Csv\CsvCodec;
use Nucleo\Content\Csv\CsvColumns;
use Nucleo\Content\Csv\CsvExporter;
use Nucleo\Content\Csv\CsvImporter;
use Nucleo\Content\Csv\CsvJobs;
use WP_CLI;

/** Comandi WP-CLI: "nucleo csv export <tipo> [--file=<path>]", "nucleo csv import <file> [--type=<tipo>] [--map-file=<path>] [--dry-run]". */
final class CsvCommands
{
    /** Documenti per blocco nell'export: il massimo di CsvExporter::chunk (CsvExporter::MAX_LIMIT). */
    private const EXPORT_BLOCK = 500;

    /** Righe per blocco nell'import, come in CsvImporter::run. */
    private const IMPORT_BLOCK = 100;

    public static function register(): void
    {
        WP_CLI::add_command('nucleo csv export', [self::class, 'export']);
        WP_CLI::add_command('nucleo csv import', [self::class, 'import']);
    }

    /**
     * Esporta i documenti di un tipo in CSV, su STDOUT o nel file di --file.
     *
     * ## OPTIONS
     *
     * <type>
     * : Tipo di contenuto (es. corso).
     *
     * [--columns=<ids>]
     * : Id di colonna separati da virgola. Default: tutte le colonne del tipo.
     *
     * [--status=<statuses>]
     * : Stati separati da virgola. Default: tutti tranne cestino e bozze automatiche.
     *
     * [--from=<date>]
     * : Data minima Y-m-d, inclusa.
     *
     * [--to=<date>]
     * : Data massima Y-m-d, inclusa.
     *
     * [--delimiter=<char>]
     * : Delimitatore: "," ";" oppure "tab". Default: ",".
     *
     * [--header=<id|label>]
     * : Intestazione con gli id o con le etichette delle colonne. Default: label.
     *
     * [--bom]
     * : Scrive il BOM UTF-8 in testa al file.
     *
     * [--file=<path>]
     * : Scrive nel file invece che su STDOUT.
     *
     * ## EXAMPLES
     *
     *     wp nucleo csv export corso --user=admin --file=/tmp/corsi.csv
     *
     * @param list<string> $args
     * @param array<string,mixed> $assoc
     */
    public static function export(array $args, array $assoc): void
    {
        self::requireUser();
        $type = $args[0] ?? '';
        if ($type === '') {
            WP_CLI::error(__('Specify the content type.', 'nucleo'));
        }
        if (isset($assoc['file']) && !is_string($assoc['file'])) {
            WP_CLI::error(__('Option --file needs a value.', 'nucleo'));
        }
        $file = $assoc['file'] ?? null;

        // Prima del fopen: un utente non autorizzato o un tipo ignoto non deve troncare il file esistente.
        $access = CsvAccess::check($type, CsvAccess::EXPORT);
        if ($access instanceof \WP_Error) {
            WP_CLI::error($access->get_error_message());
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- scrittura a flusso su STDOUT o sul file scelto da riga di comando.
        $handle = $file === null ? fopen('php://stdout', 'wb') : fopen($file, 'wb');
        if ($handle === false) {
            WP_CLI::error(__('Could not open the output file.', 'nucleo'));
        }
        try {
            $rows = self::exportTo($handle, $type, $assoc);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- scrittura a flusso su STDOUT o sul file scelto da riga di comando.
            fclose($handle);
        }
        if ($rows instanceof \WP_Error) {
            if ($file !== null) {
                wp_delete_file($file);
            }
            WP_CLI::error($rows->get_error_message());
        }
        if ($file !== null) {
            WP_CLI::success(sprintf(/* translators: 1: number of exported rows, 2: output file */ __('%1$d rows exported to %2$s.', 'nucleo'), $rows, $file));
        }
    }

    /**
     * Importa un file CSV nei documenti di un tipo; con --dry-run non salva nulla.
     *
     * ## OPTIONS
     *
     * <file>
     * : File CSV da importare.
     *
     * [--type=<type>]
     * : Tipo di contenuto (es. corso). Obbligatorio se non è nel --map-file.
     *
     * [--map-file=<path>]
     * : File JSON con type, mapping, rules, cellOptions e dialect. Le opzioni in riga di comando lo sovrascrivono.
     *
     * [--map=<pairs>]
     * : Coppie intestazione=colonna separate da virgola, es. "Nome=title,Prezzo=field:prezzo".
     *
     * [--key=<column>]
     * : Colonna di confronto con i documenti esistenti. Default: slug.
     *
     * [--mode=<mode>]
     * : create, update oppure both.
     *
     * [--empty=<empty>]
     * : Come trattare le celle vuote: ignore oppure clear.
     *
     * [--new-status=<status>]
     * : Stato dei documenti nuovi.
     *
     * [--create-terms]
     * : Crea i termini mancanti (solo nel run reale).
     *
     * [--download-images]
     * : Scarica le immagini da URL (solo nel run reale).
     *
     * [--delimiter=<char>]
     * : Delimitatore del file: "," ";" oppure "tab". Default: rilevato.
     *
     * [--encoding=<encoding>]
     * : Codifica del file. Default: rilevata.
     *
     * [--separator=<char>]
     * : Separatore dei valori multipli nelle celle.
     *
     * [--decimal=<char>]
     * : Separatore decimale dei numeri.
     *
     * [--date-format=<format>]
     * : Formato delle date.
     *
     * [--datetime-format=<format>]
     * : Formato di data e ora.
     *
     * [--time-format=<format>]
     * : Formato dell'ora.
     *
     * [--dry-run]
     * : Mostra cosa cambierebbe senza salvare.
     *
     * [--errors-file=<path>]
     * : Scrive le righe con errori, con la colonna error, in questo file.
     *
     * ## EXAMPLES
     *
     *     wp nucleo csv import corsi.csv --type=corso --map-file=mappa.json --dry-run --user=admin
     *
     * @param list<string> $args
     * @param array<string,mixed> $assoc
     */
    public static function import(array $args, array $assoc): void
    {
        self::requireUser();
        $path = $args[0] ?? '';
        if ($path === '') {
            WP_CLI::error(__('Specify the CSV file.', 'nucleo'));
        }
        if (isset($assoc['errors-file']) && !is_string($assoc['errors-file'])) {
            WP_CLI::error(__('Option --errors-file needs a value.', 'nucleo'));
        }

        $bar = null;
        $done = 0;
        $result = self::importFile($path, $assoc, static function (int $rows, int $total) use (&$bar, &$done): void {
            $bar ??= \WP_CLI\Utils\make_progress_bar(__('Importing rows', 'nucleo'), $total);
            $bar->tick($rows - $done);
            $done = $rows;
        });
        if ($bar !== null) {
            $bar->finish();
        }
        if ($result instanceof \WP_Error) {
            WP_CLI::error($result->get_error_message());
        }

        $counts = $result['counts'];
        WP_CLI::line(sprintf(
            /* translators: 1: created rows, 2: updated rows, 3: unchanged rows, 4: skipped rows, 5: failed rows */
            __('Created: %1$d, updated: %2$d, unchanged: %3$d, skipped: %4$d, failed: %5$d.', 'nucleo'),
            $counts['created'],
            $counts['updated'],
            $counts['unchanged'],
            $counts['skipped'],
            $counts['failed'],
        ));
        if ($result['dryRun']) {
            WP_CLI::line(__('(dry-run: nothing saved)', 'nucleo'));
        }
        if ($result['errorsCsv'] !== '' && isset($assoc['errors-file'])) {
            $errorsFile = (string) $assoc['errors-file'];
            if (file_put_contents($errorsFile, $result['errorsCsv'], LOCK_EX) === false) {
                WP_CLI::error(__('Could not write the errors file.', 'nucleo'));
            }
        }
        if ($counts['failed'] > 0) {
            WP_CLI::error(sprintf(/* translators: %d: number of rows with errors */ __('Import finished with %d failed rows.', 'nucleo'), $counts['failed']));
        }
        WP_CLI::success(sprintf(/* translators: %d: number of rows read */ __('%d rows processed.', 'nucleo'), $result['rows']));
    }

    /**
     * Scrive il CSV del tipo nel handle, a blocchi; restituisce le righe di dati trovate.
     *
     * @param resource|mixed $handle
     * @param array<string,mixed> $assoc
     * @return int|\WP_Error
     */
    public static function exportTo($handle, string $type, array $assoc): int|\WP_Error
    {
        $access = CsvAccess::check($type, CsvAccess::EXPORT);
        if ($access instanceof \WP_Error) {
            return $access;
        }

        try {
            $columns = self::list($assoc, 'columns');
            $filters = [];
            $status = self::list($assoc, 'status');
            if ($status !== []) {
                $filters['status'] = $status;
            }
            $from = self::text($assoc, 'from');
            if ($from !== null) {
                $filters['dateFrom'] = $from;
            }
            $to = self::text($assoc, 'to');
            if ($to !== null) {
                $filters['dateTo'] = $to;
            }
            $delimiter = self::text($assoc, 'delimiter') ?? ',';
            $options = [
                'delimiter' => in_array($delimiter, ['tab', '\t'], true) ? "\t" : $delimiter,
                'header' => self::text($assoc, 'header') ?? 'label',
                'bom' => self::flag($assoc, 'bom'),
            ];
        } catch (\InvalidArgumentException $e) {
            return new \WP_Error('invalid_option', $e->getMessage());
        }

        $offset = 0;
        $total = 0;
        do {
            $chunk = CsvExporter::chunk($type, $columns, $filters, $options, $offset, self::EXPORT_BLOCK);
            if ($chunk instanceof \WP_Error) {
                return $chunk;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- scrittura a flusso su STDOUT o sul file scelto da riga di comando.
            if (fwrite($handle, $chunk['text']) === false) {
                return new \WP_Error('write_failed', __('Could not write the CSV file.', 'nucleo'));
            }
            $total = $chunk['total'];
            $offset = $chunk['next'];
        } while ($offset !== null);

        return $total;
    }

    /**
     * Importa il file nel tipo indicato a blocchi di 100 righe; il job temporaneo viene sempre cancellato.
     *
     * @param array<string,mixed> $assoc
     * @param (callable(int,int):void)|null $progress riceve le righe elaborate e il totale
     * @return array{counts:array{created:int,updated:int,unchanged:int,skipped:int,failed:int},rows:int,errorsCsv:string,dryRun:bool}|\WP_Error
     */
    public static function importFile(string $path, array $assoc, ?callable $progress = null): array|\WP_Error
    {
        try {
            $plan = self::plan($assoc);
        } catch (\InvalidArgumentException $e) {
            return new \WP_Error('invalid_option', $e->getMessage());
        }
        $type = $plan->type;
        if ($type === null || $type === '') {
            return new \WP_Error('invalid_option', __('Specify the content type with --type.', 'nucleo'));
        }
        $access = CsvAccess::check($type, CsvAccess::IMPORT);
        if ($access instanceof \WP_Error) {
            return $access;
        }

        $size = is_file($path) ? filesize($path) : false;
        if ($size === false) {
            return new \WP_Error('not_found', __('CSV file not found.', 'nucleo'));
        }
        if ($size > CsvJobs::MAX_BYTES) {
            return new \WP_Error('too_large', __('The CSV file exceeds the maximum size.', 'nucleo'));
        }
        $text = file_get_contents($path);
        if ($text === false) {
            return new \WP_Error('not_found', __('CSV file not found.', 'nucleo'));
        }

        $jobId = CsvJobs::create($text, basename($path));
        if ($jobId instanceof \WP_Error) {
            return $jobId;
        }
        try {
            return self::runJob($jobId, $type, $plan, self::flag($assoc, 'dry-run'), $progress);
        } finally {
            CsvJobs::delete($jobId);
        }
    }

    /**
     * @param (callable(int,int):void)|null $progress
     * @return array{counts:array{created:int,updated:int,unchanged:int,skipped:int,failed:int},rows:int,errorsCsv:string,dryRun:bool}|\WP_Error
     */
    private static function runJob(string $jobId, string $type, CsvImportPlan $plan, bool $dryRun, ?callable $progress): array|\WP_Error
    {
        $opened = CsvImporter::open($jobId, $type, 5, $plan->dialect);
        if ($opened instanceof \WP_Error) {
            return $opened;
        }

        $mapping = $plan->mapping;
        if ($mapping === []) {
            foreach ($opened['suggested'] as $index => $id) {
                if ($id !== null && $id !== '') {
                    $mapping[$index] = $id;
                }
            }
        }

        $values = array_values($mapping);
        $missing = [];
        foreach (CsvColumns::catalog($type) as $column) {
            if ($column->required && !in_array($column->id, $values, true)) {
                $missing[] = $column->id;
            }
        }
        $key = $plan->rules['key'] ?? 'slug';
        if (is_string($key) && $key !== 'slug' && !in_array($key, $values, true)) {
            $missing[] = $key;
        }
        if ($missing !== []) {
            return new \WP_Error('csv_mapping_incomplete', sprintf(
                /* translators: %s: comma separated column ids that must be mapped */
                __('Map the required columns: %s.', 'nucleo'),
                implode(', ', $missing),
            ));
        }

        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];
        $errorsCsv = '';
        $offset = 0;
        $line = 2;
        do {
            $block = CsvImporter::run($jobId, $type, $mapping, $plan->rules, $plan->cellOptions, $dryRun, $offset, $line, self::IMPORT_BLOCK, $plan->dialect);
            if ($block instanceof \WP_Error) {
                return $block;
            }
            foreach ($block['counts'] as $name => $n) {
                $counts[$name] += $n;
            }
            if ($block['errorsCsv'] !== '') {
                // L'intestazione va messa una volta sola: se il primo errore arriva da un blocco successivo.
                if ($errorsCsv === '' && $offset > 0) {
                    $errorsCsv = CsvCodec::serialize([[...$opened['headers'], 'error']], $opened['dialect']['delimiter']);
                }
                $errorsCsv .= $block['errorsCsv'];
            }
            $offset = $block['next'];
            $line = $block['nextLine'];
            if ($progress !== null) {
                $progress($line - 2, $opened['rows']);
            }
        } while ($offset !== null);

        return ['counts' => $counts, 'rows' => $opened['rows'], 'errorsCsv' => $errorsCsv, 'dryRun' => $dryRun];
    }

    /**
     * Piano dell'import: il --map-file, se c'è, sopra cui le opzioni assoc prevalgono.
     *
     * @param array<string,mixed> $assoc
     * @throws \InvalidArgumentException
     */
    private static function plan(array $assoc): CsvImportPlan
    {
        $file = self::text($assoc, 'map-file');
        $plan = new CsvImportPlan(null, [], [], [], []);
        if ($file !== null) {
            $json = is_file($file) ? file_get_contents($file) : false;
            if ($json === false) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- solo riga di comando e test.
                throw new \InvalidArgumentException(__('Map file not found.', 'nucleo'));
            }
            $plan = CsvImportPlan::fromJson($json);
        }

        return $plan->withAssoc($assoc);
    }

    /**
     * Valore testuale di un'opzione: null se assente.
     *
     * @param array<string,mixed> $assoc
     * @throws \InvalidArgumentException se l'opzione arriva senza valore
     */
    private static function text(array $assoc, string $option): ?string
    {
        $value = $assoc[$option] ?? null;
        if ($value === null || is_string($value)) {
            return $value;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- solo riga di comando e test.
        throw new \InvalidArgumentException(sprintf(/* translators: %s: option name */ __('Option --%s needs a value.', 'nucleo'), $option));
    }

    /**
     * Valori separati da virgola; vuoto se l'opzione manca.
     *
     * @param array<string,mixed> $assoc
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    private static function list(array $assoc, string $option): array
    {
        $value = self::text($assoc, $option);
        if ($value === null) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $item): bool => $item !== '',
        ));
    }

    /**
     * Flag: presente = true; "false" = false.
     *
     * @param array<string,mixed> $assoc
     */
    private static function flag(array $assoc, string $option): bool
    {
        return isset($assoc[$option]) && !in_array($assoc[$option], [false, 'false'], true);
    }

    /** Export e import scrivono nel sito con l'utente di WP-CLI: serve un utente loggato. */
    private static function requireUser(): void
    {
        if (get_current_user_id() === 0) {
            WP_CLI::error(__('This command needs a logged-in user. Pass --user=<admin>.', 'nucleo'));
        }
    }
}
