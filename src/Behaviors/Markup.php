<?php

declare(strict_types=1);

namespace Nucleo\Behaviors;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;

/**
 * Comportamenti dichiarati (behaviors) e script del sito (settings.script) nell'HTML compilato.
 * Forme e attributi: docs/contracts/behaviors-e-script.md, sezione 1.
 */
final class Markup
{
    public const TYPES = ['toggle', 'inview', 'scrolled', 'dialog'];
    public const STATE_PATTERN = '/\A[a-z][a-z0-9-]{0,30}\z/';
    public const SCRIPT_PATTERN = '/\A[a-z][a-z0-9-]{0,40}\z/';
    public const THRESHOLDS = [0, 0.1, 0.25, 0.5, 0.75, 1];
    public const TOGGLE_ARIA = ['expanded', 'pressed', 'none'];
    public const SCROLLED_TARGETS = ['self', 'root'];
    public const OFFSET_MAX = 10000;
    public const LABEL_MAX = 120;

    public const MAX = 4;
    public const ANCHOR_PATTERN = '/\A[a-z][a-z0-9-]{0,63}\z/';

    /**
     * Forma normalizzata per data-nc-behaviors: valori di serie risolti, bersaglio tradotto, voci non valide scartate.
     *
     * @param list<array<string,mixed>> $behaviors
     * @return list<array<string,mixed>>
     */
    public static function normalize(array $behaviors): array
    {
        return self::strip(self::entries($behaviors));
    }

    /**
     * Attributi del primo tag del nodo: data-nc-behaviors, data-nc-script, aria-*, role, tabindex, hidden.
     * Un attributo già presente nel tag non si duplica.
     *
     * @return array{html:string,behaviors:bool,script:?string} script: nome valido di settings.script, o null
     */
    public static function apply(Node $node, string $html): array
    {
        $entries = self::entries($node->behaviors);
        $script = self::scriptName($node->settings);
        $first = self::firstTag($html);
        if ($first === null) {
            return ['html' => $html, 'behaviors' => $entries !== [], 'script' => $script];
        }

        $tag = $first['tag'];
        $has = static fn (string $attr): bool => preg_match('/\s' . preg_quote($attr, '/') . '(?=[\s=\/>])/i', $tag) === 1;
        $set = [];
        $put = static function (string $attr, ?string $value = null) use (&$set, $has): void {
            if (!array_key_exists($attr, $set) && !$has($attr)) {
                $set[$attr] = $value;
            }
        };

        if ($entries !== []) {
            $put('data-nc-behaviors', (string) wp_json_encode(self::strip($entries)));
        }
        if ($script !== null) {
            $put('data-nc-script', $script);
        }
        $toggle = self::first($entries, 'toggle');
        if ($toggle !== null && $toggle['aria'] !== 'none') {
            $put($toggle['aria'] === 'pressed' ? 'aria-pressed' : 'aria-expanded', 'false');
            if (is_array($toggle['target']) && isset($toggle['target']['id'])) {
                $put('aria-controls', $toggle['target']['id']);
            }
        }
        if ($toggle !== null && !in_array($first['name'], ['button', 'a', 'summary'], true)) {
            $put('role', 'button');
            $put('tabindex', '0');
        }
        $dialog = self::first($entries, 'dialog');
        if ($dialog !== null) {
            $put('role', 'dialog');
            $put('aria-modal', 'true');
            if (isset($dialog['label'])) {
                $put('aria-label', $dialog['label']);
            }
            if (isset($dialog['labelledBy'])) {
                $put('aria-labelledby', $dialog['labelledBy']);
            }
            $put('hidden');
        }

        $insert = '';
        foreach ($set as $attr => $value) {
            $insert .= ' ' . $attr . ($value === null ? '' : '="' . htmlspecialchars($value, ENT_QUOTES) . '"');
        }
        $html = substr($html, 0, $first['at']) . $insert . substr($html, $first['at']);

        return ['html' => $html, 'behaviors' => $entries !== [], 'script' => $script];
    }

    /**
     * Voci valide, nell'ordine del documento: un tipo diverso da toggle conta una volta sola, al massimo MAX.
     *
     * @param list<mixed> $behaviors
     * @return list<array<string,mixed>>
     */
    private static function entries(array $behaviors): array
    {
        $out = [];
        $seen = [];
        foreach ($behaviors as $raw) {
            $entry = is_array($raw) ? self::entry($raw) : null;
            if ($entry === null) {
                continue;
            }
            if ($entry['type'] !== 'toggle') {
                if (isset($seen[$entry['type']])) {
                    continue;
                }
                $seen[$entry['type']] = true;
            }
            $out[] = $entry;
            if (count($out) === self::MAX) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $raw voce con le chiavi di serie ancora da risolvere; null se non valida
     * @return array<string,mixed>|null
     */
    private static function entry(array $raw): ?array
    {
        return match ($raw['type'] ?? null) {
            'toggle' => self::toggle($raw),
            'inview' => self::inview($raw),
            'scrolled' => self::scrolled($raw),
            'dialog' => self::dialog($raw),
            default => null,
        };
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>|null
     */
    private static function toggle(array $raw): ?array
    {
        $state = self::state($raw, 'open');
        $aria = $raw['aria'] ?? 'expanded';
        $target = self::toggleTarget($raw['target'] ?? 'self');
        $escape = self::flag($raw, 'closeOnEscape', false);
        $outside = self::flag($raw, 'closeOnOutside', false);
        if ($state === null || !in_array($aria, self::TOGGLE_ARIA, true) || $target === false || $escape === null || $outside === null) {
            return null;
        }

        return ['type' => 'toggle', 'state' => $state, 'target' => $target, 'aria' => $aria, 'escape' => $escape, 'outside' => $outside];
    }

    /**
     * Bersaglio in forma normalizzata: null (se stesso), {id}, {closest}. False se non valido.
     *
     * @return array<string,string>|null|false
     */
    private static function toggleTarget(mixed $target): array|null|false
    {
        if ($target === 'self') {
            return null;
        }
        if (!is_array($target)) {
            return false;
        }
        if (isset($target['anchor'])) {
            return is_string($target['anchor']) && preg_match(self::ANCHOR_PATTERN, $target['anchor']) === 1
                ? ['id' => $target['anchor']]
                : false;
        }
        if (!isset($target['closest']) || !is_string($target['closest']) || preg_match(self::STATE_PATTERN, $target['closest']) !== 1) {
            return false;
        }
        $role = $target['role'] ?? null;
        if ($role === null) {
            return ['closest' => '.nc-' . $target['closest']];
        }
        if (!is_string($role) || preg_match(self::STATE_PATTERN, $role) !== 1) {
            return false;
        }

        return ['closest' => '.nc-' . $target['closest'] . '__' . $role];
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>|null
     */
    private static function inview(array $raw): ?array
    {
        $state = self::state($raw, 'inview');
        $once = self::flag($raw, 'once', true);
        $threshold = self::threshold($raw['threshold'] ?? 0.1);
        if ($state === null || $once === null || $threshold === null) {
            return null;
        }

        return ['type' => 'inview', 'state' => $state, 'once' => $once, 'threshold' => $threshold];
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>|null
     */
    private static function scrolled(array $raw): ?array
    {
        $state = self::state($raw, 'scrolled');
        $offset = $raw['offset'] ?? 80;
        $target = $raw['target'] ?? 'self';
        if ($state === null || !is_int($offset) || $offset < 0 || $offset > self::OFFSET_MAX || !in_array($target, self::SCROLLED_TARGETS, true)) {
            return null;
        }

        return ['type' => 'scrolled', 'state' => $state, 'offset' => $offset, 'root' => $target === 'root'];
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>|null
     */
    private static function dialog(array $raw): ?array
    {
        $state = self::state($raw, 'open');
        $outside = self::flag($raw, 'closeOnOutside', true);
        $label = $raw['label'] ?? null;
        $labelledBy = $raw['labelledBy'] ?? null;
        if ($label !== null && (!is_string($label) || preg_match('/\A.{1,' . self::LABEL_MAX . '}\z/su', $label) !== 1)) {
            return null;
        }
        if ($labelledBy !== null && (!is_string($labelledBy) || preg_match(self::ANCHOR_PATTERN, $labelledBy) !== 1)) {
            return null;
        }
        if ($state === null || $outside === null) {
            return null;
        }

        return ['type' => 'dialog', 'state' => $state, 'outside' => $outside, 'label' => $label, 'labelledBy' => $labelledBy];
    }

    /** @param array<string,mixed> $raw */
    private static function state(array $raw, string $default): ?string
    {
        $state = $raw['state'] ?? $default;

        return is_string($state) && preg_match(self::STATE_PATTERN, $state) === 1 ? $state : null;
    }

    /** @param array<string,mixed> $raw */
    private static function flag(array $raw, string $key, bool $default): ?bool
    {
        $value = $raw[$key] ?? $default;

        return is_bool($value) ? $value : null;
    }

    private static function threshold(mixed $value): ?float
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        foreach (self::THRESHOLDS as $allowed) {
            if ((float) $value === (float) $allowed) {
                return (float) $allowed;
            }
        }

        return null;
    }

    /**
     * Voci senza le chiavi che servono solo ad apply() (testi di etichetta del dialogo).
     *
     * @param list<array<string,mixed>> $entries
     * @return list<array<string,mixed>>
     */
    private static function strip(array $entries): array
    {
        return array_map(static fn (array $entry): array => array_diff_key($entry, ['label' => true, 'labelledBy' => true]), $entries);
    }

    /**
     * @param list<array<string,mixed>> $entries
     * @return array<string,mixed>|null
     */
    private static function first(array $entries, string $type): ?array
    {
        foreach ($entries as $entry) {
            if ($entry['type'] === $type) {
                return $entry;
            }
        }

        return null;
    }

    /** @param array<string,mixed> $settings */
    private static function scriptName(array $settings): ?string
    {
        $script = $settings['script'] ?? null;

        return is_string($script) && preg_match(self::SCRIPT_PATTERN, $script) === 1 ? $script : null;
    }

    /**
     * Primo tag di apertura, saltando i commenti degli slot: nome in minuscolo, posizione dopo il nome, tag intero.
     *
     * @return array{name:string,at:int,tag:string}|null
     */
    private static function firstTag(string $html): ?array
    {
        $offset = 0;
        while (preg_match('/<!--.*?-->|<([a-zA-Z][a-zA-Z0-9-]*)/s', $html, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            if (!isset($m[1])) {
                $offset = $m[0][1] + strlen($m[0][0]);
                continue;
            }
            $start = $m[0][1];
            $name = $m[1][0];
            if (preg_match('/\G<[a-zA-Z][a-zA-Z0-9-]*(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $html, $t, 0, $start) !== 1) {
                return null;
            }

            return ['name' => strtolower($name), 'at' => $m[1][1] + strlen($name), 'tag' => $t[0]];
        }

        return null;
    }
}
