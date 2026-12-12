<?php

declare(strict_types=1);

namespace Nucleo\Css;

defined('ABSPATH') || exit;

/**
 * Appiattimento del CSS base dei blocchi per i temi senza layer (ADR-015, decisione rivista).
 *
 * I fogli blocks/<blocco>/style.css sono la fonte, stratificati: l'istruzione d'ordine "@layer nc-theme, nc-base;"
 * e le regole dentro "@layer nc-base { … }". Con l'interruttore spento (Frontend::cssLayers()) ogni via di consegna
 * serve lo stesso CSS senza l'istruzione e senza l'involucro: è questa la sola funzione che lo toglie.
 * Non si carica sul frontend: si usa quando si scrive il bundle, si estrae il CSS critico o si legge il catalogo.
 */
final class Layers
{
    /** Layer del CSS base dei blocchi. */
    public const BASE = 'nc-base';

    /**
     * Il CSS senza le istruzioni d'ordine "@layer nc-theme, nc-base;" e con il contenuto di ogni blocco
     * "@layer nc-base { … }" al posto del blocco. Il resto resta identico, compresi gli altri layer.
     */
    public static function flatten(string $css): string
    {
        if (!self::balanced($css)) {
            return $css;
        }

        return self::unwrap($css) ?? $css;
    }

    /** Vero se le graffe fuori da stringhe e commenti sono bilanciate e le stringhe e i commenti sono chiusi. */
    private static function balanced(string $css): bool
    {
        $depth = 0;
        $len = strlen($css);
        for ($i = 0; $i < $len;) {
            $next = self::skipOpaque($css, $i);
            if ($next === null) {
                return false;
            }
            if ($next > $i) {
                $i = $next;
                continue;
            }
            if ($css[$i] === '{') {
                $depth++;
            } elseif ($css[$i] === '}' && --$depth < 0) {
                return false;
            }
            $i++;
        }

        return $depth === 0;
    }

    /** Toglie le istruzioni d'ordine e srotola i blocchi nc-base; null se un blocco non si chiude. */
    private static function unwrap(string $css): ?string
    {
        $out = '';
        $start = 0;
        $len = strlen($css);
        for ($i = 0; $i < $len;) {
            $next = self::skipOpaque($css, $i);
            if ($next === null) {
                return null;
            }
            if ($next > $i) {
                $i = $next;
                continue;
            }
            if ($css[$i] === '@') {
                if (preg_match('/\G@layer\s+nc-theme\s*,\s*nc-base\s*;/', $css, $m, 0, $i) === 1) {
                    $out .= substr($css, $start, $i - $start);
                    $i += strlen($m[0]);
                    $start = $i;
                    continue;
                }
                if (preg_match('/\G@layer\s+' . self::BASE . '\s*\{/', $css, $m, 0, $i) === 1) {
                    $open = $i + strlen($m[0]);
                    $close = self::closing($css, $open);
                    if ($close === null) {
                        return null;
                    }
                    $body = self::unwrap(substr($css, $open, $close - $open));
                    if ($body === null) {
                        return null;
                    }
                    $out .= substr($css, $start, $i - $start) . $body;
                    $i = $close + 1;
                    $start = $i;
                    continue;
                }
            }
            $i++;
        }

        return $out . substr($css, $start);
    }

    /** Indice della graffa di chiusura che bilancia una graffa aperta prima di $from; null se manca. */
    private static function closing(string $css, int $from): ?int
    {
        $depth = 1;
        $len = strlen($css);
        for ($i = $from; $i < $len;) {
            $next = self::skipOpaque($css, $i);
            if ($next === null) {
                return null;
            }
            if ($next > $i) {
                $i = $next;
                continue;
            }
            if ($css[$i] === '{') {
                $depth++;
            } elseif ($css[$i] === '}' && --$depth === 0) {
                return $i;
            }
            $i++;
        }

        return null;
    }

    /**
     * Se a $i inizia una stringa o un commento, l'indice che segue; $i se non c'è nulla da saltare;
     * null se la stringa o il commento non si chiudono.
     */
    private static function skipOpaque(string $css, int $i): ?int
    {
        $c = $css[$i];
        if ($c === '"' || $c === "'") {
            $len = strlen($css);
            for ($j = $i + 1; $j < $len; $j++) {
                if ($css[$j] === '\\') {
                    $j++;
                } elseif ($css[$j] === $c) {
                    return $j + 1;
                }
            }

            return null;
        }
        if ($c === '/' && ($css[$i + 1] ?? '') === '*') {
            $end = strpos($css, '*/', $i + 2);

            return $end === false ? null : $end + 2;
        }

        return $i;
    }
}
