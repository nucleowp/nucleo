<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

use Nucleo\Expr\Eval\Builtins;

defined('ABSPATH') || exit;

/** Correzione dei refusi di una ricerca senza risultati (filters[].fuzzy): parole prese da titoli e termini della collezione. */
final class SearchCorrection
{
    /** Titoli letti al più per un vocabolario, dai più recenti. */
    private const TITLES_MAX = 50000;
    /** Parole sconosciute controllate al più per ricerca: ognuna può costare una ricerca nel sito. */
    private const WORDS_MAX = 5;
    /** Contenuti e termini letti al più per sapere se una parola esiste nel sito. */
    private const KNOWN_MAX = 50;

    /** @var array<string,bool> parola → presente nel sito, per questa richiesta */
    private static array $known = [];

    /**
     * Testo con le parole corrette; "" se non c'è nulla da correggere. Una parola che esiste altrove nel sito resta com'è.
     * @param list<string> $taxonomies tassonomie i cui nomi di termine valgono come i titoli
     */
    public static function correct(string $text, string $postType, array $taxonomies): string
    {
        $vocabulary = null;
        $left = self::WORDS_MAX;
        $fixed = SearchWords::replace($text, static function (string $word) use (&$vocabulary, &$left, $postType, $taxonomies): ?string {
            if ($left < 1) {
                return null;
            }
            $vocabulary ??= self::vocabulary($postType, $taxonomies);
            $candidate = SearchWords::correct($word, $vocabulary);
            if ($candidate === null) {
                return null;
            }
            $left--;

            return self::known($word) ? null : $candidate;
        });

        return $fixed === $text ? '' : $fixed;
    }

    /**
     * Vocabolario in cache: una voce sola per collezione, rifatta quando cambia la versione dei contenuti.
     * @param list<string> $taxonomies
     * @return array<int,array<string,array{0:int,1:string}>>
     */
    private static function vocabulary(string $postType, array $taxonomies): array
    {
        $key = 'nucleo_words_' . md5($postType . '|' . implode(',', $taxonomies));
        $cached = get_transient($key);
        if (is_array($cached) && ($cached['version'] ?? null) === ContentVersion::get() && is_array($cached['words'] ?? null)) {
            return $cached['words'];
        }

        global $wpdb;
        $texts = [];
        if ($postType !== '') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- solo i titoli, senza caricare i contenuti; il vocabolario va in cache qui sotto.
            $texts = $wpdb->get_col($wpdb->prepare(
                "SELECT post_title FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND post_password = '' ORDER BY ID DESC LIMIT %d",
                $postType,
                self::TITLES_MAX,
            ));
        }
        $names = $taxonomies === [] ? [] : get_terms(['taxonomy' => $taxonomies, 'fields' => 'names', 'hide_empty' => true]);
        $words = SearchWords::vocabulary(array_values(array_map('strval', array_merge($texts, is_array($names) ? $names : []))));
        set_transient($key, ['version' => ContentVersion::get(), 'words' => $words], DAY_IN_SECONDS);

        return $words;
    }

    /**
     * Vero se una parola di un contenuto pubblicato o di un termine pubblico del sito comincia così.
     * La ricerca di WordPress trova anche dentro le parole ("chinacea" in "echinacea"): i risultati vanno ricontrollati.
     */
    private static function known(string $word): bool
    {
        return self::$known[$word] ??= self::inPosts($word) || self::inTerms($word);
    }

    private static function inPosts(string $word): bool
    {
        $query = new \WP_Query([
            'post_type' => array_values(array_filter(get_post_types(), [CollectionQuery::class, 'postTypeAllowed'])),
            'post_status' => 'publish',
            'has_password' => false,
            's' => $word,
            'posts_per_page' => self::KNOWN_MAX,
            'orderby' => 'none',
            'no_found_rows' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'ignore_sticky_posts' => true,
        ]);

        foreach ($query->posts ?? [] as $post) {
            if ($post instanceof \WP_Post && self::startsAWord($word, $post->post_title . ' ' . $post->post_excerpt . ' ' . $post->post_content)) {
                return true;
            }
        }

        return false;
    }

    private static function inTerms(string $word): bool
    {
        $taxonomies = array_values(array_filter(get_taxonomies(), [CollectionQuery::class, 'taxonomyAllowed']));
        $found = $taxonomies === [] ? [] : get_terms(['taxonomy' => $taxonomies, 'name__like' => $word, 'fields' => 'names', 'hide_empty' => false, 'number' => self::KNOWN_MAX]);

        return is_array($found) && self::startsAWord($word, implode(' ', array_map('strval', $found)));
    }

    private static function startsAWord(string $word, string $text): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])' . preg_quote(Builtins::foldText($word), '/') . '/u', Builtins::foldText($text)) === 1;
    }

    /** Solo per i test: svuota il memo della richiesta. */
    public static function reset(): void
    {
        self::$known = [];
    }
}
