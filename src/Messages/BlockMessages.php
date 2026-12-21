<?php

declare(strict_types=1);

namespace Nucleo\Messages;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Manifest;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\Registry;

/**
 * Risoluzione dei messaggi di un nodo (docs/contracts/messages.md, «Tre livelli»):
 * content.messages.<chiave>, alias in content, messages del sito, default del renderer.
 */
final class BlockMessages
{
    /** Nome di una chiave di messaggio. */
    public const KEY_RE = '/^[a-z][A-Za-z0-9]{0,40}$/';

    /** Registro di blocks/ fuori da WordPress, letto una volta. */
    private static ?Registry $fallback = null;

    /** Prefisso di un alias che è una chiave di settings invece che di content. */
    public const SETTINGS_ALIAS = 'settings.';

    /**
     * Testi dei livelli 1-3 nella sintassi nuova, senza default; vuoti e alias non traducibili (fromLegacy null) restano fuori.
     * Un alias "settings.<chiave>" si legge da $settings, gli altri da $content.
     * @param array<string,mixed> $content content del nodo
     * @param array<string,string>|null $site messages del sito per questo blocco; null: SiteMessages::all()[blocco]
     * @param array<string,mixed> $settings settings del nodo, per gli alias in settings
     * @return array<string,string>
     */
    public static function overrides(Manifest $manifest, array $content, ?array $site = null, array $settings = []): array
    {
        $site ??= SiteMessages::all()[$manifest->name] ?? [];
        $own = is_array($content['messages'] ?? null) ? $content['messages'] : [];

        $out = [];
        foreach ($manifest->messages as $key => $spec) {
            $text = self::nonEmpty($own[$key] ?? null);
            $alias = $spec['alias'] ?? null;
            if ($text === null && $alias !== null) {
                $raw = str_starts_with($alias, self::SETTINGS_ALIAS)
                    ? self::nonEmpty($settings[substr($alias, strlen(self::SETTINGS_ALIAS))] ?? null)
                    : self::nonEmpty($content[$alias] ?? null);
                // I testi dei moduli tengono la loro sintassi: fromLegacy proteggerebbe le graffe e fill() non le vedrebbe.
                $text = $raw === null || ($spec['syntax'] ?? '') === 'form'
                    ? $raw
                    : self::nonEmpty(MessageTemplate::fromLegacy($raw, $spec['placeholders'], $spec['legacy'] ?? 'text'));
            }
            $text ??= self::nonEmpty($site[$key] ?? null);
            if ($text !== null) {
                $out[$key] = $text;
            }
        }

        return $out;
    }

    /**
     * overrides() compilati: chiave → segmenti. Un testo che non compila resta fuori (vale il default).
     * @param array<string,mixed> $content
     * @param array<string,string>|null $site
     * @param array<string,mixed> $settings
     * @return array<string,list<string|array<string,mixed>>>
     */
    public static function compiled(Manifest $manifest, array $content, ?array $site = null, array $settings = []): array
    {
        $out = [];
        foreach (self::overrides($manifest, $content, $site, $settings) as $key => $text) {
            $spec = $manifest->messages[$key];
            if (($spec['syntax'] ?? '') === 'form') {
                // I testi dei moduli restano con i segnaposto di FormSubmission::fill: sono solo testo.
                $out[$key] = [$text];
                continue;
            }
            try {
                $out[$key] = MessageTemplate::compile($text, $spec['placeholders'], $spec['live'] ?? false);
            } catch (MessageException) {
                // Un testo che non compila resta fuori: vale il default.
            }
        }

        return $out;
    }

    /**
     * Messaggi compilati di un nodo (livelli 1-3, alias in content o in settings), da usare alla compilazione o da
     * mettere nei dati della slot. Vuoto se il blocco non ha messages o nessun livello dà un testo.
     * @return array<string,list<string|array<string,mixed>>>
     */
    public static function forNode(Node $node): array
    {
        $manifest = self::manifest($node->type);
        if ($manifest === null || $manifest->messages === []) {
            return [];
        }

        return self::compiled($manifest, $node->content, null, $node->settings);
    }

    /**
     * Testo del messaggio $key da messaggi compilati (forNode() o i dati della slot), valutato con $values; null se la
     * chiave manca: il chiamante usa il suo testo di serie. Segmenti di solo testo: uniti senza caricare il motore.
     * @param array<string,string|int|float|bool|null> $values
     */
    public static function pick(mixed $messages, string $key, array $values = []): ?string
    {
        $segments = is_array($messages) ? ($messages[$key] ?? null) : null;
        if (!is_array($segments) || !array_is_list($segments)) {
            return null;
        }

        $text = '';
        foreach ($segments as $segment) {
            if (!is_string($segment)) {
                return MessageTemplate::render($segments, $values);
            }
            $text .= $segment;
        }

        return $text;
    }

    /**
     * Testo pronto del messaggio: override compilato e valutato con $values, altrimenti $default (già tradotto,
     * nella sintassi nuova) valutato allo stesso modo. Testo non valido: $default reso com'è.
     * @param array<string,mixed> $content
     * @param array<string,string|int|float|bool|null> $values
     */
    public static function text(string $block, string $key, array $content, string $default, array $values = []): string
    {
        $manifest = self::manifest($block);
        if ($manifest === null) {
            return MessageTemplate::format($default, [], $values);
        }

        $compiled = self::compiled($manifest, $content);
        if (isset($compiled[$key])) {
            return MessageTemplate::render($compiled[$key], $values);
        }

        $placeholders = $manifest->messages[$key]['placeholders'] ?? [];

        return MessageTemplate::format($default, $placeholders, $values);
    }

    /**
     * Errori di content.messages di un nodo: chiave non dichiarata (message_unknown) o testo che non compila.
     * @return list<array{key:string,code:string,message:string,fix:string,allowed:list<string>}>
     */
    public static function errors(Manifest $manifest, mixed $messages): array
    {
        if (!is_array($messages) || ($messages !== [] && array_is_list($messages))) {
            return [[
                'key' => '',
                'code' => 'message_syntax',
                'message' => 'The messages must be an object with one text per message key.',
                'fix' => '',
                'allowed' => [],
            ]];
        }

        $allowed = array_keys($manifest->messages);
        $errors = [];
        foreach ($messages as $key => $text) {
            $name = (string) $key;
            if (!isset($manifest->messages[$name])) {
                $errors[] = [
                    'key' => $name,
                    'code' => 'message_unknown',
                    'message' => sprintf('Message "%s" is not declared by the block.', $name),
                    'fix' => self::nearest($name, $allowed),
                    'allowed' => $allowed,
                ];
                continue;
            }
            if (!is_string($text)) {
                $errors[] = [
                    'key' => $name,
                    'code' => 'message_syntax',
                    'message' => 'The message text must be a string.',
                    'fix' => '',
                    'allowed' => [],
                ];
                continue;
            }
            $spec = $manifest->messages[$name];
            if (($spec['syntax'] ?? '') === 'form') {
                continue;
            }
            try {
                MessageTemplate::compile($text, $spec['placeholders'], $spec['live'] ?? false);
            } catch (MessageException $e) {
                $errors[] = [
                    'key' => $name,
                    'code' => $e->errorCode,
                    'message' => $e->getMessage(),
                    'fix' => $e->fix,
                    'allowed' => $e->allowed,
                ];
            }
        }

        return $errors;
    }

    /** Manifest di un blocco registrato: il registro del plugin o, fuori da WordPress, quello di blocks/. */
    public static function manifest(string $block): ?Manifest
    {
        if (defined('NUCLEO_DIR')) {
            return \Nucleo\Services::registry()->get($block);
        }

        self::$fallback ??= Registry::fromDirectory(dirname(__DIR__, 2) . '/blocks');

        return self::$fallback->get($block);
    }

    /** Il testo se è una stringa con caratteri diversi da spazi, altrimenti null. */
    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Chiave più vicina per distanza di Levenshtein; stringa vuota se non ce ne sono.
     * @param list<string> $allowed
     */
    private static function nearest(string $key, array $allowed): string
    {
        $best = '';
        $distance = PHP_INT_MAX;
        foreach ($allowed as $candidate) {
            $d = levenshtein($key, (string) $candidate);
            if ($d < $distance) {
                $distance = $d;
                $best = (string) $candidate;
            }
        }

        return $best;
    }
}
