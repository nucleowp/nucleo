<?php

declare(strict_types=1);

namespace Nucleo\Blocks;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Core\IconRenderer;
use Nucleo\Messages\BlockMessages;

/**
 * Slot icon di un ruolo dell'anatomia (piano 3.4): l'unico punto che risolve l'icona di un pulsante o di un campo.
 * Il ruolo lo dichiara nel manifest (anatomy.<ruolo>.icon, letto da Registry in Manifest::$icons); il documento lo
 * riempie con settings.icons.<ruolo> = {name, position, only}. Le impostazioni di oggi (*Icon, *IconPosition,
 * *IconOnly) restano come preset. Precedenza, campo per campo: settings.icons.<ruolo>, poi l'impostazione nominata
 * da preset (anche vuota), poi default del manifest.
 */
final class IconSlot
{
    /** Vocabolario delle posizioni: start e end rispetto al testo, inside e outside rispetto al campo. */
    public const POSITIONS = ['start', 'end', 'inside', 'outside'];

    /** Valori di oggi delle impostazioni *IconPosition tradotti nel vocabolario dello slot. */
    public const POSITION_ALIASES = ['before' => 'start', 'after' => 'end'];

    /** Campi di settings.icons.<ruolo>. */
    public const FIELDS = ['name', 'position', 'only'];

    /**
     * Icona risolta del ruolo $role del blocco $type. Senza slot dichiarato: nome vuoto, posizione vuota, only false.
     * @param array<string,mixed> $settings settings del nodo
     * @return array{name:string,position:string,only:bool}
     */
    public static function resolve(string $type, array $settings, string $role): array
    {
        $manifest = BlockMessages::manifest($type);

        return $manifest === null ? self::none() : self::resolveIn($manifest, $settings, $role);
    }

    /**
     * @param array<string,mixed> $settings
     * @return array{name:string,position:string,only:bool}
     */
    public static function resolveIn(Manifest $manifest, array $settings, string $role): array
    {
        $slot = $manifest->icons[$role] ?? null;
        if ($slot === null) {
            return self::none();
        }
        $own = self::own($settings, $role);
        $value = static function (string $field) use ($own, $slot, $settings): mixed {
            if (array_key_exists($field, $own)) {
                return $own[$field];
            }
            $setting = $slot['preset'][$field] ?? null;
            if ($setting !== null && array_key_exists($setting, $settings)) {
                return $settings[$setting];
            }

            return $slot['default'][$field] ?? null;
        };

        $name = $value('name');
        $position = $value('position');
        $position = is_string($position) ? (self::POSITION_ALIASES[$position] ?? $position) : '';
        if (!in_array($position, $slot['positions'], true)) {
            $fallback = $slot['default']['position'] ?? null;
            $position = $fallback ?? ($slot['positions'][0] ?? '');
        }

        return [
            'name' => is_string($name) ? $name : '',
            'position' => $position,
            'only' => $slot['only'] && $value('only') === true,
        ];
    }

    /**
     * Solo settings.icons.<ruolo> del nodo, con i campi del tipo giusto; per i pezzi (ADR-017) che lo sovrappongono
     * all'icona risolta del blocco che li contiene: IconSlot::own($piece, 'submit') + $resolvedOfTheForm.
     * @param array<string,mixed> $settings
     * @return array{name?:string,position?:string,only?:bool}
     */
    public static function own(array $settings, string $role): array
    {
        $icons = $settings['icons'] ?? null;
        $entry = is_array($icons) ? ($icons[$role] ?? null) : null;
        if (!is_array($entry)) {
            return [];
        }
        $out = [];
        if (is_string($entry['name'] ?? null)) {
            $out['name'] = $entry['name'];
        }
        if (is_string($entry['position'] ?? null)) {
            $out['position'] = $entry['position'];
        }
        if (is_bool($entry['only'] ?? null)) {
            $out['only'] = $entry['only'];
        }

        return $out;
    }

    /**
     * Resa dello slot: <span class="$class" aria-hidden="true">SVG</span>; stringa vuota se il nome non ha un SVG
     * (vuoto o sconosciuto). Il nome passa solo dalla lista chiusa di IconRenderer e delle icone del sito.
     */
    public static function span(string $name, string $class): string
    {
        $svg = $name !== '' ? IconRenderer::svg($name) : '';

        return $svg === '' ? '' : '<span class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" aria-hidden="true">' . $svg . '</span>';
    }

    /** @return array{name:string,position:string,only:bool} */
    private static function none(): array
    {
        return ['name' => '', 'position' => '', 'only' => false];
    }
}
