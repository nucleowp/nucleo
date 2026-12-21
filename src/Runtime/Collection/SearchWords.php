<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

use Nucleo\Expr\Eval\Builtins;

defined('ABSPATH') || exit;

/** Parole dei titoli per la correzione dei refusi di una ricerca: vocabolario, parola vicina, sostituzione nel testo. */
final class SearchWords
{
    /** Parola confrontabile dopo il ripiegamento: sole lettere latine a-z. */
    private const PATTERN = '/\A[a-z]{4,40}\z/';
    /** Sotto questa lunghezza la parola cercata resta com'è: con 4 lettere un errore porta spesso a un'altra parola giusta. */
    private const MIN_LENGTH = 5;
    /** Da questa lunghezza anche l'iniziale può essere sbagliata. */
    private const MIN_LENGTH_INITIAL = 6;

    /**
     * Lunghezza della parola ripiegata → parola ripiegata → [occorrenze, prima forma in minuscolo con accenti].
     * @param list<string> $texts
     * @return array<int,array<string,array{0:int,1:string}>>
     */
    public static function vocabulary(array $texts): array
    {
        $vocabulary = [];
        foreach ($texts as $text) {
            $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($words as $word) {
                $folded = Builtins::foldText($word);
                if (preg_match(self::PATTERN, $folded) !== 1) {
                    continue;
                }
                $length = strlen($folded);
                if (!isset($vocabulary[$length][$folded])) {
                    $vocabulary[$length][$folded] = [0, mb_strtolower($word, 'UTF-8')];
                }
                $vocabulary[$length][$folded][0]++;
            }
        }

        return $vocabulary;
    }

    /**
     * Forma con accenti della parola del vocabolario più vicina; null se nessuna è nel limite o la parola è già nel vocabolario.
     * @param array<int,array<string,array{0:int,1:string}>> $vocabulary
     */
    public static function correct(string $word, array $vocabulary): ?string
    {
        $folded = Builtins::foldText($word);
        $length = strlen($folded);
        if ($length < self::MIN_LENGTH || preg_match(self::PATTERN, $folded) !== 1 || isset($vocabulary[$length][$folded])) {
            return null;
        }

        // Refusi ammessi: uno per le parole corte, due dalle 8 lettere in su.
        $found = self::closest($folded, $vocabulary, $length <= 7 ? 1 : 2, true);
        // Un'iniziale diversa vale solo senza parole vicine con la stessa iniziale, e con un errore solo.
        if ($found === null && $length >= self::MIN_LENGTH_INITIAL) {
            $found = self::closest($folded, $vocabulary, 1, false);
        }

        return $found;
    }

    /** @param array<int,array<string,array{0:int,1:string}>> $vocabulary */
    private static function closest(string $folded, array $vocabulary, int $allowed, bool $sameInitial): ?string
    {
        $length = strlen($folded);
        $best = null;
        // Solo le lunghezze entro la distanza ammessa.
        for ($candidateLength = $length - $allowed; $candidateLength <= $length + $allowed; $candidateLength++) {
            foreach ($vocabulary[$candidateLength] ?? [] as $candidate => [$occurrences, $form]) {
                if (($candidate[0] === $folded[0]) !== $sameInitial) {
                    continue;
                }
                $distance = self::distance($folded, $candidate);
                if ($distance > $allowed) {
                    continue;
                }
                // Distanza minore, poi più occorrenze, poi ordine alfabetico.
                if (
                    $best === null
                    || $distance < $best[0]
                    || ($distance === $best[0] && $occurrences > $best[1])
                    || ($distance === $best[0] && $occurrences === $best[1] && strcmp($candidate, $best[2]) < 0)
                ) {
                    $best = [$distance, $occurrences, $candidate, $form];
                }
            }
        }

        return $best[3] ?? null;
    }

    /**
     * Sostituisce ogni parola con $correct; le parole precedute da "-" a inizio testo o dopo uno spazio non vanno corrette.
     * @param callable(string): ?string $correct
     */
    public static function replace(string $text, callable $correct): string
    {
        if (preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            return $text;
        }

        $out = '';
        $pos = 0;
        foreach ($matches[0] as [$word, $at]) {
            $out .= substr($text, $pos, $at - $pos);
            $pos = $at + strlen($word);
            // Esclusione di WordPress: "-parola" all'inizio o dopo uno spazio.
            $excluded = $at > 0 && $text[$at - 1] === '-' && ($at === 1 || $text[$at - 2] === ' ');
            $out .= $excluded ? $word : ($correct($word) ?? $word);
        }

        return $out . substr($text, $pos);
    }

    /** Levenshtein, ma lo scambio di due lettere vicine conta 1. */
    private static function distance(string $a, string $b): int
    {
        if (strlen($a) === strlen($b)) {
            $n = strlen($a);
            $i = 0;
            while ($i < $n && $a[$i] === $b[$i]) {
                $i++;
            }
            if ($i + 1 < $n && $a[$i] === $b[$i + 1] && $a[$i + 1] === $b[$i] && substr($a, $i + 2) === substr($b, $i + 2)) {
                return 1;
            }
        }

        return levenshtein($a, $b);
    }
}
