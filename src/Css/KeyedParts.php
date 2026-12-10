<?php

declare(strict_types=1);

namespace Nucleo\Css;

defined('ABSPATH') || exit;

/**
 * Parti con chiave: nel manifest un nome "field:*" è un modello, e style.parts "field:email" lo usa.
 * {key} nel selettore del modello diventa la chiave, che deve essere lowercase, cifre, _ o - (max 40).
 */
final class KeyedParts
{
    /** Suffisso del nome di un modello nel manifest. */
    private const MODEL_SUFFIX = ':*';

    /** Segnaposto del selettore del modello sostituito dalla chiave. */
    private const KEY_PLACEHOLDER = '{key}';

    /** Chiave di una parte con chiave; lunghezza e caratteri come negli altri nomi del manifest. */
    private const KEY_PATTERN = '/^[a-z0-9_-]{1,40}$/';

    /**
     * Selettore della parte per il nome dato, o null se il nome non è dichiarato.
     *
     * @param array<string,string> $declared nome della parte (o modello "nome:*") → selettore
     */
    public static function resolve(array $declared, string $name): ?string
    {
        if (array_key_exists($name, $declared) && !str_ends_with($name, self::MODEL_SUFFIX)) {
            return $declared[$name];
        }

        $colon = strpos($name, ':');
        if ($colon === false) {
            return null;
        }

        $model = $declared[substr($name, 0, $colon) . self::MODEL_SUFFIX] ?? null;
        $key = substr($name, $colon + 1);
        if ($model === null || preg_match(self::KEY_PATTERN, $key) !== 1) {
            return null;
        }

        return str_replace(self::KEY_PLACEHOLDER, $key, $model);
    }
}
