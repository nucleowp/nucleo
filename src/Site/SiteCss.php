<?php

declare(strict_types=1);

namespace Nucleo\Site;

defined('ABSPATH') || exit;

use Nucleo\Compiler\CachePurger;
use Nucleo\Compiler\TokensPublisher;
use Nucleo\Content\ContentRefs;
use Nucleo\Css\Sheet\SheetSet;
use Nucleo\Services;
use Nucleo\Support\Filesystem;
use RuntimeException;

/**
 * Foglio di stile del sito: i file styles/<nome>.css salvati nell'opzione, compilati da SheetSet in un unico file
 * con nome e hash del contenuto, come BlockBundle e TokensPublisher.
 */
final class SiteCss
{
    private const OPTION = 'nucleo_site_css';
    private const ARTIFACT = 'site_css';

    /** @return array<string,string> sorgenti per nome, ordinate */
    public static function files(): array
    {
        $stored = get_option(self::OPTION, []);
        $files = [];
        if (is_array($stored)) {
            foreach ($stored as $name => $source) {
                if (is_string($source)) {
                    $files[(string) $name] = $source;
                }
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * Unisce $files ai salvati, toglie $remove, poi applica $prune: 'apply' toglie i salvati assenti da $files,
     * 'list' li riporta soltanto. Con errori di compilazione non salva nulla. Senza $dryRun salva e pubblica.
     * @param array<string,string> $files
     * @param list<string> $remove
     * @param array<string,string> $media url per file (push del manifest), prima della risoluzione
     * @return array{ok:bool,dryRun:bool,changes:list<array{file:string,action:string}>,errors:list<array{file:string,line:int,column:int,code:string,message:string}>,prune:list<string>,bytes:int,url:?string}
     */
    public static function save(array $files, array $remove, ?string $prune, bool $dryRun, array $media): array
    {
        $saved = self::files();
        $next = $saved;
        foreach ($files as $name => $source) {
            $next[(string) $name] = $source;
        }
        foreach ($remove as $name) {
            unset($next[$name]);
        }

        $given = array_map('strval', array_keys($files));
        $absent = [];
        foreach (array_keys($saved) as $name) {
            if (!in_array((string) $name, $given, true)) {
                $absent[] = (string) $name;
            }
        }
        if ($prune === 'apply') {
            foreach ($absent as $name) {
                unset($next[$name]);
            }
        }

        $result = SheetSet::compile($next, self::resolver($media));
        $ok = $result['errors'] === [];
        if ($ok && !$dryRun) {
            self::store($next);
            self::publish();
        }

        return [
            'ok' => $ok,
            'dryRun' => $dryRun,
            'changes' => $ok ? self::changes($saved, $next) : [],
            'errors' => $result['errors'],
            'prune' => $prune === null ? [] : array_map(
                static fn (string $name): string => 'styles/' . $name . '.css',
                $absent
            ),
            'bytes' => $ok ? strlen($result['css']) : 0,
            'url' => self::url(),
        ];
    }

    /** Compila i file salvati e scrive il foglio con il suo nome. Senza file rimuove l'artefatto e i fogli vecchi. */
    public static function publish(): void
    {
        $store = Services::store();
        $previous = $store->get(self::ARTIFACT);
        $dir = self::uploads()['basedir'] . '/nucleo/css';
        $files = self::files();

        if ($files === []) {
            $store->delete(self::ARTIFACT);
            foreach (glob($dir . '/site.*.css') ?: [] as $old) {
                Filesystem::direct()->delete($old);
            }
            if ($previous !== null) {
                TokensPublisher::publish();
                CachePurger::purgeAll();
            }

            return;
        }

        // Con errori (per esempio un allegato rimosso) resta il foglio precedente.
        $result = SheetSet::compile($files, self::resolver([]));
        if ($result['errors'] !== []) {
            return;
        }
        $css = $result['css'];
        $version = substr(sha1($css), 0, 8);
        $name = 'site.' . $version . '.css';
        $file = $dir . '/' . $name;
        wp_mkdir_p($dir);
        if (!is_file($file) && file_put_contents($file, $css) === false) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new RuntimeException(sprintf(/* translators: %s: file path */ __('Cannot write the site stylesheet: %s', 'nucleo'), $file));
        }
        foreach (glob($dir . '/site.*.css') ?: [] as $old) {
            if (basename($old) !== $name) {
                Filesystem::direct()->delete($old);
            }
        }
        $store->put(self::ARTIFACT, [
            'name' => $name,
            'bytes' => strlen($css),
            'classes' => $result['classes'],
            'version' => $version,
        ]);

        // Le pagine puntano al foglio con il nome vecchio: con versione diversa la cache è superata.
        if (($previous['version'] ?? null) !== $version) {
            // L'URL del foglio sta nell'artefatto dei token, che il frontend legge già.
            TokensPublisher::publish();
            CachePurger::purgeAll();
            do_action('nucleo/site_css_published', $version);
        }
    }

    /** URL del foglio pubblicato; null se il sito non ha fogli. */
    public static function url(): ?string
    {
        $artifact = Services::store()->get(self::ARTIFACT);
        if (!is_string($artifact['name'] ?? null)) {
            return null;
        }

        return self::uploads()['baseurl'] . '/nucleo/css/' . $artifact['name'];
    }

    /** @return list<string> classi dei selettori del foglio pubblicato */
    public static function classes(): array
    {
        $classes = Services::store()->get(self::ARTIFACT)['classes'] ?? [];

        return is_array($classes) ? array_values(array_filter($classes, 'is_string')) : [];
    }

    /** Dimensione in byte del foglio pubblicato; 0 se non c'è. */
    public static function bytes(): int
    {
        $bytes = Services::store()->get(self::ARTIFACT)['bytes'] ?? 0;

        return is_int($bytes) ? $bytes : 0;
    }

    /** @param array<string,string> $files */
    private static function store(array $files): void
    {
        add_option(self::OPTION, [], '', false);
        update_option(self::OPTION, $files, false);
    }

    /**
     * Risolve media:<file> in url. Con $media vale il valore dato; un file non trovato è un errore, anche in dry run
     * (i file che lo stesso push carica arrivano in $media). Il nome è sempre quello validato da Analyzer.
     * @param array<string,string> $media
     * @return callable(string, bool): ?string
     */
    private static function resolver(array $media): callable
    {
        return static function (string $file, bool $font) use ($media): ?string {
            return $media[$file] ?? self::mediaUrl($file, $font);
        };
    }

    /** Allegato con quel nome file; per i font anche uploads/nucleo/fonts/<file>. */
    private static function mediaUrl(string $file, bool $font): ?string
    {
        $id = ContentRefs::attachmentByFile($file);
        $url = $id === null ? false : wp_get_attachment_url($id);
        if (is_string($url) && $url !== '') {
            return $url;
        }
        if ($font) {
            $uploads = self::uploads();
            if (is_file($uploads['basedir'] . '/nucleo/fonts/' . $file)) {
                return $uploads['baseurl'] . '/nucleo/fonts/' . $file;
            }
        }

        return null;
    }

    /**
     * @param array<string,string> $before
     * @param array<string,string> $after
     * @return list<array{file:string,action:string}> azione per file, ordinate per file: created, updated, unchanged o removed
     */
    private static function changes(array $before, array $after): array
    {
        $actions = [];
        foreach ($after as $name => $source) {
            $name = (string) $name;
            if (!array_key_exists($name, $before)) {
                $actions[$name] = 'created';
            } elseif ($before[$name] !== $source) {
                $actions[$name] = 'updated';
            } else {
                $actions[$name] = 'unchanged';
            }
        }
        foreach (array_keys($before) as $name) {
            if (!array_key_exists((string) $name, $after)) {
                $actions[(string) $name] = 'removed';
            }
        }
        ksort($actions, SORT_STRING);

        $changes = [];
        foreach ($actions as $name => $action) {
            $changes[] = ['file' => 'styles/' . $name . '.css', 'action' => $action];
        }

        return $changes;
    }

    /** @return array{basedir:string,baseurl:string} */
    private static function uploads(): array
    {
        $uploads = wp_upload_dir();
        if ($uploads['error'] !== false) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new RuntimeException(sprintf(/* translators: %s: error message */ __('Uploads folder not available: %s', 'nucleo'), $uploads['error']));
        }

        return $uploads;
    }
}
