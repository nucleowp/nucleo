<?php

declare(strict_types=1);

namespace Nucleo\Sections;

defined('ABSPATH') || exit;

use Nucleo\Expr\ExprException;
use Nucleo\Expr\Legacy\Lit;
use Nucleo\Expr\Legacy\Untranslatable;
use Nucleo\Expr\Parse\Lexer;

/**
 * Riferimenti "param.<nome>" nelle espressioni delle sezioni (docs/contracts/expr-integration.md, decisione 8).
 * Un riferimento è IDENT "param" non preceduto da un punto, poi "." e poi IDENT. Si legge con il Lexer, sui token.
 */
final class ParamExpr
{
    /**
     * Sostituisce ogni "param.<nome>" presente in $byName con "(<testo>)". I nomi assenti restano com'erano.
     * Un'espressione che il Lexer non legge torna invariata: l'errore lo dà la validazione dell'espressione.
     *
     * @param array<string,string> $byName nome => testo dell'espressione che lo sostituisce
     */
    public static function substitute(string $src, array $byName): string
    {
        $out = $src;
        // Dall'ultimo al primo: gli offset dei riferimenti precedenti restano validi.
        foreach (array_reverse(self::refs($src)) as [$start, $end, $name]) {
            if (!array_key_exists($name, $byName)) {
                continue;
            }
            $out = substr($out, 0, $start) . '(' . $byName[$name] . ')' . substr($out, $end);
        }

        return $out;
    }

    /**
     * Nomi citati come "param.<nome>", senza ripetizioni, nell'ordine del testo.
     *
     * @return list<string>
     */
    public static function names(string $src): array
    {
        return array_values(array_unique(array_map(static fn (array $ref): string => $ref[2], self::refs($src))));
    }

    /**
     * Letterale di un valore di parametro: scalare, lista o mappa di scalari. Null se non si scrive come letterale.
     */
    public static function literal(mixed $v): ?string
    {
        if (!is_array($v) && !is_scalar($v) && $v !== null) {
            return null;
        }
        try {
            if (!is_array($v)) {
                return Lit::scalar($v);
            }

            return array_is_list($v) ? Lit::list($v) : Lit::map($v);
        } catch (Untranslatable) {
            return null;
        }
    }

    /**
     * Riferimenti "param.<nome>": [inizio, fine escluso, nome], in ordine di testo. Vuoto se il Lexer non legge l'espressione.
     *
     * @return list<array{0:int,1:int,2:string}>
     */
    private static function refs(string $src): array
    {
        if (!str_contains($src, 'param.')) {
            return [];
        }
        try {
            $tokens = Lexer::tokenize($src);
        } catch (ExprException) {
            return [];
        }

        $refs = [];
        $count = count($tokens);
        for ($i = 0; $i + 2 < $count; $i++) {
            $word = $tokens[$i];
            if ($word->kind !== 'ident' || $word->value !== 'param') {
                continue;
            }
            if ($i > 0 && $tokens[$i - 1]->kind === 'op' && $tokens[$i - 1]->value === '.') {
                continue;
            }
            $dot = $tokens[$i + 1];
            $name = $tokens[$i + 2];
            if ($dot->kind !== 'op' || $dot->value !== '.' || $name->kind !== 'ident') {
                continue;
            }
            $refs[] = [$word->start, $name->end, (string) $name->value];
            $i += 2;
        }

        return $refs;
    }
}
