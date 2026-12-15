<?php

declare(strict_types=1);

namespace Nucleo\Bindings;

defined('ABSPATH') || exit;

use Nucleo\Content\FieldValues;
use Nucleo\Content\ModelRepository;
use Nucleo\Runtime\Collection\CollectionQuery;
use Nucleo\Abilities\Preview;
use Nucleo\Runtime\Loop;
use Nucleo\Runtime\Persona;
use Nucleo\Runtime\Slots;
use Nucleo\Runtime\Viewer;
use WC_Product;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Legge il valore di un bind dal contesto WordPress. Restituisce null se il valore manca o non è scalare.
 * Per term il secondo parametro è il term_id interrogato; per user si legge l'utente corrente.
 */
final class BindingResolver
{
    /** Parti di un allegato del campo file: "campo.url", "campo.name", "campo.size", "campo.ext". */
    private const FILE_PARTS = ['url', 'name', 'size', 'ext'];

    public static function value(string $source, string $field, int $postId): ?string
    {
        if (!self::metaReadable($source, $field, $postId)) {
            return null;
        }
        if (self::hiddenWhenLocked($source, $field) && self::locked($postId)) {
            return null;
        }

        return match ($source) {
            'post' => self::post($field, $postId),
            'site' => self::site($field),
            'author' => self::author($field, $postId),
            'metabox' => self::metabox($field, $postId),
            'jetengine' => self::jetengine($field, $postId),
            'acf' => self::acf($field, $postId),
            'nucleo' => self::nucleo($field, $postId),
            'term' => self::term($field, $postId),
            'user' => self::user($field),
            'woo' => self::woo($field, $postId),
            'query' => self::query($field),
            default => null,
        };
    }

    /**
     * Una scheda ripete il bind su post di altri autori: lì una chiave meta protetta ("_...") si legge solo
     * se l'utente corrente può modificare quel post. Fuori dalle schede il bind legge il post del documento,
     * già controllato da chi apre l'anteprima (contextPostId richiede edit_post).
     */
    public static function metaReadable(string $source, string $field, int $postId): bool
    {
        $key = match ($source) {
            'post' => str_starts_with($field, 'meta:') ? substr($field, 5) : null,
            'metabox', 'jetengine', 'acf' => $field,
            default => null,
        };
        if ($key === null || !Loop::active() || !is_protected_meta($key, 'post')) {
            return true;
        }

        return current_user_can('edit_post', $postId);
    }

    /** Post con password non sbloccata per il visitatore: il suo modello e il suo contenuto non si leggono. */
    private static function locked(int $postId): bool
    {
        $post = get_post($postId);

        return $post instanceof WP_Post && post_password_required($post);
    }

    /** Su un post protetto restano id, titolo, url, data e immagine; il resto (modello, meta, testo) no. */
    private static function hiddenWhenLocked(string $source, string $field): bool
    {
        if (in_array($source, ['nucleo', 'acf', 'metabox', 'jetengine', 'woo'], true)) {
            return true;
        }

        return $source === 'post' && (in_array($field, ['content', 'excerpt'], true) || str_starts_with($field, 'meta:'));
    }

    private static function post(string $field, int $postId): ?string
    {
        if (str_starts_with($field, 'meta:')) {
            return self::scalar(get_post_meta($postId, substr($field, 5), true));
        }
        if (str_starts_with($field, 'tax:')) {
            return self::postTerms(substr($field, 4), $postId);
        }

        return match ($field) {
            // id e slug servono a comporre link, per esempio ?<prefisso>_<filtro>=<id> verso una collection filtrata.
            'id' => get_post($postId) instanceof \WP_Post ? (string) $postId : null,
            'slug' => self::scalar(get_post_field('post_name', $postId)),
            'title' => self::scalar(get_the_title($postId)),
            'excerpt' => self::scalar(get_the_excerpt($postId)),
            'date' => self::scalar(get_the_date('', $postId)),
            // Data grezza Y-m-d: il bind con format la formatta (BindTransform); il bind senza format usa 'date'.
            'date.raw' => self::scalar(get_the_date('Y-m-d', $postId)),
            'url' => self::scalar(get_permalink($postId)),
            'image' => self::scalar(get_the_post_thumbnail_url($postId, 'large')),
            'image.alt' => self::thumbnailAlt($postId),
            default => null,
        };
    }

    /** Nomi dei termini del post uniti da ", "; null se non ce ne sono o la tassonomia non è visibile. */
    private static function postTerms(string $taxonomy, int $postId): ?string
    {
        if (!is_taxonomy_viewable($taxonomy)) {
            return null;
        }
        $terms = get_the_terms($postId, $taxonomy);
        if (!is_array($terms) || $terms === []) {
            return null;
        }

        return implode(', ', array_map(static fn (WP_Term $term): string => $term->name, $terms));
    }

    /** Alt dell'immagine in evidenza; null se il post non ne ha una. */
    private static function thumbnailAlt(int $postId): ?string
    {
        $id = (int) get_post_thumbnail_id($postId);
        if ($id <= 0) {
            return null;
        }

        return self::scalar(get_post_meta($id, '_wp_attachment_image_alt', true));
    }

    /** Testo alternativo dell'allegato di un campo immagine; testo vuoto se l'allegato non ha alt. */
    private static function imageAlt(mixed $raw): ?string
    {
        if (!is_numeric($raw) || (int) $raw <= 0) {
            return null;
        }

        return self::scalar(get_post_meta((int) $raw, '_wp_attachment_image_alt', true));
    }

    private static function site(string $field): ?string
    {
        return match ($field) {
            'name' => self::scalar(get_bloginfo('name')),
            'description' => self::scalar(get_bloginfo('description')),
            'url' => self::scalar(home_url('/')),
            default => null,
        };
    }

    private static function author(string $field, int $postId): ?string
    {
        $post = get_post($postId);
        if (!$post instanceof WP_Post) {
            return null;
        }
        $authorId = (int) $post->post_author;

        return match ($field) {
            'name' => self::scalar(get_the_author_meta('display_name', $authorId)),
            'bio' => self::scalar(get_the_author_meta('description', $authorId)),
            'url' => self::scalar(get_author_posts_url($authorId)),
            default => null,
        };
    }

    private static function metabox(string $field, int $postId): ?string
    {
        if (function_exists('rwmb_meta')) {
            return self::scalar(rwmb_meta($field, [], $postId));
        }

        return self::scalar(get_post_meta($postId, $field, true));
    }

    /** JetEngine salva i campi come meta del post: si legge la chiave così com'è. */
    private static function jetengine(string $field, int $postId): ?string
    {
        return self::scalar(get_post_meta($postId, $field, true));
    }

    private static function acf(string $field, int $postId): ?string
    {
        if (!function_exists('get_field')) {
            return self::scalar(get_post_meta($postId, $field, true));
        }
        $value = get_field($field, $postId);
        if (is_array($value) && isset($value['url'])) {
            return self::scalar($value['url']);
        }

        return self::scalar($value);
    }

    private static function term(string $field, int $termId): ?string
    {
        $term = get_term($termId);
        if (!$term instanceof WP_Term) {
            return null;
        }

        if (str_starts_with($field, 'counts.')) {
            // Contenuti di un solo tipo collegati al termine; count di WordPress li somma tutti.
            $type = substr($field, 7);

            return CollectionQuery::postTypeAllowed($type) ? (string) TermCounts::count($term->term_id, $term->taxonomy, $type) : null;
        }

        return match ($field) {
            'name' => self::scalar($term->name),
            'description' => self::scalar($term->description),
            'url' => self::scalar(get_term_link($term)),
            'slug' => self::scalar($term->slug),
            'count' => (string) $term->count,
            default => self::termField($term, $field),
        };
    }

    /**
     * Campo del modello sulla tassonomia del termine: null se non esiste o non ha un valore salvato.
     * Come per i post, <immagine>.alt è il testo alternativo e <file>.<parte> una parte del file.
     */
    private static function termField(WP_Term $term, string $field): ?string
    {
        $parts = explode('.', $field, 2);
        $key = $parts[0];
        $rest = $parts[1] ?? null;
        foreach (FieldValues::fieldsFor(['taxonomy' => $term->taxonomy]) as $def) {
            if (($def['key'] ?? null) !== $key) {
                continue;
            }
            if (!metadata_exists('term', $term->term_id, $key)) {
                return null;
            }
            $raw = get_term_meta($term->term_id, $key, true);

            // Il modello è già validato: ogni campo ha key, type e label.
            /** @var array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>, fields?: list<array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>}>} $def */
            if ($rest === null) {
                return self::nucleoValue($def, $raw);
            }
            if ($def['type'] === 'image' && $rest === 'alt') {
                return self::imageAlt($raw);
            }

            return $def['type'] === 'file' ? self::fileValue($raw, $rest) : null;
        }

        return null;
    }

    /**
     * Utente collegato: campi del profilo e meta registrati. I link di accesso valgono anche da disconnesso.
     * Mai un altro utente, mai password, token o capacità.
     */
    private static function user(string $field): ?string
    {
        if (str_starts_with($field, 'meta:')) {
            return self::userMeta(substr($field, 5));
        }

        return match ($field) {
            'loginUrl' => self::scalar(wp_login_url(self::currentUrl())),
            'registerUrl' => get_option('users_can_register') ? self::scalar(wp_registration_url()) : null,
            'lostPasswordUrl' => self::scalar(wp_lostpassword_url(self::currentUrl())),
            default => self::connectedUser($field),
        };
    }

    private static function connectedUser(string $field): ?string
    {
        $user = Viewer::user();
        if ($user === null || $user->ID === 0) {
            return null;
        }

        return match ($field) {
            'name' => self::scalar($user->display_name),
            'firstName' => self::scalar($user->first_name),
            'lastName' => self::scalar($user->last_name),
            'email' => self::scalar($user->user_email),
            'avatar' => self::scalar(get_avatar_url($user->ID)),
            'role' => self::scalar(array_values($user->roles)[0] ?? null),
            'logoutUrl' => self::scalar(Viewer::simulated() ? self::previewLogoutUrl() : wp_logout_url(self::currentUrl())),
            default => null,
        };
    }

    /**
     * Uscita nell'anteprima con un utente simulato: la stessa anteprima vista da un anonimo. Il link vero porterebbe
     * alla conferma di uscita di WordPress con un nonce dell'utente 0. Null senza un documento modificabile.
     */
    private static function previewLogoutUrl(): ?string
    {
        $doc = Slots::document();
        $requester = Viewer::requesterId();
        if ($doc < 1 || $requester < 1 || !user_can($requester, 'edit_post', $doc)) {
            return null;
        }

        return Preview::signedUrl(Preview::issue($doc, 1800, Persona::anonymous(), $requester), $doc);
    }

    /** Meta dell'utente collegato, solo se registrato con show_in_rest e non protetto; altrimenti null. */
    private static function userMeta(string $key): ?string
    {
        $user = Viewer::user();
        $registered = get_registered_meta_keys('user');
        if (
            $user === null
            || $user->ID === 0
            || empty($registered[$key]['show_in_rest'])
            || is_protected_meta($key, 'user')
            || $key === 'session_tokens'
            || str_ends_with($key, 'capabilities')
        ) {
            return null;
        }

        return self::scalar(get_user_meta($user->ID, $key, true));
    }

    /**
     * URL della richiesta corrente: schema e host dalla home del sito (mai dall'header Host), percorso dalla richiesta.
     * wp_validate_redirect scarta comunque un risultato non sicuro.
     */
    private static function currentUrl(): string
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
        $parts = wp_parse_url(home_url('/'));
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path = '/' . ltrim($uri, '/');

        return wp_validate_redirect($origin . $path, home_url('/'));
    }

    /** Campi del prodotto WooCommerce del post: null senza WooCommerce o se il post non è un prodotto. */
    private static function woo(string $field, int $postId): ?string
    {
        if (!function_exists('wc_get_product')) {
            return null;
        }
        $product = wc_get_product($postId);
        if (!$product instanceof WC_Product) {
            return null;
        }

        return match ($field) {
            'price' => self::wooPrice($product->get_price()),
            'regular_price' => self::wooPrice($product->get_regular_price()),
            'sale_price' => self::wooPrice($product->get_sale_price()),
            'sku' => self::scalar($product->get_sku()),
            'stock_status' => self::scalar($product->get_stock_status()),
            'rating' => self::scalar($product->get_average_rating()),
            default => null,
        };
    }

    /** Prezzo formattato con wc_price, senza markup HTML; il prezzo vuoto o non numerico non ha testo. */
    private static function wooPrice(string $value): ?string
    {
        if ($value === '' || !is_numeric($value)) {
            return null;
        }

        return html_entity_decode(wp_strip_all_tags(wc_price((float) $value)), ENT_QUOTES, 'UTF-8');
    }

    /** Query principale della richiesta: ricerca, risultati totali e pagina corrente. */
    private static function query(string $field): ?string
    {
        return match ($field) {
            'search' => self::scalar(get_search_query(false)),
            'found' => self::foundPosts(),
            'page' => (string) max(1, (int) get_query_var('paged'), (int) get_query_var('page')),
            default => null,
        };
    }

    private static function foundPosts(): ?string
    {
        global $wp_query;
        if (!$wp_query instanceof WP_Query) {
            return null;
        }

        return (string) (int) $wp_query->found_posts;
    }

    /**
     * Campo del modello dei contenuti: "chiave", "ripetitore.indice.sottocampo" (indice da 0) o, per un ripetitore
     * annidato, "ripetitore.indice.sottoripetitore.indice.sottocampo". Un campo file accetta in coda la parte (".url").
     */
    private static function nucleo(string $field, int $postId): ?string
    {
        // refs:<tipo>.<campo>: quanti contenuti del tipo citano il contenuto corrente (docs/21, sezione 2).
        if (str_starts_with($field, RefCounts::PREFIX)) {
            $ref = RefCounts::parse($field);
            if ($ref === null || !CollectionQuery::postTypeAllowed($ref[0])) {
                return null;
            }

            return (string) RefCounts::count($ref[0], $ref[1], $postId);
        }

        // <chiave>.count: righe del ripetitore o elementi pubblicati della relation.
        if (str_ends_with($field, '.count')) {
            $base = substr($field, 0, -6);
            $count = self::rowCount($postId, $base) ?? self::relationCount($postId, $base);
            if ($count === null) {
                // Ripetitore o relation del modello mai salvati: zero elementi, così il plurale usa la forma zero.
                $postType = get_post_type($postId);
                $def = $postType === false ? null : self::modelField($postType, $base);
                $count = $def !== null && in_array($def['type'], ['repeater', 'relation'], true) ? 0 : null;
            }

            return $count === null ? null : (string) $count;
        }

        $found = self::locate($postId, $field);
        if ($found === null) {
            return null;
        }
        [$def, $raw, $rest] = $found;

        if ($rest === []) {
            return self::nucleoValue($def, $raw);
        }

        if (count($rest) !== 1) {
            return null;
        }
        if ($def['type'] === 'image' && $rest[0] === 'alt') {
            return self::imageAlt($raw);
        }

        return $def['type'] === 'file' ? self::fileValue($raw, $rest[0]) : null;
    }

    /**
     * Definizione e valore grezzo del campo indicato dal percorso, più le parti che restano (la parte di un file).
     * Ogni coppia indice.sottocampo scende di un livello nelle righe. Null se il campo, la riga o il sottocampo mancano.
     *
     * @return array{0: array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>, fields?: list<array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>}>}, 1: mixed, 2: list<string>}|null
     */
    private static function locate(int $postId, string $field): ?array
    {
        if (self::locked($postId)) {
            return null;
        }
        $postType = get_post_type($postId);
        if ($postType === false) {
            return null;
        }

        $parts = explode('.', $field);
        $def = self::modelField($postType, $parts[0]);
        if ($def === null || !metadata_exists('post', $postId, $parts[0])) {
            return null;
        }
        $raw = get_post_meta($postId, $parts[0], true);

        $rest = array_slice($parts, 1);
        while (count($rest) >= 2 && $def['type'] === 'repeater' && ctype_digit($rest[0])) {
            $row = is_array($raw) ? ($raw[(int) $rest[0]] ?? null) : null;
            $sub = self::subField($def, $rest[1]);
            if ($sub === null || !is_array($row) || !array_key_exists($rest[1], $row)) {
                return null;
            }
            $def = $sub;
            $raw = $row[$rest[1]];
            $rest = array_slice($rest, 2);
        }

        return [$def, $raw, $rest];
    }

    /**
     * Righe di un ripetitore del modello: ogni riga è sottocampo → testo, come nucleoValue. Un sottoripetitore dà
     * la lista delle sue righe, nella stessa forma: la legge un nc/repeater dentro la riga. Null se il campo non è
     * un ripetitore del tipo del post; [] se il campo non ha righe.
     *
     * @return list<array<string,mixed>>|null
     */
    public static function rows(int $postId, string $field): ?array
    {
        if (self::locked($postId)) {
            return [];
        }
        $postType = get_post_type($postId);
        if ($postType === false) {
            return null;
        }

        $def = self::modelField($postType, $field);
        if ($def === null || $def['type'] !== 'repeater') {
            return null;
        }

        $raw = get_post_meta($postId, $field, true);
        if (!is_array($raw)) {
            return [];
        }
        self::primeRows($def, $raw);

        return self::rowCells($def, $raw);
    }

    /**
     * @param array<string,mixed> $def ripetitore
     * @param array<mixed> $raw righe salvate
     * @return list<array<string,mixed>>
     */
    private static function rowCells(array $def, array $raw): array
    {
        $rows = [];
        foreach (array_values($raw) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cells = [];
            foreach ($def['fields'] ?? [] as $sub) {
                $value = $row[$sub['key']] ?? null;
                if ($sub['type'] === 'repeater') {
                    $cells[$sub['key']] = is_array($value) ? self::rowCells($sub, $value) : [];
                    continue;
                }
                $cells[$sub['key']] = self::nucleoValue($sub, $value) ?? '';
                if ($sub['type'] !== 'file') {
                    continue;
                }
                foreach (self::FILE_PARTS as $part) {
                    $cells[$sub['key'] . '.' . $part] = self::fileValue($value, $part) ?? '';
                }
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    /**
     * @return array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>, fields?: list<array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>}>}|null
     */
    private static function modelField(string $postType, string $key): ?array
    {
        foreach (ModelRepository::model()['fieldGroups'] as $group) {
            if (($group['location']['postType'] ?? null) !== $postType) {
                continue;
            }
            foreach ($group['fields'] as $field) {
                if ($field['key'] === $key) {
                    return $field;
                }
            }
        }

        return null;
    }

    /**
     * @param array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>, fields?: list<array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>}>} $def
     * @return array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>}|null
     */
    private static function subField(array $def, string $key): ?array
    {
        foreach ($def['fields'] ?? [] as $sub) {
            if ($sub['key'] === $key) {
                return $sub;
            }
        }

        return null;
    }

    /**
     * Testo di un campo del modello. Il ripetitore intero non ha testo: si legge per sottocampo.
     *
     * @param array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>, fields?: list<array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>}>} $def
     */
    private static function nucleoValue(array $def, mixed $raw): ?string
    {
        return match ($def['type']) {
            'boolean' => $raw ? '1' : '',
            'image' => is_numeric($raw) ? self::scalar(wp_get_attachment_url((int) $raw)) : null,
            'file' => self::fileValue($raw, 'url'),
            'relation' => self::relationTitle(is_array($raw) ? (array_values($raw)[0] ?? null) : $raw),
            'select' => self::selectLabels($def, $raw),
            'repeater' => null,
            default => self::scalar($raw),
        };
    }

    /**
     * Valori salvati di un campo del modello, non formattati: il valore di un select (non l'etichetta), ogni valore
     * se il campo è multiplo, '1' o '' per un booleano. Segue i percorsi dei ripetitori ("rip.0.sotto"). [] se manca.
     *
     * @return list<string>
     */
    public static function stored(int $postId, string $field): array
    {
        if (self::locked($postId)) {
            return [];
        }
        $found = self::locate($postId, $field);
        if ($found === null && !str_contains($field, '.')) {
            // Booleano mai salvato: vale falso (''), come nei filtri where.
            $def = self::modelField((string) get_post_type($postId), $field);

            return ($def['type'] ?? null) === 'boolean' ? [''] : [];
        }
        if ($found === null || $found[2] !== []) {
            return [];
        }
        if ($found[0]['type'] === 'boolean') {
            return [in_array($found[1], [true, 1, '1'], true) ? '1' : ''];
        }
        $values = [];
        foreach (is_array($found[1]) ? $found[1] : [$found[1]] as $value) {
            if (is_string($value) || is_int($value) || is_float($value)) {
                $values[] = (string) $value;
            }
        }

        return $values;
    }

    /**
     * Numero di righe di un ripetitore senza formattare i valori, anche di un sottoripetitore
     * ("programma.0.relatori"); null se il percorso non porta a un ripetitore del tipo del post o non esiste.
     */
    public static function rowCount(int $postId, string $field): ?int
    {
        if (self::locked($postId)) {
            return 0;
        }
        $found = self::locate($postId, $field);
        if ($found === null || $found[0]['type'] !== 'repeater' || $found[2] !== []) {
            return null;
        }

        return is_array($found[1]) ? count(array_filter($found[1], 'is_array')) : 0;
    }

    /**
     * Primo contenuto collegato da una relation del post (bind con via): pubblicato, senza password, di un tipo
     * che un elenco può mostrare. Null se la relation manca, è vuota o non ha contenuti visibili.
     */
    public static function relatedPost(int $postId, string $via): ?\WP_Post
    {
        $found = $postId > 0 ? self::locate($postId, $via) : null;
        if ($found === null || $found[0]['type'] !== 'relation' || $found[2] !== []) {
            return null;
        }
        foreach (is_array($found[1]) ? $found[1] : [$found[1]] as $id) {
            $post = is_numeric($id) && (int) $id > 0 ? get_post((int) $id) : null;
            if (
                $post instanceof \WP_Post && $post->post_status === 'publish' && $post->post_password === ''
                && \Nucleo\Runtime\Collection\CollectionQuery::postTypeAllowed($post->post_type)
            ) {
                return $post;
            }
        }

        return null;
    }

    /**
     * Numero di elementi pubblicati di una relation; null se il campo non è una relation o non esiste.
     * Come relationTitle, le bozze e i post privati non si contano.
     */
    private static function relationCount(int $postId, string $field): ?int
    {
        $found = self::locate($postId, $field);
        if ($found === null || $found[0]['type'] !== 'relation' || $found[2] !== []) {
            return null;
        }

        $count = 0;
        foreach (is_array($found[1]) ? $found[1] : [$found[1]] as $id) {
            if (is_numeric($id) && (int) $id > 0 && get_post_status((int) $id) === 'publish') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Carica in una volta i post citati dalle righe (immagini e relazioni) con le loro meta: senza, ogni cella fa una query.
     * @param array{key: string, type: string, label: string, fields?: list<array{key: string, type: string, label: string}>} $def
     * @param array<mixed> $raw
     */
    private static function primeRows(array $def, array $raw): void
    {
        $ids = self::rowIds($def, $raw);
        if ($ids !== []) {
            _prime_post_caches(array_values(array_unique($ids)), false, true);
        }
    }

    /**
     * ID di immagini, file e relazioni nelle righe, anche dei sottoripetitori.
     * @param array<string,mixed> $def
     * @param array<mixed> $raw
     * @return list<int>
     */
    private static function rowIds(array $def, array $raw): array
    {
        $ids = [];
        foreach ($def['fields'] ?? [] as $sub) {
            foreach ($raw as $row) {
                $value = is_array($row) ? ($row[$sub['key']] ?? null) : null;
                if ($sub['type'] === 'repeater') {
                    array_push($ids, ...(is_array($value) ? self::rowIds($sub, $value) : []));
                    continue;
                }
                if ($sub['type'] !== 'image' && $sub['type'] !== 'relation' && $sub['type'] !== 'file') {
                    continue;
                }
                foreach (is_array($value) ? $value : [$value] as $id) {
                    if (is_numeric($id) && (int) $id > 0) {
                        $ids[] = (int) $id;
                    }
                }
            }
        }

        return $ids;
    }

    /** Titolo del primo contenuto collegato, solo se pubblicato: bozze e post privati non escono nel testo. */
    private static function relationTitle(mixed $id): ?string
    {
        if (!is_numeric($id) || (int) $id <= 0 || get_post_status((int) $id) !== 'publish') {
            return null;
        }
        $title = get_the_title((int) $id);

        return $title === '' ? null : $title;
    }

    /**
     * Etichette delle opzioni scelte, unite con la virgola se il select è multiplo.
     *
     * @param array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>, fields?: list<array{key: string, type: string, label: string, options?: list<array{value: string, label: string}>}>} $def
     */
    private static function selectLabels(array $def, mixed $raw): ?string
    {
        $labels = [];
        foreach (is_array($raw) ? $raw : [$raw] as $value) {
            if (!is_scalar($value)) {
                continue;
            }
            foreach ($def['options'] ?? [] as $option) {
                if ((string) $option['value'] === (string) $value) {
                    $labels[] = (string) $option['label'];
                    break;
                }
            }
        }

        return $labels === [] ? null : implode(', ', $labels);
    }

    /**
     * Parte di un allegato del campo file (url, name, size o ext). Null se il valore non è un ID o la parte non esiste;
     * testo vuoto per tutte le parti se l'allegato non esiste più.
     */
    private static function fileValue(mixed $raw, string $part): ?string
    {
        if (!is_numeric($raw)) {
            return null;
        }
        $id = (int) $raw;
        $url = wp_get_attachment_url($id);
        if (!is_string($url) || $url === '') {
            return '';
        }
        $path = (string) get_attached_file($id);

        return match ($part) {
            'url' => $url,
            'name' => basename($path),
            'size' => self::fileSize($id, $path),
            'ext' => strtoupper(pathinfo($path, PATHINFO_EXTENSION)),
            default => null,
        };
    }

    /** Dimensione dell'allegato: byte dai metadati, altrimenti dal file su disco; testo vuoto se non si conosce. */
    private static function fileSize(int $id, string $path): string
    {
        $meta = wp_get_attachment_metadata($id);
        $bytes = is_array($meta) ? (int) ($meta['filesize'] ?? 0) : 0;
        if ($bytes <= 0 && $path !== '' && is_file($path)) {
            $bytes = (int) filesize($path);
        }

        return $bytes > 0 ? size_format($bytes) : '';
    }

    /** Solo stringhe e numeri sono valori; array, oggetti, false e null non si scrivono nel testo. */
    private static function scalar(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }
}
