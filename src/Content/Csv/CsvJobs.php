<?php

declare(strict_types=1);

namespace Nucleo\Content\Csv;

defined('ABSPATH') || exit;

/**
 * File temporanei di import CSV: uploads/nucleo-csv/<id>.csv, id di 32 cifre esadecimali casuali, legati all'utente
 * che li ha creati (opzione nucleo_csv_job_<id>). Un cron giornaliero cancella quelli più vecchi di TTL.
 */
final class CsvJobs
{
    public const DIR = 'nucleo-csv';
    public const TTL = DAY_IN_SECONDS;
    public const CLEANUP_HOOK = 'nucleo_csv_jobs_cleanup';
    public const OPTION_PREFIX = 'nucleo_csv_job_';
    public const MAX_BYTES = 50 * MB_IN_BYTES;
    /** Id di un job: 32 cifre esadecimali. Si controlla prima di ogni uso del filesystem. */
    private const ID_PATTERN = '/\A[a-f0-9]{32}\z/';

    /** Hook del cron e pianificazione giornaliera. */
    public static function register(): void
    {
        add_action(self::CLEANUP_HOOK, [self::class, 'cleanup']);
        if (!wp_next_scheduled(self::CLEANUP_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK);
        }
    }

    /** Nuovo job con il primo pezzo di testo. Restituisce l'id. */
    public static function create(string $text, string $name = ''): string|\WP_Error
    {
        $user = get_current_user_id();
        if ($user < 1) {
            return new \WP_Error('forbidden', __('Log in to upload a CSV file.', 'nucleo'));
        }
        if (strlen($text) > self::MAX_BYTES) {
            return new \WP_Error('too_large', __('The CSV file exceeds the maximum size.', 'nucleo'));
        }
        if (!self::ensureDir()) {
            return new \WP_Error('write_failed', __('Could not save the CSV file.', 'nucleo'));
        }

        $id = bin2hex(random_bytes(16));
        $file = self::file($id);
        if (file_put_contents($file, $text, LOCK_EX) === false) {
            return new \WP_Error('write_failed', __('Could not save the CSV file.', 'nucleo'));
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- file temporaneo del job: WP_Filesystem richiederebbe credenziali FTP su alcuni hosting.
        @chmod($file, 0600);

        $saved = add_option(self::OPTION_PREFIX . $id, [
            'user' => $user,
            'name' => sanitize_file_name($name),
            'created' => time(),
        ], '', false);
        if (!$saved) {
            wp_delete_file($file);

            return new \WP_Error('write_failed', __('Could not save the CSV file.', 'nucleo'));
        }

        return $id;
    }

    /** Aggiunge un pezzo in coda al job dell'utente corrente. */
    public static function append(string $id, string $text): true|\WP_Error
    {
        if (self::live($id) === null) {
            return new \WP_Error('not_found', __('CSV file not found.', 'nucleo'));
        }
        $file = self::file($id);
        if (!is_file($file)) {
            return new \WP_Error('not_found', __('CSV file not found.', 'nucleo'));
        }
        if ((int) filesize($file) + strlen($text) > self::MAX_BYTES) {
            return new \WP_Error('too_large', __('The CSV file exceeds the maximum size.', 'nucleo'));
        }
        if (file_put_contents($file, $text, FILE_APPEND | LOCK_EX) === false) {
            return new \WP_Error('write_failed', __('Could not save the CSV file.', 'nucleo'));
        }
        clearstatcache(true, $file);

        return true;
    }

    /** Percorso del file del job dell'utente corrente, o null (id non valido, altro utente, scaduto, assente). */
    public static function path(string $id): ?string
    {
        if (self::live($id) === null) {
            return null;
        }
        $file = self::file($id);

        return is_file($file) ? $file : null;
    }

    /** @return array{id:string,name:string,size:int,created:int}|null */
    public static function info(string $id): ?array
    {
        $job = self::live($id);
        $file = $job === null ? null : self::path($id);
        if ($job === null || $file === null) {
            return null;
        }

        return [
            'id' => $id,
            'name' => (string) ($job['name'] ?? ''),
            'size' => (int) filesize($file),
            'created' => (int) $job['created'],
        ];
    }

    /** Cancella il job dell'utente corrente. Falso se non c'è. */
    public static function delete(string $id): bool
    {
        $job = self::job($id);
        if ($job === null || (int) $job['user'] !== get_current_user_id()) {
            return false;
        }
        $live = (int) $job['created'] >= time() - self::TTL;
        self::remove($id);

        return $live;
    }

    /** Cron: cancella file e opzioni dei job più vecchi di TTL, di qualunque utente. */
    public static function cleanup(): void
    {
        $dir = self::dir();
        $cutoff = time() - self::TTL;

        foreach ((is_dir($dir) ? scandir($dir) : false) ?: [] as $item) {
            if (preg_match('/\A([a-f0-9]{32})\.csv\z/', $item, $match) !== 1) {
                continue;
            }
            $id = $match[1];
            $job = self::job($id);
            $created = $job === null ? (int) filemtime($dir . '/' . $item) : (int) $job['created'];
            if ($created < $cutoff) {
                self::remove($id);
            }
        }

        // Opzioni scadute il cui file non c'è più.
        foreach (self::optionNames() as $name) {
            $id = substr($name, strlen(self::OPTION_PREFIX));
            if (preg_match(self::ID_PATTERN, $id) !== 1 || is_file(self::file($id))) {
                continue;
            }
            $job = self::job($id);
            if ($job !== null && (int) $job['created'] < $cutoff) {
                delete_option($name);
            }
        }
    }

    /** Disattivazione del plugin: niente cron, niente job. */
    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CLEANUP_HOOK);

        foreach (self::optionNames() as $name) {
            delete_option($name);
        }

        $dir = self::dir();
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                wp_delete_file($dir . '/' . $item);
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cartella già svuotata.
        rmdir($dir);
    }

    /**
     * Job di $id, senza controllare proprietario e scadenza. Null se l'id non è valido o l'opzione manca.
     * @return array<string,mixed>|null
     */
    private static function job(string $id): ?array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            return null;
        }
        $job = get_option(self::OPTION_PREFIX . $id, false);
        if (!is_array($job) || !isset($job['user'], $job['created'])) {
            return null;
        }

        return $job;
    }

    /**
     * Job di $id solo se appartiene all'utente corrente e non è scaduto.
     * @return array<string,mixed>|null
     */
    private static function live(string $id): ?array
    {
        $job = self::job($id);
        if ($job === null || (int) $job['user'] !== get_current_user_id()) {
            return null;
        }
        if ((int) $job['created'] < time() - self::TTL) {
            return null;
        }

        return $job;
    }

    /** Rimuove file e opzione di $id, se ci sono. */
    private static function remove(string $id): void
    {
        $file = self::file($id);
        if (is_file($file)) {
            wp_delete_file($file);
        }
        delete_option(self::OPTION_PREFIX . $id);
    }

    /**
     * Nomi di tutte le opzioni dei job.
     * @return list<string>
     */
    private static function optionNames(): array
    {
        global $wpdb;

        $names = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like(self::OPTION_PREFIX) . '%'
        ));

        return array_values(array_filter($names, 'is_string'));
    }

    /** Cartella dei job: basedir degli upload + DIR. */
    private static function dir(): string
    {
        return wp_upload_dir()['basedir'] . '/' . self::DIR;
    }

    /** Percorso del file di un id già validato. */
    private static function file(string $id): string
    {
        return self::dir() . '/' . $id . '.csv';
    }

    /** Crea la cartella con .htaccess che nega l'accesso diretto e index.php vuoto. */
    private static function ensureDir(): bool
    {
        $dir = self::dir();
        if (!wp_mkdir_p($dir)) {
            return false;
        }
        if (!is_file($dir . '/.htaccess')) {
            $htaccess = "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
            if (file_put_contents($dir . '/.htaccess', $htaccess) === false) {
                return false;
            }
        }
        if (!is_file($dir . '/index.php') && file_put_contents($dir . '/index.php', '') === false) {
            return false;
        }

        return true;
    }
}
