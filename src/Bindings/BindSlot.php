<?php

declare(strict_types=1);

namespace Nucleo\Bindings;

defined('ABSPATH') || exit;

use Nucleo\Blocks\DynamicRenderer;
use Nucleo\Runtime\Loop;
use Nucleo\Runtime\Viewer;

/**
 * Slot nc/bind: sostituisce i token del nodo con i valori letti nella richiesta.
 * Valore vuoto = fallback. Ogni valore è escapato per il suo uso: testo, URL o HTML sanificato.
 */
final class BindSlot implements DynamicRenderer
{
    public function renderSlot(array $data): string
    {
        $html = $data['html'] ?? null;
        $binds = $data['binds'] ?? null;
        if (!is_string($html) || !is_array($binds)) {
            return '';
        }

        $tokens = [];
        $values = [];
        foreach ($binds as $bind) {
            if (!is_array($bind)) {
                continue;
            }
            $token = $bind['token'] ?? null;
            $fallback = $bind['fallback'] ?? null;
            $escape = $bind['escape'] ?? null;
            if (!is_string($token) || !is_string($fallback) || !is_string($escape)) {
                continue;
            }

            $value = self::resolve($bind);
            if ($value === null) {
                continue;
            }
            if ($value === '') {
                $value = $fallback;
            }

            $tokens[] = $token;
            $values[] = match ($escape) {
                'url' => esc_url($value),
                'html' => wp_kses_post($value),
                default => esc_html($value),
            };
        }

        return str_replace($tokens, $values, $html);
    }

    /**
     * Valore trasformato di un bind (singolo o con parts) per il nodo corrente, senza fallback e senza escape.
     * Null se il bind non è valido. Serve anche ai blocchi che leggono un dato collegato al rendering (nc/calendar).
     *
     * @param array<mixed> $bind
     */
    public static function resolve(array $bind): ?string
    {
        if (is_array($bind['parts'] ?? null)) {
            return self::joinParts($bind);
        }
        if (isset($bind['via'])) {
            return self::onRelated($bind, static fn (): ?string => self::resolve(array_diff_key($bind, ['via' => true])), '');
        }
        $source = $bind['source'] ?? null;
        $field = $bind['field'] ?? null;
        if (!is_string($source) || !is_string($field)) {
            return null;
        }
        // Come in compilazione: con format la data del post si legge grezza.
        if ($source === 'post' && $field === 'date' && is_string($bind['format'] ?? null)) {
            $field = 'date.raw';
        }
        // Trasformazione prima del fallback: un valore vuoto dopo la trasformazione usa il fallback.
        $stored = isset($bind['equals']) || isset($bind['map']) ? self::stored($source, $field) : [];

        return BindTransform::text(BindTransform::apply(self::read($source, $field), $bind, $stored));
    }

    /**
     * Parti di un bind: ognuna si legge e si trasforma come un bind singolo; le vuote si saltano, le altre si uniscono
     * con separator (default " · ").
     *
     * @param array<string,mixed> $bind
     */
    private static function joinParts(array $bind): string
    {
        $texts = [];
        foreach ($bind['parts'] as $part) {
            if (!is_array($part) || !is_string($part['source'] ?? null) || !is_string($part['field'] ?? null)) {
                continue;
            }
            $source = $part['source'];
            $field = $part['field'];
            if ($source === 'post' && $field === 'date' && is_string($part['format'] ?? null)) {
                $field = 'date.raw';
            }
            $text = (string) self::onRelated($part, static function () use ($source, $field, $part): string {
                $stored = isset($part['equals']) || isset($part['map']) ? self::stored($source, $field) : [];

                return BindTransform::text(BindTransform::apply(self::read($source, $field), $part, $stored));
            }, '');
            if ($text !== '') {
                $texts[] = $text;
            }
        }
        $separator = is_string($bind['separator'] ?? null) ? $bind['separator'] : ' · ';

        return implode($separator, $texts);
    }

    /** Sorgenti che leggono un post: solo queste accettano via. */
    public const VIA_SOURCES = ['post', 'nucleo', 'author', 'acf', 'metabox', 'jetengine', 'woo'];

    /**
     * Con via (chiave di una relation): esegue $read con il primo contenuto collegato come post corrente, come in
     * una scheda. Senza contenuto collegato restituisce $empty. Senza via, o con una sorgente che non legge un post,
     * esegue $read e basta.
     *
     * @param array<string,mixed> $spec bind, parte o condizione
     */
    public static function onRelated(array $spec, callable $read, mixed $empty): mixed
    {
        $via = $spec['via'] ?? null;
        if (!is_string($via) || $via === '' || !in_array($spec['source'] ?? null, self::VIA_SOURCES, true)) {
            return $read();
        }
        $related = BindingResolver::relatedPost(Loop::post()->ID ?? get_queried_object_id(), $via);
        if ($related === null) {
            return $empty;
        }
        Loop::push($related);
        try {
            return $read();
        } finally {
            Loop::pop();
        }
    }

    /**
     * Valore di un campo per il nodo corrente: dentro una scheda l'elemento corrente, fuori l'oggetto della richiesta.
     * '' se il valore manca.
     */
    public static function read(string $source, string $field): string
    {
        // Dentro una scheda vale l'elemento corrente; fuori, l'oggetto della richiesta.
        if ($source === 'item') {
            return self::itemValue(Loop::item(), $field) ?? '';
        }
        if ($source === 'user' && Viewer::loggedIn() && !defined('DONOTCACHEPAGE')) {
            // Il dato dell'utente collegato non va nella cache di pagina condivisa.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- costante convenzionale dei plugin di cache.
            define('DONOTCACHEPAGE', true);
        }
        if ($source === 'term') {
            // Dentro una scheda di termini vale il termine della scheda; fuori, il termine interrogato. Mai un post.
            $term = Loop::term() ?? get_queried_object();

            return $term instanceof \WP_Term ? (BindingResolver::value('term', $field, $term->term_id) ?? '') : '';
        }
        $objectId = Loop::post()->ID ?? get_queried_object_id();

        return BindingResolver::value($source, $field, $objectId) ?? '';
    }

    /**
     * Valori salvati, non formattati, di un campo del modello (source nucleo) per il nodo corrente: servono a
     * confrontare un select con il valore dell'opzione. Per le altre source il valore letto.
     *
     * @return list<string>
     */
    public static function stored(string $source, string $field): array
    {
        if ($source !== 'nucleo') {
            return [self::read($source, $field)];
        }

        return BindingResolver::stored(Loop::post()->ID ?? get_queried_object_id(), $field);
    }

    /**
     * Campo dell'elemento corrente; con punti ("sessioni.1.titolo") scende nelle righe annidate, indice da 0.
     *
     * @param array<string,mixed>|null $item
     */
    private static function itemValue(?array $item, string $field): ?string
    {
        $value = $item;
        foreach (explode('.', $field) as $segment) {
            $value = is_array($value) ? ($value[$segment] ?? null) : null;
        }

        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : null;
    }
}
