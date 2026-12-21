<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp;

defined('ABSPATH') || exit;

use Nucleo\Bindings\BindingResolver;
use Nucleo\Bindings\RefCounts;
use Nucleo\Bindings\TermCounts;
use Nucleo\Content\FieldValues;
use Nucleo\Expr\DataReader;
use Nucleo\Expr\Entity;
use Nucleo\Expr\Limits;
use Nucleo\Runtime\Collection\CollectionIndex;
use Nucleo\Runtime\Collection\CollectionQuery;
use Nucleo\Runtime\Persona;
use Nucleo\Runtime\Viewer;

/** DataReader su WordPress per una richiesta: BindingResolver, FieldValues, TypedValue. Controlli: docs/contracts/expr-integration.md, «Sicurezza». */
final class WpDataReader implements DataReader
{
    /** Parole dell'estratto generato dal testo del contenuto. */
    private const EXCERPT_WORDS = 55;

    /** Byte massimi di una stringa che arriva dall'utente (form, variabili). */
    private const INPUT_BYTES = 2000;

    public function __construct(private readonly RuntimeContext $ctx, private readonly ScopeFactory $schemas)
    {
    }

    public function root(string $name): mixed
    {
        return match ($name) {
            'post' => $this->ctx->postId !== null ? new Entity('post', $this->ctx->postId) : null,
            'term' => $this->ctx->termId !== null ? new Entity('term', $this->ctx->termId) : null,
            'author' => $this->authorRoot(),
            'user' => $this->userRoot(),
            'site' => new Entity('site', 0),
            'item' => $this->itemRoot(),
            'woo' => $this->wooRoot(),
            'query' => $this->ctx->item === null ? new Entity('query', 0) : null,
            // Nella scheda di nc/collection: la collection che la disegna, con il testo cercato.
            'collection' => $this->ctx->item === null ? new Entity('collection', 0) : new Entity('row', 0, ['search' => $this->ctx->search]),
            'form' => new Entity('row', 0, $this->ctx->formValues),
            'var' => $this->ctx->vars === [] ? null : new Entity('row', 0, $this->ctx->vars),
            'acf', 'metabox', 'jetengine' => $this->ctx->postId !== null
                ? new Entity('row', $this->ctx->postId, ['__ext' => $name])
                : null,
            default => null,
        };
    }

    public function field(Entity $owner, string $name): mixed
    {
        if (str_starts_with($name, '_')) {
            return null;
        }

        return match ($owner->kind) {
            'post' => $this->postField($owner->id, $name),
            'term' => $this->termField($owner->id, $name),
            'user' => $this->userField($owner->id, $name),
            'media' => $this->mediaField($owner->id, $name),
            'site' => $this->siteField($name),
            'woo' => $this->wooField($owner->id, $name),
            'query' => $this->queryField($name),
            'collection' => $this->collectionField($name),
            'row' => $this->rowField($owner, $name),
            default => null,
        };
    }

    public function referrers(Entity $target, string $postType, string $field): array
    {
        return array_map(
            static fn (int $id): Entity => new Entity('post', $id),
            array_slice($this->referrerIds($target, $postType, $field), 0, Limits::MAX_SPREAD),
        );
    }

    public function countReferrers(Entity $target, string $postType, string $field): int
    {
        if ($target->kind !== 'post' || $target->id <= 0 || !CollectionQuery::postTypeAllowed($postType)) {
            return 0;
        }

        // La mappa inversa è in cache per versione dei contenuti: niente query per ogni elemento di un elenco.
        return $this->isRelationField($postType, $field) ? RefCounts::count($postType, $field, $target->id) : 0;
    }

    public function now(): \DateTimeImmutable
    {
        return current_datetime();
    }

    public function param(string $name): ?string
    {
        // Dentro una card l'URL della pagina non è dell'elemento: nessun parametro.
        if ($this->ctx->item !== null) {
            return null;
        }
        $value = self::queryParam($name);
        // #293: un vecchio link (?p_q=) vale per param('q') come per le collection che hanno p_q fra gli urlAliases.
        foreach ($value === null ? CollectionIndex::aliasesOf($name) : [] as $alias) {
            $value = self::queryParam($alias);
            if ($value !== null) {
                break;
            }
        }
        if ($value !== null) {
            self::noPageCache();
        }

        return $value;
    }

    /** Parametro dell'URL corrente: testo ripulito, al massimo 200 caratteri, null se assente o vuoto. Non tocca la cache. */
    public static function queryParam(string $name): ?string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- lettura di un parametro dell'URL, nessuna azione.
        if (!isset($_GET[$name]) || !is_string($_GET[$name])) {
            return null;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- come sopra.
        $value = sanitize_text_field(wp_unslash($_GET[$name]));
        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, 200, 'UTF-8');
    }

    private function authorRoot(): ?Entity
    {
        if ($this->ctx->postId === null) {
            return null;
        }
        $post = get_post($this->ctx->postId);
        $author = $post instanceof \WP_Post ? (int) $post->post_author : 0;

        return $author > 0 ? new Entity('user', $author) : null;
    }

    /** Le cards sono in cache per tutti: con un elemento del ciclo l'utente collegato non si espone. */
    private function userRoot(): ?Entity
    {
        if ($this->ctx->item !== null) {
            return null;
        }
        if (Viewer::loggedIn()) {
            self::noPageCache();
        }
        $user = Viewer::user();
        if ($user === null && Viewer::persona()?->as === Persona::ROLE) {
            // Anteprima come ruolo: un visitatore collegato senza utente reale, con il solo ruolo simulato.
            return new Entity('user', 0);
        }

        return $user !== null && $user->ID > 0 ? new Entity('user', $user->ID) : null;
    }

    private function itemRoot(): ?Entity
    {
        $item = $this->ctx->item;

        return match (true) {
            $item instanceof \WP_Post => new Entity('post', $item->ID),
            $item instanceof \WP_Term => new Entity('term', $item->term_id),
            is_array($item) => new Entity('row', 0, $item),
            default => null,
        };
    }

    /** Radice woo: solo quando il contenuto corrente è un prodotto e WooCommerce è attivo. */
    private function wooRoot(): ?Entity
    {
        if ($this->ctx->postId === null || !class_exists('WooCommerce')) {
            return null;
        }
        $post = get_post($this->ctx->postId);

        return $post instanceof \WP_Post && $post->post_type === 'product' ? new Entity('woo', $post->ID) : null;
    }

    private function wooField(int $id, string $name): mixed
    {
        if ($this->schemas->wooSchema()->field($name) === null) {
            return null;
        }
        $value = BindingResolver::value('woo', $name, $id);
        if ($name === 'rating') {
            return is_numeric($value) ? (float) $value : null;
        }

        return $value;
    }

    private function queryField(string $name): mixed
    {
        if ($this->schemas->querySchema()->field($name) === null) {
            return null;
        }

        return match ($name) {
            'search' => (string) get_search_query(false),
            'found' => $this->foundPosts(),
            'page' => max(1, (int) get_query_var('paged')),
            default => null,
        };
    }

    /** Radice collection.<prefix>: found, pages, page della collection di quel prefisso sulla pagina; null se non c'è. */
    private function collectionField(string $prefix): ?Entity
    {
        $page = CollectionIndex::page($prefix);

        return $page === null ? null : new Entity('row', 0, ['found' => $page->total, 'pages' => $page->pages, 'page' => $page->page]);
    }

    private function foundPosts(): int
    {
        global $wp_query;

        return $wp_query instanceof \WP_Query ? (int) $wp_query->found_posts : 0;
    }

    private function postField(int $id, string $name): mixed
    {
        $post = get_post($id);
        if (!$post instanceof \WP_Post) {
            return null;
        }
        // meta:<chiave> non registrata: la decide postMeta (solo il contenuto della pagina, chiave non protetta).
        if (!str_starts_with($name, 'meta:') && $this->schemas->postSchema($post->post_type)->field($name) === null) {
            return null;
        }

        return $this->postValue($post, $name);
    }

    private function postValue(\WP_Post $post, string $name): mixed
    {
        if (!$this->postReadable($post)) {
            return null;
        }
        $locked = post_password_required($post);

        if (str_starts_with($name, 'field.')) {
            return $locked ? null : $this->modelValue($post, substr($name, 6));
        }
        if (str_starts_with($name, 'tax.')) {
            return $this->termsOf($post, substr($name, 4));
        }
        if (str_starts_with($name, 'meta:')) {
            return $locked ? null : $this->postMeta($post, substr($name, 5));
        }

        return match ($name) {
            'id' => $post->ID,
            'title' => get_the_title($post),
            'slug' => $post->post_name,
            'type' => $post->post_type,
            'url' => $this->stringOrNull(get_permalink($post)),
            'date' => $this->dateOf($post->post_date),
            'modified' => $this->dateOf($post->post_modified),
            'excerpt' => $locked ? null : $this->excerptOf($post),
            'content' => $locked ? null : strip_shortcodes(excerpt_remove_blocks($post->post_content)),
            'image' => $this->imageOf($post),
            'author' => $this->userEntity((int) $post->post_author),
            'parent' => $this->parentOf($post),
            'menu_order' => (int) $post->menu_order,
            'field' => new Entity('row', $post->ID, ['__model' => 'post']),
            'tax' => new Entity('row', $post->ID, ['__tax' => true]),
            'acf', 'metabox', 'jetengine' => $locked ? null : new Entity('row', $post->ID, ['__ext' => $name, '__checked' => true]),
            default => $locked ? null : $this->modelValue($post, $name),
        };
    }

    /**
     * Meta esposta in lettura del contenuto: registrata con show_in_rest, non protetta, e leggibile per BindingResolver.
     */
    private function postMeta(\WP_Post $post, string $key): mixed
    {
        // Il contenuto della pagina, fuori dalle schede, legge anche una chiave non registrata ma non protetta (PageMetaSchema).
        $page = $this->ctx->item === null && $post->ID === $this->ctx->postId && !is_protected_meta($key, 'post');
        if ((!$page && !$this->exposedMeta('post', $post->post_type, $key)) || !BindingResolver::metaReadable('post', 'meta:' . $key, $post->ID)) {
            return null;
        }

        return $this->metaValue(get_post_meta($post->ID, $key, true));
    }

    /** Campo del modello del contenuto, dal valore salvato e tipizzato; null se il campo non è del tipo. */
    private function modelValue(\WP_Post $post, string $key): mixed
    {
        $def = $this->postFieldDef($post->post_type, $key);
        // Chiave meta protetta: BindingResolver::metaReadable decide, come per i bind.
        if ($def === null || !BindingResolver::metaReadable('nucleo', $key, $post->ID)) {
            return null;
        }

        return $this->convert($def, get_metadata('post', $post->ID, $key, true));
    }

    /** @return array<string,mixed>|null */
    private function postFieldDef(string $postType, string $key): ?array
    {
        foreach (FieldValues::fieldsFor(['postType' => $postType]) as $def) {
            if (($def['key'] ?? null) === $key) {
                return $def;
            }
        }

        return null;
    }

    /** Contenuto leggibile: il documento o l'elemento del ciclo, altrimenti pubblicato, senza password, di tipo ammesso. */
    private function postReadable(\WP_Post $post): bool
    {
        if ($post->ID === $this->ctx->postId || ($this->ctx->item instanceof \WP_Post && $this->ctx->item->ID === $post->ID)) {
            return true;
        }

        return $this->publicPost($post);
    }

    private function publicPost(\WP_Post $post): bool
    {
        return $post->post_status === 'publish'
            && $post->post_password === ''
            && CollectionQuery::postTypeAllowed($post->post_type);
    }

    private function visiblePostId(int $id): bool
    {
        $post = get_post($id);

        return $post instanceof \WP_Post && $this->publicPost($post);
    }

    private function isAttachment(int $id): bool
    {
        return $id > 0 && get_post_type($id) === 'attachment';
    }

    /** @param array<string,mixed> $def */
    private function convert(array $def, mixed $raw): mixed
    {
        return TypedValue::convert(
            $def,
            $raw,
            wp_timezone(),
            fn (int $id): bool => $this->visiblePostId($id),
            fn (int $id): bool => $this->isAttachment($id),
        );
    }

    /** Estratto manuale, altrimenti il testo del contenuto senza blocchi né shortcode, mai renderizzato. */
    private function excerptOf(\WP_Post $post): string
    {
        if ($post->post_excerpt !== '') {
            return wp_strip_all_tags($post->post_excerpt);
        }

        return wp_trim_words(
            wp_strip_all_tags(strip_shortcodes(excerpt_remove_blocks($post->post_content))),
            self::EXCERPT_WORDS,
            '…',
        );
    }

    private function dateOf(string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, wp_timezone());

        return $date === false ? null : $date;
    }

    private function imageOf(\WP_Post $post): ?Entity
    {
        $id = (int) get_post_thumbnail_id($post);

        return $this->isAttachment($id) ? new Entity('media', $id) : null;
    }

    private function userEntity(int $id): ?Entity
    {
        return $id > 0 && get_userdata($id) instanceof \WP_User ? new Entity('user', $id) : null;
    }

    private function parentOf(\WP_Post $post): ?Entity
    {
        $parent = $post->post_parent > 0 ? get_post($post->post_parent) : null;

        return $parent instanceof \WP_Post && $this->postReadable($parent) ? new Entity('post', $parent->ID) : null;
    }

    /**
     * Termini della tassonomia del post, solo se è una tassonomia del suo tipo.
     *
     * @return list<Entity>
     */
    private function termsOf(\WP_Post $post, string $taxonomy): array
    {
        if (!$this->postReadable($post) || $this->schemas->postSchema($post->post_type)->field('tax.' . $taxonomy) === null) {
            return [];
        }
        $terms = get_the_terms($post->ID, $taxonomy);
        if (!is_array($terms)) {
            return [];
        }

        return array_values(array_map(
            static fn (\WP_Term $term): Entity => new Entity('term', $term->term_id),
            array_filter($terms, static fn (mixed $term): bool => $term instanceof \WP_Term),
        ));
    }

    private function termField(int $id, string $name): mixed
    {
        $term = get_term($id);
        if (!$term instanceof \WP_Term || $this->schemas->termSchema($term->taxonomy)->field($name) === null) {
            return null;
        }

        if (str_starts_with($name, 'counts.')) {
            return TermCounts::count($term->term_id, $term->taxonomy, substr($name, 7));
        }
        if ($name === 'counts') {
            // term.counts.<tipo>: mappa tipo → contenuti di quel tipo, per i tipi che lo schema elenca.
            $counts = [];
            $row = $this->schemas->termSchema($term->taxonomy)->field('counts')?->type->schema;
            foreach ($row !== null ? $row->fieldNames() : [] as $type) {
                $counts[$type] = TermCounts::count($term->term_id, $term->taxonomy, $type);
            }

            return $counts;
        }

        return match ($name) {
            'id' => $term->term_id,
            'name' => $term->name,
            'slug' => $term->slug,
            'description' => $term->description,
            'url' => $this->termUrl($term),
            'count' => (int) $term->count,
            'taxonomy' => $term->taxonomy,
            default => $this->termModelValue($term, $name),
        };
    }

    private function termUrl(\WP_Term $term): string
    {
        $url = get_term_link($term);

        return is_string($url) ? $url : '';
    }

    private function termModelValue(\WP_Term $term, string $key): mixed
    {
        foreach (FieldValues::fieldsFor(['taxonomy' => $term->taxonomy]) as $def) {
            if (($def['key'] ?? null) === $key) {
                return $this->convert($def, get_metadata('term', $term->term_id, $key, true));
            }
        }

        return null;
    }

    private function userField(int $id, string $name): mixed
    {
        if ($id === 0) {
            // Utente simulato dall'anteprima come ruolo (userRoot): ha solo il ruolo.
            $roles = Viewer::persona()?->as === Persona::ROLE ? Viewer::roles() : [];

            return match ($name) {
                'roles' => $roles,
                'role' => $roles[0] ?? null,
                default => null,
            };
        }
        $user = get_userdata($id);
        // Dentro una card vale solo lo schema pubblico, anche per l'utente che guarda.
        $self = $this->ctx->item === null && $id === Viewer::id();
        if (!$user instanceof \WP_User || $this->schemas->userSchema($self)->field($name) === null) {
            return null;
        }
        if (str_starts_with($name, 'meta:')) {
            $key = substr($name, 5);

            return $this->exposedMeta('user', '', $key) ? $this->metaValue(get_user_meta($id, $key, true)) : null;
        }

        return match ($name) {
            'id' => $user->ID,
            'name' => $user->display_name,
            'email' => $user->user_email,
            'role' => array_values($user->roles)[0] ?? null,
            'first_name' => (string) get_user_meta($id, 'first_name', true),
            'last_name' => (string) get_user_meta($id, 'last_name', true),
            'roles' => array_values(array_map('strval', $user->roles)),
            'bio' => (string) get_the_author_meta('description', $id),
            'slug' => $user->user_nicename,
            'avatar' => $this->stringOrNull(get_avatar_url($id)),
            'url' => get_author_posts_url($id),
            default => null,
        };
    }

    private function mediaField(int $id, string $name): mixed
    {
        if (!$this->isAttachment($id) || $this->schemas->mediaSchema(!wp_attachment_is_image($id))->field($name) === null) {
            return null;
        }
        $meta = wp_get_attachment_metadata($id);
        $meta = is_array($meta) ? $meta : [];
        $path = (string) get_attached_file($id);

        return match ($name) {
            'id' => $id,
            'url' => $this->stringOrNull(wp_get_attachment_url($id)),
            'alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
            'title' => get_the_title($id),
            'width' => isset($meta['width']) ? (int) $meta['width'] : null,
            'height' => isset($meta['height']) ? (int) $meta['height'] : null,
            'name' => basename($path),
            'size' => $this->sizeOf($meta, $path),
            'ext' => strtoupper(pathinfo($path, PATHINFO_EXTENSION)),
            default => null,
        };
    }

    /** @param array<mixed> $meta */
    private function sizeOf(array $meta, string $path): ?string
    {
        $bytes = (int) ($meta['filesize'] ?? 0);
        if ($bytes <= 0 && $path !== '' && is_file($path)) {
            $bytes = (int) filesize($path);
        }

        return $bytes > 0 ? size_format($bytes) : null;
    }

    private function siteField(string $name): mixed
    {
        if ($this->schemas->siteSchema()->field($name) === null) {
            return null;
        }

        return match ($name) {
            'name' => get_bloginfo('name'),
            'description' => get_bloginfo('description'),
            'url' => home_url('/'),
            'login_url' => $this->stringOrNull(\Nucleo\Users\UserPages::url('login') ?? wp_login_url()),
            'logout_url' => $this->ctx->item === null ? $this->logoutUrl() : null,
            // Con la registrazione chiusa il link non esiste: null, non un URL di registrazione inutile.
            'register_url' => get_option('users_can_register') ? $this->stringOrNull(wp_registration_url()) : null,
            'lost_password_url' => $this->stringOrNull(\Nucleo\Users\UserPages::url('lostPassword') ?? wp_lostpassword_url()),
            default => null,
        };
    }

    /**
     * Riga: campi di un contenuto ('__model', '__tax'), di un'origine esterna ('__ext'), di un ripetitore del
     * modello (TypedValue::rowDef) o di un array (form, var, elemento del ciclo). Le righe marcate hanno id > 0,
     * così un valore inviato dall'utente con una chiave '__…' non apre un contenuto.
     */
    private function rowField(Entity $owner, string $name): mixed
    {
        $row = $owner->row;
        if ($owner->id > 0 && isset($row['__ext'])) {
            return is_string($row['__ext']) ? $this->externalValue($owner, $row, $name) : null;
        }
        if ($owner->id > 0 && isset($row['__model'])) {
            $post = get_post($owner->id);

            return $post instanceof \WP_Post && $this->schemas->postSchema($post->post_type)->field('field.' . $name) !== null
                ? $this->postValue($post, 'field.' . $name)
                : null;
        }
        if ($owner->id > 0 && isset($row['__tax'])) {
            $post = get_post($owner->id);

            return $post instanceof \WP_Post ? $this->termsOf($post, $name) : null;
        }
        if ($name === 'index') {
            return $row['index'] ?? null;
        }

        $def = TypedValue::rowDef($owner);
        if ($def === null) {
            return $this->plainValue($row, $name);
        }
        foreach ($def['fields'] ?? [] as $sub) {
            if (is_array($sub) && ($sub['key'] ?? null) === $name) {
                return $this->convert($sub, $row[$name] ?? null);
            }
        }

        return null;
    }

    /**
     * Campo di un'origine esterna. La radice (acf, metabox, jetengine) lascia passare ogni nome; il contenuto
     * di un riferimento ('__checked') lo ricontrolla contro i nomi registrati per il suo tipo.
     *
     * @param array<array-key,mixed> $row
     */
    private function externalValue(Entity $owner, array $row, string $name): mixed
    {
        $source = $row['__ext'];
        if (($row['__checked'] ?? false) === true) {
            $post = get_post($owner->id);
            if (
                !$post instanceof \WP_Post || !$this->postReadable($post) || post_password_required($post)
                || $this->schemas->externalFields($source, $post->post_type)->field($name) === null
            ) {
                return null;
            }
        }

        return BindingResolver::value($source, $name, $owner->id);
    }

    /**
     * Valore di un array (form, variabile, elemento del ciclo): scalare, lista di scalari o lista di righe, altrimenti null.
     * Le stringhe che arrivano dall'utente sono tagliate a INPUT_BYTES byte.
     *
     * @param array<array-key,mixed> $row
     */
    private function plainValue(array $row, string $name): mixed
    {
        if (!array_key_exists($name, $row)) {
            return null;
        }
        $value = $row[$name];
        if (is_string($value)) {
            return mb_strcut($value, 0, self::INPUT_BYTES);
        }
        if (is_scalar($value)) {
            return $value;
        }
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        // Sottoripetitore di una riga senza definizione (riga di nc/repeater): una riga per elemento, campi grezzi.
        if ($value !== [] && array_filter($value, static fn (mixed $item): bool => is_array($item) && !array_is_list($item)) === $value) {
            return array_map(static fn (array $item): Entity => new Entity('row', 0, $item), array_slice($value, 0, Limits::MAX_SPREAD));
        }
        foreach ($value as $item) {
            if (!is_scalar($item)) {
                return null;
            }
        }

        return array_map(
            static fn (mixed $item): mixed => is_string($item) ? mb_strcut($item, 0, self::INPUT_BYTES) : $item,
            $value,
        );
    }

    /** Meta esposta in lettura: registrata per il tipo con show_in_rest e non protetta. */
    private function exposedMeta(string $objectType, string $subtype, string $key): bool
    {
        $registered = get_registered_meta_keys($objectType, $subtype);

        return isset($registered[$key])
            && is_array($registered[$key])
            && !empty($registered[$key]['show_in_rest'])
            && !is_protected_meta($key, $objectType);
    }

    /** Valore di meta: scalare o lista di scalari, altrimenti null. */
    private function metaValue(mixed $value): mixed
    {
        if (is_scalar($value)) {
            return $value;
        }
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        // Sottoripetitore di una riga senza definizione (riga di nc/repeater): una riga per elemento, campi grezzi.
        if ($value !== [] && array_filter($value, static fn (mixed $item): bool => is_array($item) && !array_is_list($item)) === $value) {
            return array_map(static fn (array $item): Entity => new Entity('row', 0, $item), array_slice($value, 0, Limits::MAX_SPREAD));
        }
        foreach ($value as $item) {
            if (!is_scalar($item)) {
                return null;
            }
        }

        return $value;
    }

    /**
     * Id dei contenuti pubblicati di $postType che citano $target nel campo relation $field, nell'ordine di refs().
     * Il LIKE sulla meta serializzata filtra in SQL; il confronto esatto avviene in PHP.
     *
     * @return list<int>
     */
    private function referrerIds(Entity $target, string $postType, string $field): array
    {
        if ($target->kind !== 'post' || $target->id <= 0 || !CollectionQuery::postTypeAllowed($postType)) {
            return [];
        }
        if (!$this->isRelationField($postType, $field)) {
            return [];
        }
        $needle = (string) $target->id;
        $query = new \WP_Query([
            'post_type' => $postType,
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => RefCounts::LIMIT,
            'fields' => 'ids',
            'no_found_rows' => true,
            'orderby' => ['menu_order' => 'ASC', 'date' => 'DESC'],
            'meta_query' => [
                'relation' => 'OR',
                ['key' => $field, 'value' => 'i:' . $needle . ';', 'compare' => 'LIKE'],
                ['key' => $field, 'value' => 's:' . strlen($needle) . ':"' . $needle . '";', 'compare' => 'LIKE'],
                ['key' => $field, 'value' => $needle, 'compare' => '='],
            ],
        ]);

        $ids = [];
        foreach ($query->posts ?? [] as $post) {
            $id = is_int($post) ? $post : $post->ID;
            $raw = get_post_meta($id, $field, true);
            foreach (is_array($raw) ? $raw : [$raw] as $value) {
                if (is_scalar($value) && (string) $value === $needle) {
                    $ids[] = $id;
                    break;
                }
            }
        }

        return $ids;
    }

    private function isRelationField(string $postType, string $field): bool
    {
        foreach (FieldValues::fieldsFor(['postType' => $postType]) as $def) {
            if (($def['key'] ?? null) === $field) {
                return ($def['type'] ?? null) === 'relation';
            }
        }

        return false;
    }

    /** Link di uscita di chi guarda: per un utente collegato porta il suo nonce, quindi la pagina non va in cache. */
    private function logoutUrl(): ?string
    {
        if (!Viewer::loggedIn()) {
            return null;
        }
        self::noPageCache();

        return $this->stringOrNull(\Nucleo\Users\UserPages::logoutUrl());
    }

    /** Il dato di chi guarda non va nella cache di pagina condivisa. */
    private static function noPageCache(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- costante convenzionale dei plugin di cache.
            define('DONOTCACHEPAGE', true);
        }
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
