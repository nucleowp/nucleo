<?php

declare(strict_types=1);

namespace Nucleo\Expr\Eval;

use DateTimeImmutable;
use Nucleo\Expr\DataReader;
use Nucleo\Expr\Entity;
use Nucleo\Expr\Limits;
use Nucleo\Expr\Option;

defined('ABSPATH') || exit;

/**
 * Testo di un valore a runtime (docs/contracts/expr.md, «Valori a runtime»).
 * Dati inattesi diventano testo vuoto, mai eccezioni.
 */
final class Stringify
{
    /** Lunghezza massima in byte di un testo prodotto da funzioni e filtri: oltre, il risultato è null. */
    public const MAX_TEXT = 100000;

    public static function text(mixed $v, ?DataReader $r = null): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? '1' : '';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        if (is_string($v)) {
            return $v;
        }
        if ($v instanceof DateTimeImmutable) {
            return (string) wp_date((string) get_option('date_format'), $v->getTimestamp());
        }
        if ($v instanceof Option) {
            return $v->label;
        }
        if ($v instanceof Entity) {
            return self::entityText($v, $r);
        }
        if (is_array($v) && array_is_list($v)) {
            $texts = [];
            $length = 0;
            $spread = 0;
            foreach ($v as $item) {
                // Gli scalari della lista restano tutti; le entità si leggono solo fino a MAX_SPREAD.
                if ($item instanceof Entity && ++$spread > Limits::MAX_SPREAD) {
                    continue;
                }
                $text = self::text($item, $r);
                if ($text === '') {
                    continue;
                }
                $length += strlen($text) + ($texts === [] ? 0 : strlen(', '));
                if ($length > self::MAX_TEXT) {
                    return '';
                }
                $texts[] = $text;
            }

            return implode(', ', $texts);
        }

        return '';
    }

    /**
     * Toglie i blocchi script e style con il loro contenuto, i tag HTML, e decodifica le entità; senza '<' né '&'
     * restituisce il testo invariato. Tempo lineare: nessuna regex con backtracking.
     */
    public static function plain(string $s): string
    {
        if (strpos($s, '<') === false && strpos($s, '&') === false) {
            return $s;
        }
        $s = self::dropBlocks(self::dropBlocks($s, 'script'), 'style');
        // phpcs:disable WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- wp_strip_all_tags usa una regex quadratica su <script> non chiusi; i blocchi li toglie dropBlocks in tempo lineare.
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = strip_tags($s);
        // phpcs:enable WordPress.WP.AlternativeFunctions.strip_tags_strip_tags

        return trim(self::dropOpeners($s));
    }

    /** Toglie i blocchi <$tag>...</$tag> senza distinguere le maiuscole; un blocco non chiuso arriva fino alla fine. */
    private static function dropBlocks(string $s, string $tag): string
    {
        $out = '';
        $pos = 0;
        while (($open = stripos($s, '<' . $tag, $pos)) !== false) {
            $out .= substr($s, $pos, $open - $pos);
            $close = stripos($s, '</' . $tag, $open);
            if ($close === false) {
                return $out;
            }
            $end = strpos($s, '>', $close);
            if ($end === false) {
                return $out;
            }
            $pos = $end + 1;
        }

        return $out . substr($s, $pos);
    }

    /** Toglie il '<' che resta davanti a una lettera, '/', '!' o '?', così il testo non apre più un tag. */
    private static function dropOpeners(string $s): string
    {
        $out = '';
        $pos = 0;
        while (($lt = strpos($s, '<', $pos)) !== false) {
            $out .= substr($s, $pos, $lt - $pos);
            $next = $s[$lt + 1] ?? '';
            $opens = $next !== '' && (ctype_alpha($next) || in_array($next, ['/', '!', '?'], true));
            if (!$opens) {
                $out .= '<';
            }
            $pos = $lt + 1;
        }

        return $out . substr($s, $pos);
    }

    /** Senza reader un'entità vale ''. Il valore letto dal reader passa da text() senza reader: un'entità restituita vale ''. */
    private static function entityText(Entity $e, ?DataReader $r): string
    {
        $field = match ($e->kind) {
            'post', 'site' => 'title',
            'term', 'user' => 'name',
            'media' => 'url',
            default => '',
        };
        if ($r === null || $field === '') {
            return '';
        }

        return self::text($r->field($e, $field));
    }
}
