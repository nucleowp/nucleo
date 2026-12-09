<?php

declare(strict_types=1);

namespace Nucleo\Expr\Check;

defined('ABSPATH') || exit;

/** Suggerimenti per le parole sbagliate: il candidato più vicino per distanza di Levenshtein. */
final class Suggest
{
    /**
     * Il candidato più vicino a word, a parità il primo nell'elenco; null se nessuno è abbastanza vicino.
     *
     * @param list<string> $candidates
     */
    public static function closest(string $word, array $candidates): ?string
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;

        foreach ($candidates as $candidate) {
            $distance = levenshtein($word, $candidate);
            if ($distance < $bestDistance) {
                $best = $candidate;
                $bestDistance = $distance;
            }
        }

        if ($best === null || $bestDistance > max(2, intdiv(strlen($word), 3))) {
            return null;
        }

        return $best;
    }
}
