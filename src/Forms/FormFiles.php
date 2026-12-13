<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

/**
 * File caricati con i campi "file" di nc/native-form.
 *
 * Validazione (tipo reale con wp_check_filetype_and_ext, dimensione, numero), poi un'area temporanea non pubblica
 * (uploads/nucleo-forms/tmp/<lotto>) fino alle azioni; save e create-post copiano i file in
 * uploads/nucleo-forms/<anno>/<mese>/<casuale>/ come allegati del post. Il link degli allegati passa da admin-post,
 * con controllo dei permessi. Un cron cancella i lotti temporanei orfani (ticket OTP scaduti, invii interrotti).
 */
final class FormFiles
{
    /** Estensioni ammesse => MIME, come in get_allowed_mime_types(). Niente eseguibili, SVG o HTML. */
    public const TYPES = [
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'rtf' => 'application/rtf',
        'txt' => 'text/plain',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];
    public const DEFAULT_ACCEPT = ['pdf'];
    /** Tetto del codice di forms.maxFiles: vale per il valore già compilato nel campo. */
    private const MAX_FILES_CEILING = 20;
    /** Cartella sotto la base degli upload. */
    public const DIR = 'nucleo-forms';
    /** Sottocartella dei lotti temporanei: nucleo-forms/tmp/<lotto di 32 cifre esadecimali>. */
    public const TMP = 'tmp';
    public const TMP_TTL = 2 * HOUR_IN_SECONDS;
    public const CLEANUP_HOOK = 'nucleo_form_files_cleanup';
    /** Meta dell'allegato creato da un modulo (valore 1). */
    public const META = '_nucleo_form_file';
    /** admin-post.php?action=nucleo_form_file&id=<allegato> */
    public const DOWNLOAD_ACTION = 'nucleo_form_file';
    /** Filtro: true se il file temporaneo arriva da un upload HTTP (default is_uploaded_file). */
    public const UPLOADED_FILTER = 'nucleo/forms/is_uploaded_file';

    /** Cron di pulizia, link degli allegati, download protetto, cancellazione degli allegati con il loro post. */
    public static function register(): void
    {
        add_action(self::CLEANUP_HOOK, [self::class, 'cleanup']);
        add_filter('wp_get_attachment_url', [self::class, 'url'], 10, 2);
        add_action('admin_post_' . self::DOWNLOAD_ACTION, [self::class, 'serve']);
        add_action('before_delete_post', [self::class, 'deleteChildren']);
    }

    /**
     * Impostazioni di un campo file normalizzate. accept: estensioni di TYPES in minuscolo, senza punto e senza doppioni
     * (DEFAULT_ACCEPT se nessuna valida); maxSize: megabyte interi >= 1 (senza, la policy forms.fileSize); multiple: solo se true; maxFiles: la policy forms.maxFiles, letta alla compilazione.
     * @param array<string,mixed> $item
     * @return array{accept: list<string>, maxSize: int, multiple: bool, maxFiles: int}
     */
    public static function normalize(array $item): array
    {
        $raw = $item['accept'] ?? [];
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }

        $accept = [];
        foreach (is_array($raw) ? $raw : [] as $ext) {
            if (!is_string($ext)) {
                continue;
            }
            $ext = strtolower(ltrim(trim($ext), '.'));
            if (isset(self::TYPES[$ext]) && !in_array($ext, $accept, true)) {
                $accept[] = $ext;
            }
        }

        $size = $item['maxSize'] ?? null;
        $mb = is_numeric($size) ? (int) $size : 0;

        return [
            'accept' => $accept === [] ? self::DEFAULT_ACCEPT : $accept,
            'maxSize' => $mb >= 1 ? $mb : \Nucleo\Policy\Policies::get('forms.fileSize'),
            'multiple' => ($item['multiple'] ?? false) === true,
            // File per campo: si legge alla compilazione e passa nel risultato, così la stampa non carica il registro.
            'maxFiles' => is_int($item['maxFiles'] ?? null) ? min(max($item['maxFiles'], 1), self::MAX_FILES_CEILING) : \Nucleo\Policy\Policies::get('forms.maxFiles'),
        ];
    }

    /**
     * Byte ammessi per file: maxSize in megabyte, al massimo wp_max_upload_size().
     * @param array<string,mixed> $field
     */
    public static function maxBytes(array $field): int
    {
        $mb = (int) ($field['maxSize'] ?? 0);
        if ($mb < 1) {
            $mb = \Nucleo\Policy\Policies::get('forms.fileSize');
        }

        return min($mb * 1024 * 1024, wp_max_upload_size());
    }

    /**
     * Voce di get_file_params() in lista di file: forma singola o a liste (name="cv[]"). Le voci UPLOAD_ERR_NO_FILE si scartano.
     * @return list<array{name: string, tmp_name: string, size: int, error: int}>
     */
    public static function uploads(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $list = [];
        if (is_array($raw['name'] ?? null)) {
            foreach (array_keys($raw['name']) as $i) {
                $list[] = [
                    'name' => $raw['name'][$i] ?? '',
                    'tmp_name' => $raw['tmp_name'][$i] ?? '',
                    'size' => $raw['size'][$i] ?? 0,
                    'error' => $raw['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                ];
            }
        } else {
            $list[] = $raw;
        }

        $uploads = [];
        foreach ($list as $item) {
            $error = (int) ($item['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $uploads[] = [
                'name' => is_string($item['name'] ?? null) ? $item['name'] : '',
                'tmp_name' => is_string($item['tmp_name'] ?? null) ? $item['tmp_name'] : '',
                'size' => (int) ($item['size'] ?? 0),
                'error' => $error,
            ];
        }

        return $uploads;
    }

    /**
     * Chiave di FormMessages del primo errore (fileCount, fileSize, fileType, upload) o null. $uploads non è vuoto.
     * @param array<string,mixed> $field campo normalizzato di tipo file
     * @param list<array{name: string, tmp_name: string, size: int, error: int}> $uploads
     */
    public static function check(array $field, array $uploads): ?string
    {
        $count = count($uploads);
        if (($count > 1 && $field['multiple'] !== true) || $count > \Nucleo\Policy\Policies::get('forms.maxFiles')) {
            return 'fileCount';
        }

        $max = self::maxBytes($field);
        $mimes = [];
        foreach ($field['accept'] as $ext) {
            $mimes[$ext] = self::TYPES[$ext];
        }

        foreach ($uploads as $upload) {
            if (in_array($upload['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $upload['size'] > $max) {
                return 'fileSize';
            }
            if (
                $upload['error'] !== UPLOAD_ERR_OK
                || $upload['size'] === 0
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- UPLOADED_FILTER è nucleo/forms/is_uploaded_file.
                || !apply_filters(self::UPLOADED_FILTER, is_uploaded_file($upload['tmp_name']), $upload['tmp_name'])
            ) {
                return 'upload';
            }

            $ext = strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $field['accept'], true)) {
                return 'fileType';
            }
            $real = wp_check_filetype_and_ext($upload['tmp_name'], $upload['name'], $mimes);
            if ($real['ext'] === false || $real['type'] === false || !in_array($real['type'], get_allowed_mime_types(), true)) {
                return 'fileType';
            }
        }

        return null;
    }

    /**
     * Sposta nell'area temporanea i file dei campi file presenti in $values (campi validati e visibili).
     * $params['_nc_files'][<campo>] è la lista di uploads(). null se un file non si sposta: il lotto si cancella.
     * @param array<string,mixed> $params
     * @param array<string,string|list<string>> $values
     * @return array<string, list<array{path: string, name: string, type: string, size: int}>> path relativo a tmp: "<lotto>/<nome>"
     */
    public static function stash(FormConfig $config, array $params, array $values): ?array
    {
        $pending = [];
        foreach ($config->fields as $field) {
            if ($field['type'] !== 'file') {
                continue;
            }
            $name = (string) $field['name'];
            $uploads = $params['_nc_files'][$name] ?? [];
            if (!array_key_exists($name, $values) || !is_array($uploads)) {
                continue;
            }
            foreach ($uploads as $upload) {
                $pending[] = [$field, $upload];
            }
        }
        if ($pending === []) {
            return [];
        }

        $batch = bin2hex(random_bytes(16));
        $dir = self::tmpDir() . '/' . $batch;
        if (!self::ensureDir($dir)) {
            return null;
        }
        $next = wp_next_scheduled(self::CLEANUP_HOOK);
        if ($next === false) {
            wp_schedule_single_event(time() + self::TMP_TTL, self::CLEANUP_HOOK);
        } elseif ($next < time() - self::TMP_TTL) {
            // Pulizia in ritardo di oltre TMP_TTL: wp-cron non gira, i lotti scaduti si cancellano qui.
            self::cleanup();
        }

        $files = [];
        foreach ($pending as [$field, $upload]) {
            $entry = self::moveOne($batch, $field, $upload);
            if ($entry === null) {
                self::rrmdir($dir);

                return null;
            }
            $files[(string) $field['name']][] = $entry;
        }

        return $files;
    }

    /**
     * Valori dei campi file per l'invio: nomi dei file salvati, stringa per un campo senza multiple, lista con multiple.
     * @param array<string, list<array{path: string, name: string, type: string, size: int}>> $files
     * @return array<string,string|list<string>>
     */
    public static function values(FormConfig $config, array $files): array
    {
        $values = [];
        foreach ($config->fields as $field) {
            if ($field['type'] !== 'file') {
                continue;
            }
            $name = (string) $field['name'];
            if (($files[$name] ?? []) === []) {
                continue;
            }
            $names = array_values(array_column($files[$name], 'name'));
            $values[$name] = $field['multiple'] === true ? $names : $names[0];
        }

        return $values;
    }

    /**
     * Copia i file del lotto come allegati di $parent (il lotto resta). null se una copia fallisce: niente allegati a metà.
     * @param array<string, list<array{path: string, name: string, type: string, size: int}>> $files
     * @return array<string, list<int>>|null id degli allegati per campo
     */
    public static function attach(array $files, int $parent): ?array
    {
        $attached = [];
        $ids = [];
        $made = [];
        foreach ($files as $name => $list) {
            foreach ($list as $entry) {
                $src = self::tmpFile($entry['path']);
                if ($src === null) {
                    self::undoAttach($ids, $made);

                    return null;
                }

                $dir = self::baseDir() . '/' . wp_date('Y') . '/' . wp_date('m') . '/' . bin2hex(random_bytes(16));
                $made[] = $dir;
                if (!self::ensureDir($dir)) {
                    self::undoAttach($ids, $made);

                    return null;
                }

                $dst = $dir . '/' . wp_unique_filename($dir, $entry['name']);
                $made[] = $dst;
                if (!copy($src, $dst)) {
                    self::undoAttach($ids, $made);

                    return null;
                }

                $id = wp_insert_attachment([
                    'post_mime_type' => $entry['type'],
                    'post_title' => pathinfo($entry['name'], PATHINFO_FILENAME),
                    'post_status' => 'inherit',
                    'post_parent' => $parent,
                ], $dst, $parent, true);
                if (is_wp_error($id)) {
                    self::undoAttach($ids, $made);

                    return null;
                }

                $ids[] = $id;
                update_post_meta($id, self::META, 1);
                $attached[$name][] = $id;
            }
        }

        return $attached;
    }

    /**
     * Percorsi assoluti dei file del lotto, per gli allegati email.
     * @param array<string, list<array{path: string, name: string, type: string, size: int}>> $files
     * @return list<string>
     */
    public static function paths(array $files): array
    {
        $paths = [];
        foreach ($files as $list) {
            foreach ($list as $entry) {
                $file = self::tmpFile($entry['path']);
                if ($file !== null) {
                    $paths[] = $file;
                }
            }
        }

        return $paths;
    }

    /**
     * Cancella i lotti temporanei dei file.
     * @param array<string, list<array{path: string, name: string, type: string, size: int}>> $files
     */
    public static function discard(array $files): void
    {
        foreach ($files as $list) {
            foreach ($list as $entry) {
                $dir = self::batchDir($entry['path']);
                if ($dir !== null) {
                    self::rrmdir($dir);
                }
            }
        }
    }

    /** Cron: cancella i lotti più vecchi di TMP_TTL; se ne restano, si ripianifica. */
    public static function cleanup(): void
    {
        $tmp = self::tmpDir();
        if (!is_dir($tmp)) {
            return;
        }

        $left = false;
        foreach (scandir($tmp) ?: [] as $batch) {
            if (preg_match('/^[a-f0-9]{32}$/', $batch) !== 1 || !is_dir($tmp . '/' . $batch)) {
                continue;
            }
            if (filemtime($tmp . '/' . $batch) < time() - self::TMP_TTL) {
                self::rrmdir($tmp . '/' . $batch);
            } else {
                $left = true;
            }
        }

        if ($left && wp_next_scheduled(self::CLEANUP_HOOK) === false) {
            wp_schedule_single_event(time() + self::TMP_TTL, self::CLEANUP_HOOK);
        }
    }

    /** Disattivazione: niente cron e niente lotti temporanei. I file allegati restano. */
    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CLEANUP_HOOK);
        if (is_dir(self::tmpDir())) {
            self::rrmdir(self::tmpDir());
        }
    }

    /** Filtro wp_get_attachment_url: per gli allegati dei moduli, il link di download protetto. */
    public static function url(string $url, int $id): string
    {
        if (!get_post_meta($id, self::META, true)) {
            return $url;
        }

        return admin_url('admin-post.php?action=' . self::DOWNLOAD_ACTION . '&id=' . $id);
    }

    /** before_delete_post: cancellazione definitiva di un post, con i suoi allegati dei moduli (qualsiasi stato) e i relativi file. */
    public static function deleteChildren(int $postId): void
    {
        if (get_post_type($postId) === 'attachment') {
            return;
        }

        $children = get_posts([
            'post_type' => 'attachment',
            'post_parent' => $postId,
            'post_status' => array_keys(get_post_stati()),
            'meta_key' => self::META,
            'numberposts' => -1,
            'fields' => 'ids',
        ]);
        foreach ($children as $id) {
            wp_delete_attachment((int) $id, true);
        }
    }

    /** admin-post: invia il file a chi può modificare l'allegato e il suo post. */
    public static function serve(): void
    {
        $id = absint($_GET['id'] ?? 0);
        if ($id === 0 || !get_post_meta($id, self::META, true) || !is_user_logged_in() || !current_user_can('edit_post', $id)) {
            wp_die(esc_html__('You are not allowed to download this file.', 'nucleo'), '', ['response' => 403]);
        }
        $parent = (int) get_post_field('post_parent', $id);
        if ($parent > 0 && !current_user_can('edit_post', $parent)) {
            wp_die(esc_html__('You are not allowed to download this file.', 'nucleo'), '', ['response' => 403]);
        }

        $path = get_attached_file($id);
        $real = is_string($path) ? realpath($path) : false;
        $base = realpath(self::baseDir());
        if ($real === false || $base === false || !is_file($real) || !str_starts_with($real, $base . '/')) {
            wp_die(esc_html__('File not found.', 'nucleo'), '', ['response' => 404]);
        }

        $mime = get_post_mime_type($id);
        $filename = str_replace(['"', "\r", "\n"], '', basename($real));

        nocache_headers();
        header('Content-Type: ' . (is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . (string) filesize($real));
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- invio in streaming di un file già verificato sotto nucleo-forms/.
        readfile($real);
        exit;
    }

    /** Cartella base degli allegati e dei lotti. */
    private static function baseDir(): string
    {
        return wp_upload_dir()['basedir'] . '/' . self::DIR;
    }

    /** Cartella dei lotti temporanei. */
    private static function tmpDir(): string
    {
        return self::baseDir() . '/' . self::TMP;
    }

    /**
     * Crea $dir con index.php vuoto; se manca, in nucleo-forms/ anche .htaccess che nega l'accesso diretto.
     */
    private static function ensureDir(string $dir): bool
    {
        $base = self::baseDir();
        if (!is_file($base . '/.htaccess')) {
            if (!wp_mkdir_p($base)) {
                return false;
            }
            $htaccess = "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
            if (file_put_contents($base . '/.htaccess', $htaccess) === false) {
                return false;
            }
            if (file_put_contents($base . '/index.php', '') === false) {
                return false;
            }
        }

        if (!wp_mkdir_p($dir)) {
            return false;
        }
        if (!is_file($dir . '/index.php') && file_put_contents($dir . '/index.php', '') === false) {
            return false;
        }

        return true;
    }

    /**
     * Sposta un file caricato nel lotto $batch. Restituisce la voce di stash o null se non si sposta.
     * @param array<string,mixed> $field
     * @param array{name: string, tmp_name: string, size: int, error: int} $upload
     * @return array{path: string, name: string, type: string, size: int}|null
     */
    private static function moveOne(string $batch, array $field, array $upload): ?array
    {
        $mimes = [];
        foreach ($field['accept'] as $ext) {
            $mimes[$ext] = self::TYPES[$ext];
        }

        $dir = self::tmpDir() . '/' . $batch;
        $uploads = wp_upload_dir();
        $url = $uploads['baseurl'] . '/' . self::DIR . '/' . self::TMP . '/' . $batch;
        $redirect = static function (array $dirs) use ($dir, $url): array {
            $dirs['path'] = $dir;
            $dirs['url'] = $url;
            $dirs['subdir'] = '';

            return $dirs;
        };

        require_once ABSPATH . 'wp-admin/includes/file.php';
        $file = [
            'name' => $upload['name'],
            'type' => '',
            'tmp_name' => $upload['tmp_name'],
            'error' => UPLOAD_ERR_OK,
            'size' => $upload['size'],
        ];
        $overrides = ['test_form' => false, 'mimes' => $mimes];

        add_filter('upload_dir', $redirect);
        try {
            $moved = is_uploaded_file($upload['tmp_name'])
                ? wp_handle_upload($file, $overrides)
                : wp_handle_sideload($file, $overrides);
        } finally {
            remove_filter('upload_dir', $redirect);
        }

        if (!is_array($moved) || isset($moved['error']) || !is_string($moved['file'] ?? null)) {
            return null;
        }
        $stored = realpath($moved['file']);
        $root = realpath($dir);
        if ($stored === false || $root === false || dirname($stored) !== $root) {
            return null;
        }

        return [
            'path' => $batch . '/' . basename($stored),
            'name' => basename($stored),
            'type' => is_string($moved['type'] ?? null) ? $moved['type'] : '',
            'size' => (int) filesize($stored),
        ];
    }

    /**
     * Percorso reale di un file del lotto ("<lotto>/<nome>"), o null se il percorso non è valido o il file manca.
     */
    private static function tmpFile(string $path): ?string
    {
        $parts = explode('/', $path);
        if (count($parts) !== 2 || preg_match('/^[a-f0-9]{32}$/', $parts[0]) !== 1 || $parts[1] === '' || $parts[1] !== basename($parts[1])) {
            return null;
        }

        $tmp = realpath(self::tmpDir());
        $file = realpath(self::tmpDir() . '/' . $parts[0] . '/' . $parts[1]);
        if ($tmp === false || $file === false || !is_file($file) || !str_starts_with($file, $tmp . '/')) {
            return null;
        }

        return $file;
    }

    /**
     * Cartella reale del lotto di un percorso "<lotto>/<nome>", o null se il lotto non è valido o manca.
     */
    private static function batchDir(string $path): ?string
    {
        $batch = explode('/', $path)[0];
        if (preg_match('/^[a-f0-9]{32}$/', $batch) !== 1) {
            return null;
        }

        $tmp = realpath(self::tmpDir());
        $dir = realpath(self::tmpDir() . '/' . $batch);
        if ($tmp === false || $dir === false || !is_dir($dir) || !str_starts_with($dir, $tmp . '/')) {
            return null;
        }

        return $dir;
    }

    /**
     * Annulla una copia parziale di attach: cancella gli allegati creati e i file e le cartelle creati dalla chiamata.
     * @param list<int> $ids
     * @param list<string> $made
     */
    private static function undoAttach(array $ids, array $made): void
    {
        foreach ($ids as $id) {
            wp_delete_attachment($id, true);
        }
        foreach (array_reverse($made) as $path) {
            if (is_file($path)) {
                wp_delete_file($path);
            } elseif (is_dir($path)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cartella vuota creata da questa chiamata.
                rmdir($path);
            }
        }
    }

    /** Cancella una cartella con il suo contenuto, senza seguire i link simbolici. */
    private static function rrmdir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                self::rrmdir($path);
            } else {
                wp_delete_file($path);
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cartella di nucleo-forms/ già svuotata.
        rmdir($dir);
    }
}
