<?php

declare(strict_types=1);

namespace Nucleo\Compiler;

defined('ABSPATH') || exit;

use Nucleo\Services;
use RuntimeException;

/**
 * Bundle unico dei CSS dei blocchi registrati, nome con hash del contenuto.
 * La firma (mtime e percorsi di manifest e style) evita di rileggere i file a ogni salvataggio.
 * Due varianti con lo stesso hash: blocks.<hash>.css con i layer (ADR-015) e blocks.<hash>.flat.css appiattita
 * da Layers::flatten per i temi senza layer. url() e file() danno quella dell'interruttore (Frontend::cssLayers);
 * le pagine salvano un URL qualsiasi delle due e Frontend::styleUrl sceglie a ogni richiesta.
 */
final class BlockBundle
{
    private const OPTION = 'nucleo_blocks_bundle';
    /** Entra nella firma: cambia quando cambia il modo di scrivere il bundle, così i file si riscrivono. */
    private const FORMAT = 'flat-1';

    /** URL del bundle corrente; lo ricostruisce se i blocchi sono cambiati o il file manca. */
    public static function url(): string
    {
        $uploads = self::uploads();
        $dir = $uploads['basedir'] . '/nucleo/css';
        $signature = self::signature();

        $stored = get_option(self::OPTION, []);
        if (
            is_array($stored) && ($stored['signature'] ?? null) === $signature
            && is_string($stored['name'] ?? null) && is_file($dir . '/' . $stored['name'])
            && is_file($dir . '/' . self::flatName($stored['name']))
        ) {
            return $uploads['baseurl'] . '/nucleo/css/' . self::variant($stored['name']);
        }

        $source = self::concatenate();
        $css = self::minify($source);
        $name = 'blocks.' . substr(sha1($css), 0, 8) . '.css';
        wp_mkdir_p($dir);
        foreach ([$name => $css, self::flatName($name) => self::minify(\Nucleo\Css\Layers::flatten($source))] as $variant => $content) {
            $file = $dir . '/' . $variant;
            if (!is_file($file) && file_put_contents($file, $content) === false) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
                throw new RuntimeException(sprintf(/* translators: %s: file path */ __('Cannot write the CSS bundle: %s', 'nucleo'), $file));
            }
        }
        // Pages still point to the previous bundle until they are recompiled:
        // keep it, drop older ones, and queue every page for recompilation.
        $previous = is_array($stored) && is_string($stored['name'] ?? null) ? $stored['name'] : null;
        $keep = [$name, self::flatName($name)];
        if ($previous !== null) {
            array_push($keep, $previous, self::flatName($previous));
        }
        foreach (glob($dir . '/blocks.*.css') ?: [] as $old) {
            if (!in_array(basename($old), $keep, true)) {
                \Nucleo\Support\Filesystem::direct()->delete($old);
            }
        }
        update_option(self::OPTION, ['signature' => $signature, 'name' => $name], false);
        if ($previous !== null && $previous !== $name) {
            RebuildQueue::enqueueAll();
        }

        return $uploads['baseurl'] . '/nucleo/css/' . self::variant($name);
    }

    /** Nome della variante appiattita: blocks.<hash>.css → blocks.<hash>.flat.css. */
    private static function flatName(string $name): string
    {
        return substr($name, 0, -4) . '.flat.css';
    }

    /** Il nome della variante dell'interruttore. */
    private static function variant(string $name): string
    {
        return \Nucleo\Runtime\Frontend::cssLayers() ? $name : self::flatName($name);
    }

    /** Percorso della variante corrente del bundle, senza scrivere nulla; null se non è aggiornata o manca su disco. */
    public static function file(): ?string
    {
        $stored = get_option(self::OPTION, []);
        if (!is_array($stored) || !is_string($stored['name'] ?? null) || ($stored['signature'] ?? null) !== self::signature()) {
            return null;
        }
        $file = self::uploads()['basedir'] . '/nucleo/css/' . self::variant(basename($stored['name']));

        return is_file($file) ? $file : null;
    }

    /**
     * Byte della variante corrente del bundle senza scrivere nulla: il file se è aggiornato, altrimenti il CSS calcolato in memoria.
     * Per i controlli di qualità, che girano anche in dry-run.
     */
    public static function bytes(): int
    {
        $file = self::file();
        if ($file !== null) {
            return (int) filesize($file);
        }
        $source = self::concatenate();

        return strlen(self::minify(\Nucleo\Runtime\Frontend::cssLayers() ? $source : \Nucleo\Css\Layers::flatten($source)));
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

    /** Ordine alfabetico del nome blocco (registry->all() è già ordinato). */
    private static function concatenate(): string
    {
        $chunks = [];
        foreach (Services::registry()->all() as $manifest) {
            $style = $manifest->assets['style'] ?? null;
            if (!is_string($style)) {
                continue;
            }
            $file = $manifest->dir . '/' . $style;
            $css = is_file($file) ? file_get_contents($file) : false;
            if ($css === false) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
                throw new RuntimeException(sprintf(/* translators: %s: file path */ __('Block CSS is not readable: %s', 'nucleo'), $file));
            }
            $chunks[] = $css;
        }

        return implode("\n", $chunks);
    }

    private static function minify(string $css): string
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? $css;
        $css = preg_replace('/\s+/', ' ', $css) ?? $css;
        $css = preg_replace('/\s*([{};,])\s*/', '$1', $css) ?? $css;

        return trim($css);
    }

    private static function signature(): string
    {
        $parts = [self::FORMAT];
        foreach (Services::registry()->all() as $manifest) {
            $files = [$manifest->dir . '/block.nucleo.json'];
            $style = $manifest->assets['style'] ?? null;
            if (is_string($style)) {
                $files[] = $manifest->dir . '/' . $style;
            }
            foreach ($files as $file) {
                $parts[] = $file . '@' . (is_file($file) ? (string) filemtime($file) : '-');
            }
        }

        return sha1(implode("\n", $parts));
    }
}
