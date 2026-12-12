<?php

declare(strict_types=1);

namespace Nucleo\Css;

defined('ABSPATH') || exit;

use InvalidArgumentException;
use Nucleo\Schema\Sanitizer;

/**
 * @keyframes del sito, dichiarati in tokens motion.keyframes: nome → passi (from, to, N%) → dichiarazioni.
 * normalize() valida la forma e lancia eccezioni; css() scrive il blocco @keyframes nc-ks-<nome> risolvendo i token.
 */
final class SiteKeyframes
{
    private const MAX_KEYFRAMES = 24;
    private const MAX_STEPS = 12;
    private const MAX_DECLARATIONS = 12;
    /** Il blocco @keyframes di un nome non supera questi byte. */
    private const MAX_BYTES = 2048;
    /** Nome come negli altri token: minuscole, cifre e trattini, al massimo 25 caratteri. */
    private const NAME_PATTERN = '/^[a-z][a-z0-9-]{0,24}$/D';
    /** Passo in percentuale: da 0 a 100 con al massimo due decimali. */
    private const PERCENT_PATTERN = '/^(\d{1,3}(?:\.\d{1,2})?)%$/D';
    /** Riferimento a un token ($gruppo.chiave), risolto da css(). */
    private const TOKEN_PATTERN = '/^\$[a-z]+\.[a-z0-9-]+$/D';

    /**
     * Valida la mappa nome → passi e la restituisce normalizzata. Un valore non valido lancia un'eccezione.
     *
     * @return array<string, array<string, array<string, string|int|float>>>
     */
    public static function normalize(mixed $map): array
    {
        if (!is_array($map) || count($map) > self::MAX_KEYFRAMES) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new InvalidArgumentException(sprintf(/* translators: %d: maximum number of keyframes. */ __('motion.keyframes: expected a map of at most %d keyframes', 'nucleo'), self::MAX_KEYFRAMES));
        }

        $keyframes = [];
        foreach ($map as $name => $steps) {
            if (!is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
                throw new InvalidArgumentException(sprintf(/* translators: %s: keyframes name. */ __('invalid keyframes name: %s (use lowercase letters, digits and -, starting with a letter, at most 25 characters)', 'nucleo'), (string) $name));
            }
            if (in_array($name, Motion::presets(), true)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
                throw new InvalidArgumentException(sprintf(/* translators: %s: keyframes name. */ __('keyframes name %s is a motion preset name', 'nucleo'), $name));
            }
            $keyframes[$name] = self::steps($name, $steps);
            if (strlen(self::css($name, $keyframes[$name], static fn (string $v): string => $v)) > self::MAX_BYTES) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
                throw new InvalidArgumentException(sprintf(/* translators: %s: keyframes name. */ __('keyframes %s: the CSS is larger than 2048 bytes', 'nucleo'), $name));
            }
        }

        return $keyframes;
    }

    /**
     * Blocco @keyframes nc-ks-<nome> con i passi nell'ordine dato. I valori stringa passano da $resolve (i token):
     * una dichiarazione che si risolve in null o non supera Sanitizer::cssValue si scarta, così come un passo vuoto.
     *
     * @param array<string, array<string, string|int|float>> $steps
     * @param callable(string): ?string $resolve
     */
    public static function css(string $name, array $steps, callable $resolve): string
    {
        $body = '';
        foreach ($steps as $step => $declarations) {
            $items = [];
            foreach ($declarations as $property => $value) {
                if (is_string($value)) {
                    $text = $resolve($value);
                    if ($text === null || !Sanitizer::cssValue($text)) {
                        continue;
                    }
                } else {
                    $text = (string) $value;
                }
                $items[] = $property . ':' . $text;
            }
            if ($items !== []) {
                $body .= $step . '{' . implode(';', $items) . '}';
            }
        }

        return $body === '' ? '' : '@keyframes ' . Motion::SITE_PREFIX . $name . '{' . $body . '}';
    }

    /**
     * @return array<string, array<string, string|int|float>>
     */
    private static function steps(string $name, mixed $steps): array
    {
        if (!is_array($steps) || $steps === [] || count($steps) > self::MAX_STEPS) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new InvalidArgumentException(sprintf(/* translators: %s: keyframes name. */ __('keyframes %s: expected 1 to 12 steps', 'nucleo'), $name));
        }

        $out = [];
        foreach ($steps as $step => $declarations) {
            if (!is_string($step) || !self::isStep($step)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
                throw new InvalidArgumentException(sprintf(/* translators: 1: keyframes name, 2: step key. */ __('keyframes %1$s: invalid step %2$s (use from, to or a percentage from 0%% to 100%%)', 'nucleo'), $name, (string) $step));
            }
            $out[$step] = self::declarations($name, $step, $declarations);
        }

        return $out;
    }

    /**
     * @return array<string, string|int|float>
     */
    private static function declarations(string $name, string $step, mixed $declarations): array
    {
        if (!is_array($declarations) || $declarations === [] || count($declarations) > self::MAX_DECLARATIONS) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new InvalidArgumentException(sprintf(/* translators: 1: keyframes name, 2: step key. */ __('keyframes %1$s, step %2$s: expected 1 to 12 declarations', 'nucleo'), $name, $step));
        }

        $out = [];
        foreach ($declarations as $property => $value) {
            if (!is_string($property) || !self::isProperty($property)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
                throw new InvalidArgumentException(sprintf(/* translators: 1: keyframes name, 2: CSS property name. */ __('keyframes %1$s: property not allowed: %2$s', 'nucleo'), $name, (string) $property));
            }
            if (!self::isValue($value)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
                throw new InvalidArgumentException(sprintf(/* translators: 1: keyframes name, 2: CSS property name. */ __('keyframes %1$s: invalid value for %2$s', 'nucleo'), $name, $property));
            }
            $out[$property] = $value;
        }

        return $out;
    }

    /** from, to oppure una percentuale da 0% a 100%. */
    private static function isStep(string $step): bool
    {
        if ($step === 'from' || $step === 'to') {
            return true;
        }

        return preg_match(self::PERCENT_PATTERN, $step, $m) === 1 && (float) $m[1] <= 100;
    }

    /** Proprietà standard o custom property no: mai --nome, all, animation* o transition*. */
    private static function isProperty(string $property): bool
    {
        return CustomRules::isProperty($property)
            && !str_starts_with($property, '--')
            && $property !== 'all'
            && !str_starts_with($property, 'animation')
            && !str_starts_with($property, 'transition');
    }

    /** Numero finito, riferimento a un token o stringa che passa Sanitizer::cssValue. */
    private static function isValue(mixed $value): bool
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value);
        }
        if (!is_string($value)) {
            return false;
        }

        return preg_match(self::TOKEN_PATTERN, $value) === 1 || Sanitizer::cssValue($value);
    }
}
