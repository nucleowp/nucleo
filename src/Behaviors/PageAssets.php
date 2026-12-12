<?php

declare(strict_types=1);

namespace Nucleo\Behaviors;

defined('ABSPATH') || exit;

use Nucleo\Scripts\SiteScripts;

/** Accoda il runtime dei comportamenti e gli script del sito chiesti dal runtime meta (_nucleo_rt) di un documento. */
final class PageAssets
{
    public const RUNTIME_HANDLE = 'nucleo-behaviors';
    public const API_HANDLE = 'nucleo-api';
    public const SCRIPT_PREFIX = 'nucleo-script-';

    /**
     * Filtro wp_script_attributes: type="module" sugli handle degli script del sito. Registrato da enqueue() solo
     * quando la pagina accoda almeno uno script del sito: nessun aggancio globale.
     */
    public static function register(): void
    {
        // La stessa callback registrata due volte resta una: WordPress la indicizza per identità.
        add_filter('wp_script_attributes', [self::class, 'scriptAttributes']);
    }

    /**
     * Runtime solo se il documento ha comportamenti o almeno uno script del sito attivo e salvato.
     * @param array<string,mixed> $rt runtime meta: chiavi behaviors e siteScripts
     */
    public static function enqueue(array $rt): void
    {
        $scripts = self::activeScripts($rt['siteScripts'] ?? null);
        if (($rt['behaviors'] ?? null) !== true && $scripts === []) {
            return;
        }

        // nucleo.api (ADR-016 §1) è il secondo argomento di ogni script del sito: si carica solo con loro, prima del runtime.
        $deps = [];
        if ($scripts !== []) {
            wp_enqueue_script(self::API_HANDLE, plugins_url('assets/js/api.js', NUCLEO_FILE), [], NUCLEO_VERSION, ['strategy' => 'defer', 'in_footer' => true]);
            $deps = [self::API_HANDLE];
        }
        wp_enqueue_script(self::RUNTIME_HANDLE, plugins_url('assets/js/behaviors.js', NUCLEO_FILE), $deps, NUCLEO_VERSION, ['strategy' => 'defer', 'in_footer' => true]);
        if ($scripts === []) {
            return;
        }

        // L'URL contiene già l'impronta del file: nessuna versione aggiuntiva.
        self::register();
        foreach ($scripts as $name => $url) {
            // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- l'impronta è nel nome del file.
            wp_enqueue_script(self::SCRIPT_PREFIX . $name, $url, [self::RUNTIME_HANDLE], null, ['strategy' => 'defer', 'in_footer' => true]);
        }
    }

    /**
     * @param array<string,string> $attributes
     * @return array<string,string>
     */
    public static function scriptAttributes(array $attributes): array
    {
        $id = $attributes['id'] ?? '';
        if (is_string($id) && str_starts_with($id, self::SCRIPT_PREFIX)) {
            $attributes['type'] = 'module';
        }

        return $attributes;
    }

    /**
     * URL degli script attivi (impostazione accesa) e salvati, per nome. I nomi sconosciuti si saltano.
     * @return array<string,string>
     */
    private static function activeScripts(mixed $names): array
    {
        if (!is_array($names) || $names === [] || !class_exists(SiteScripts::class) || !SiteScripts::enabled()) {
            return [];
        }

        $service = SiteScripts::service();
        $scripts = [];
        foreach (array_unique(array_filter($names, 'is_string')) as $name) {
            $url = $service->url($name);
            if ($url !== null) {
                $scripts[$name] = $url;
            }
        }

        return $scripts;
    }
}
