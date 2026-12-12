<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\CardRules;
use Nucleo\Blocks\DynamicRenderer;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\NodeValidator;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Content\FieldValues;
use Nucleo\Messages\BlockMessages;
use Nucleo\Runtime\CardRenderer;
use Nucleo\Runtime\Collection\CollectionQuery;
use Nucleo\Runtime\Collection\CollectionView;
use Nucleo\Runtime\Collection\ContentVersion;
use Nucleo\Runtime\Collection\ExprOrder;
use Nucleo\Runtime\Collection\ExprWhere;
use Nucleo\Runtime\Collection\GroupIndex;
use Nucleo\Runtime\Collection\GroupSpec;
use Nucleo\Runtime\Collection\GroupView;
use Nucleo\Runtime\Collection\Where;
use Nucleo\Runtime\Collection\WhereEnv;
use Nucleo\Runtime\Loop;
use Nucleo\Runtime\Slots;
use Nucleo\Schema\ValidationError;
use WP_Post;
use WP_Query;
use WP_Term;
use Nucleo\Runtime\Viewer;

/**
 * Elenco di post disegnato al salvataggio. Con un figlio, il figlio è la scheda: si ripete per ogni post
 * con i bind letti dal post. Senza figli, scheda fissa con immagine, titolo ed estratto.
 * Con relatedTo o con un "today" in where l'elenco è uno slot a runtime: post correlati al post corrente
 * (per termine o per campo relation), in cache sul post.
 */
final class QueryRenderer implements Renderer, NodeValidator, DynamicRenderer
{
    private const DEFAULT_PER_PAGE = 6;
    /** Tetto di perPage fissato nel codice: il valore del sito (policy query.perPage) si applica alla compilazione. */
    private const PER_PAGE_CEILING = 100;
    /** Prefisso di relatedTo che punta al campo relation del post corrente. */
    private const FIELD_PREFIX = 'field:';
    /** Figlio opzionale del caso vuoto, con stile proprio. */
    private const EMPTY = 'nc/collection-empty';

    /**
     * Cache dell'HTML dello slot. Con un object cache persistente: wp_cache, gruppo CACHE_GROUP.
     * Senza: meta del post corrente, già in memoria nella richiesta (nessuna query in lettura).
     * Chiave stabile: documento e nodo. Valore: ['v' => ContentVersion, 't' => md5 del modello, 'html' => string].
     */
    private const CACHE_META = '_nucleo_related';
    private const CACHE_GROUP = 'nucleo_related';

    public function render(Node $node, RenderContext $ctx): string
    {
        $class = esc_attr(trim($ctx->classes($node)));
        $messages = BlockMessages::forNode($node);
        $empty = BlockMessages::pick($messages, 'empty') ?? $this->str($node->settings['empty'] ?? null, __('No content', 'nucleo'));
        // Il tetto del sito si legge qui, alla compilazione: lo slot riceve perPage già ricondotto e a ogni richiesta
        // non si carica il registro delle politiche (P1).
        $settings = $node->settings;
        $perPage = is_int($settings['perPage'] ?? null) ? $settings['perPage'] : self::DEFAULT_PER_PAGE;
        $settings['perPage'] = max(1, min(\Nucleo\Policy\Policies::get('query.perPage'), $perPage));

        $where = $this->oldWhere($settings);
        $reads = $this->exprReads($settings);
        if ($this->relationOf($settings) !== '' || Where::usesToday($where) || $reads['today'] || $reads['now'] || $this->usesUser($settings) || $this->groupOf($settings) !== null) {
            $slotData = [
                'node' => $node->id,
                'class' => trim($ctx->classes($node)),
                'empty' => $this->emptyData($node, $ctx, $empty),
                'query' => $settings,
                'template' => $this->template($node, $ctx),
                'labels' => $this->groupLabels($node),
            ];
            if ($messages !== []) {
                $slotData['messages'] = $messages;
            }

            return $ctx->slot('nc/query', $slotData, '');
        }

        $posts = $this->posts($settings);
        if ($posts === []) {
            return $this->emptyHtml($node, $ctx, $empty);
        }

        $template = $this->template($node, $ctx);
        $cards = '';
        foreach ($posts as $post) {
            $cards .= $template === null
                ? $this->card($post)
                : '<div class="nc-query__item">' . CardRenderer::render($template, $post) . '</div>';
        }

        return '<div class="' . $class . '">' . $cards . '</div>';
    }

    /** Slot: i post si calcolano a ogni richiesta, l'HTML si riusa finché la versione e la data non cambiano. */
    public function renderSlot(array $data): string
    {
        $class = esc_attr($this->str($data['class'] ?? null, ''));
        // Il vuoto è una stringa di testo o una lista di template: la stampa riempie gli slot.
        $empty = $data['empty'] ?? '';
        $emptyHtml = CardRenderer::parts($empty);
        $query = is_array($data['query'] ?? null) ? $data['query'] : [];
        $template = is_array($data['template'] ?? null) ? $data['template'] : null;
        $node = $this->str($data['node'] ?? null, '');
        $labels = is_array($data['labels'] ?? null) ? $data['labels'] : [];
        $messages = is_array($data['messages'] ?? null) ? $data['messages'] : [];

        // Elenco dell'utente collegato: la pagina non va nella cache di pagina condivisa.
        if ($this->usesUser($query) && Viewer::loggedIn() && !defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- costante convenzionale dei plugin di cache.
            define('DONOTCACHEPAGE', true);
        }
        $current = Loop::post() ?? get_queried_object();
        $current = $current instanceof WP_Post ? $current : null;
        // Senza post corrente la voce va sulla chiave '0', solo con object cache: la meta serve un post.
        $postId = $current !== null ? $current->ID : 0;
        // Anteprima con un punto di vista simulato: niente cache, la voce non deve arrivare ai visitatori veri.
        if (($postId === 0 && !wp_using_ext_object_cache()) || Viewer::simulated()) {
            return $this->slotHtml($query, null, $node, $template, $class, $emptyHtml, $labels, $messages);
        }

        $key = Slots::document() . ':' . $node;
        $where = $this->oldWhere($query);
        $reads = $this->exprReads($query);
        // Con "today" entra la data del sito, con "now" data e ora: l'HTML dipende dal tempo.
        $clock = Where::usesToday($where) || $reads['today'] ? current_time('Y-m-d') : '';
        if ($reads['now']) {
            $clock = current_time('Y-m-d H:i');
        }
        // La lingua entra nella firma: l'HTML contiene date ed etichette tradotte.
        // Con l'elenco dell'utente collegato entra il suo ID: la cache non passa da un utente all'altro.
        // Le etichette dei gruppi entrano nella firma: cambiano l'HTML. I messaggi entrano solo se ce ne sono.
        $signed = [$query, $template, $class, $empty, $labels];
        if ($messages !== []) {
            $signed[] = $messages;
        }
        $signed[] = determine_locale();
        $signed[] = $clock;
        $signed[] = $this->usesUser($query) ? get_current_user_id() : 0;
        $stamp = [
            'v' => ContentVersion::get(),
            't' => md5((string) wp_json_encode($signed)),
        ];
        $cached = $this->cacheGet($postId, $key);
        if ($cached !== null && ($cached['v'] ?? null) === $stamp['v'] && ($cached['t'] ?? null) === $stamp['t'] && is_string($cached['html'] ?? null)) {
            return $cached['html'];
        }

        $html = $this->slotHtml($query, $current, $node, $template, $class, $emptyHtml, $labels, $messages);
        $this->cacheSet($postId, $key, $stamp + ['html' => $html]);

        return $html;
    }

    /**
     * HTML dello slot: a gruppi con settings.group (senza relatedTo), altrimenti elenco o post correlati.
     *
     * @param array<string,mixed> $query
     * @param array<string,mixed>|null $template
     * @param array<string,mixed> $labels
     * @param array<string,mixed> $messages messaggi compilati del nodo
     */
    private function slotHtml(array $query, ?WP_Post $current, string $node, ?array $template, string $class, string $empty, array $labels, array $messages): string
    {
        $spec = $this->groupOf($query);
        if ($spec === null) {
            return $this->relatedHtml($this->slotPosts($query, $current), $template, $class, $empty);
        }

        return $this->groupedHtml($query, $spec, $node, $template, $class, $empty, $labels, $messages);
    }

    /**
     * Post raggruppati per settings.group: gruppi nell'ordine di GroupIndex, al più settings.group.groups,
     * ciascuno con al più limit schede. Il conteggio e il gruppo senza valore hanno le etichette del nodo.
     *
     * @param array<string,mixed> $query
     * @param array<string,mixed>|null $template
     * @param array<string,mixed> $labels
     * @param array<string,mixed> $messages messaggi compilati del nodo: groupCount e groupMissing
     */
    private function groupedHtml(array $query, GroupSpec $spec, string $node, ?array $template, string $class, string $empty, array $labels, array $messages): string
    {
        $postType = sanitize_key($this->str($query['postType'] ?? null, 'post'));
        // Con i gruppi l'ordine lo dà lo spec: orderBy non si applica.
        $args = $this->args(array_diff_key($query, ['orderBy' => true]));
        if ($args === null) {
            return $empty;
        }
        // Tutti i risultati, solo id: i gruppi si formano su tutto l'elenco, poi si tagliano.
        $args['fields'] = 'ids';
        $args['posts_per_page'] = CollectionQuery::COUNT_LIMIT;
        $fixed = $this->fixedClause($query);
        if ($fixed !== null) {
            $args['tax_query'] = ['relation' => 'AND', $fixed, ...(isset($args['tax_query']) ? [$args['tax_query']] : [])];
        }
        $ids = [];
        foreach ((new WP_Query($args))->posts ?? [] as $id) {
            $ids[] = is_int($id) ? $id : $id->ID;
        }
        $groups = array_slice(GroupIndex::build($spec, $postType, $ids), 0, $spec->groups);
        // Una sola query per i post mostrati, non una per scheda.
        _prime_post_caches(array_merge(...array_map(static fn (array $g): array => array_slice($g['ids'], 0, $spec->limit), $groups ?: [['ids' => []]])));

        $countLabel = $this->str($labels['count'] ?? null, '');
        $missingLabel = $this->str($labels['missing'] ?? null, '');
        $sections = '';
        foreach ($groups as $group) {
            $cards = '';
            foreach (array_slice($group['ids'], 0, $spec->limit) as $id) {
                $post = get_post($id);
                if (!$post instanceof WP_Post) {
                    continue;
                }
                $cards .= $template === null
                    ? $this->card($post)
                    : '<div class="nc-query__item">' . CardRenderer::render($template, $post) . '</div>';
            }
            if ($cards === '') {
                continue;
            }
            if ($group['value'] === '') {
                $group['label'] = BlockMessages::pick($messages, 'groupMissing') ?? $missingLabel;
            }
            $countText = $spec->counts ? (BlockMessages::pick($messages, 'groupCount', ['count' => $group['count']]) ?? CollectionView::fill($countLabel, $group['count'])) : '';
            $sections .= GroupView::section('nc-query', $node, $spec, $group, $cards, $countText);
        }
        if ($sections === '') {
            return $empty;
        }

        return '<div class="' . $class . '"><div class="nc-query__groups">' . $sections . '</div></div>';
    }

    /**
     * settings.group del nodo, se vale senza relatedTo; null se manca, non è valido o c'è relatedTo.
     *
     * @param array<string,mixed> $settings
     */
    private function groupOf(array $settings): ?GroupSpec
    {
        if ($this->relationOf($settings) !== '') {
            return null;
        }
        $perPage = is_int($settings['perPage'] ?? null) ? $settings['perPage'] : self::DEFAULT_PER_PAGE;

        return GroupSpec::fromSettings(
            $settings['group'] ?? null,
            sanitize_key($this->str($settings['postType'] ?? null, 'post')),
            max(1, min(self::PER_PAGE_CEILING, $perPage)),
            24,
        );
    }

    /**
     * Etichette di settings.group dal contenuto del nodo, con il testo di default se vuote.
     *
     * @return array{count:string,missing:string}
     */
    private function groupLabels(Node $node): array
    {
        $count = $this->str($node->content['groupCountLabel'] ?? null, '');
        $missing = $this->str($node->content['groupMissingLabel'] ?? null, '');

        return [
            /* translators: number next to a group heading: singular|plural, %d is the number of results. */
            'count' => $count !== '' ? $count : __('1 result|%d results', 'nucleo'),
            'missing' => $missing !== '' ? $missing : __('Other', 'nucleo'),
        ];
    }

    /** @return array<string,mixed>|null */
    private function cacheGet(int $postId, string $key): ?array
    {
        if (wp_using_ext_object_cache()) {
            $hit = wp_cache_get($postId . ':' . $key, self::CACHE_GROUP);

            return is_array($hit) ? $hit : null;
        }
        $all = get_post_meta($postId, self::CACHE_META, true);
        $hit = is_array($all) ? ($all[$key] ?? null) : null;

        return is_array($hit) ? $hit : null;
    }

    /**
     * Scrive la voce e toglie quelle di versioni scadute. Due richieste concorrenti scrivono lo stesso HTML:
     * l'ultima vince e il risultato resta valido.
     * @param array<string,mixed> $entry
     */
    private function cacheSet(int $postId, string $key, array $entry): void
    {
        if (wp_using_ext_object_cache()) {
            wp_cache_set($postId . ':' . $key, $entry, self::CACHE_GROUP, DAY_IN_SECONDS);

            return;
        }
        $all = get_post_meta($postId, self::CACHE_META, true);
        $all = is_array($all) ? $all : [];
        $all = array_filter($all, static fn (mixed $e): bool => is_array($e) && ($e['v'] ?? null) === $entry['v']);
        $all[$key] = $entry;
        update_post_meta($postId, self::CACHE_META, $all);
    }

    /**
     * @param list<WP_Post> $posts
     * @param array<string,mixed>|null $template
     */
    private function relatedHtml(array $posts, ?array $template, string $class, string $empty): string
    {
        if ($posts === []) {
            // $empty è già HTML (emptyHtml): il caso vuoto di nc/query, anche in slot.
            return $empty;
        }

        $cards = '';
        foreach ($posts as $post) {
            $cards .= $template === null
                ? $this->card($post)
                : '<div class="nc-query__item">' . CardRenderer::render($template, $post) . '</div>';
        }

        return '<div class="' . $class . '">' . $cards . '</div>';
    }

    /**
     * Elenco dell'utente collegato: author "current" o una condizione is current_user in where.
     * Il risultato dipende da chi guarda: slot a runtime, cache per utente.
     *
     * @param array<string,mixed> $settings
     */
    private function currentUserList(array $settings): bool
    {
        return ($settings['author'] ?? null) === 'current' || Where::usesCurrentUser($this->oldWhere($settings));
    }

    /**
     * Elenco che dipende dall'utente collegato: currentUserList o una where {expr} che legge user.
     *
     * @param array<string,mixed> $settings
     */
    private function usesUser(array $settings): bool
    {
        return $this->currentUserList($settings) || $this->exprReads($settings)['user'];
    }

    /**
     * settings.where nella forma vecchia (lista di condizioni); la forma {expr} non passa da Where.
     *
     * @param array<string,mixed> $settings
     * @return array<mixed>
     */
    private function oldWhere(array $settings): array
    {
        $where = $settings['where'] ?? null;

        return is_array($where) && !ExprWhere::isExpr($where) ? $where : [];
    }

    /**
     * today, now e user letti da settings.where nella forma {expr}; con la forma vecchia, o senza expr valida, tutto false.
     *
     * @param array<string,mixed> $settings
     * @return array{today: bool, now: bool, user: bool}
     */
    private function exprReads(array $settings): array
    {
        return ExprWhere::reads(ExprWhere::source($settings['where'] ?? null) ?? '');
    }

    /**
     * Relazione del nodo: "" nessuna, "field:<chiave>" campo relation del post corrente, altrimenti slug di tassonomia.
     * Il prefisso si controlla prima di sanitize_key, che toglierebbe i due punti.
     *
     * @param array<string,mixed> $settings
     */
    private function relationOf(array $settings): string
    {
        $raw = $this->str($settings['relatedTo'] ?? null, '');
        if (str_starts_with($raw, self::FIELD_PREFIX)) {
            return self::FIELD_PREFIX . sanitize_key(substr($raw, strlen(self::FIELD_PREFIX)));
        }

        return sanitize_key($raw);
    }

    /**
     * @param array<string,mixed> $query
     * @return list<WP_Post>
     */
    private function slotPosts(array $query, ?WP_Post $current): array
    {
        $relation = $this->relationOf($query);
        if ($relation === '') {
            return $this->posts($query);
        }
        if (str_starts_with($relation, self::FIELD_PREFIX)) {
            return $this->fieldPosts($query, $current, substr($relation, strlen(self::FIELD_PREFIX)));
        }

        return $this->relatedPosts($query, $current);
    }

    /**
     * Post scelti nel campo relation $key del post corrente, nell'ordine salvato. Nessun valore: nessun post.
     * Il tipo è quello dei postTypes del campo, oppure qualsiasi tipo se il campo non ne indica.
     *
     * @param array<string,mixed> $query
     * @return list<WP_Post>
     */
    private function fieldPosts(array $query, ?WP_Post $current, string $key): array
    {
        if ($current === null || $key === '') {
            return [];
        }
        $field = $this->fieldIndex($current->post_type)[$key] ?? null;
        if ($field === null || ($field['type'] ?? null) !== 'relation') {
            return [];
        }

        // Valore: id singolo o lista di id, con ordine salvato; senza duplicati né id non validi.
        $saved = get_post_meta($current->ID, $key, true);
        $ids = [];
        foreach (is_array($saved) ? $saved : [$saved] as $id) {
            $id = is_numeric($id) ? (int) $id : 0;
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $args = $this->args($query);
        if ($args === null) {
            return [];
        }
        $declared = is_array($field['postTypes'] ?? null) ? $field['postTypes'] : [];
        $types = array_values(array_filter($declared, static fn (mixed $t): bool => is_string($t) && CollectionQuery::postTypeAllowed($t)));
        if ($declared !== [] && $types === []) {
            return [];
        }
        if ($types === []) {
            // Nessun tipo dichiarato: ogni tipo ammesso negli elenchi ('any' escluderebbe i tipi del modello non pubblici).
            $types = array_values(array_filter(get_post_types(), [CollectionQuery::class, 'postTypeAllowed']));
        }
        $args['post_type'] = $types;
        // Con un {expr} in settings.where, i post scelti restano solo se rispettano anche la condizione.
        $args = ExprWhere::merge($args, ['post__in' => $ids]);
        $args['orderby'] = 'post__in';

        return $this->run($args);
    }

    /**
     * Post dello stesso tipo che condividono almeno un termine di relatedTo con $current, escluso $current.
     * Il filtro fisso taxonomy/term resta in AND.
     *
     * @param array<string,mixed> $query
     * @return list<WP_Post>
     */
    private function relatedPosts(array $query, ?WP_Post $current): array
    {
        $relatedTo = $this->relationOf($query);
        if ($current === null || $relatedTo === '' || !taxonomy_exists($relatedTo)) {
            return [];
        }
        // postType "post" è il default dei settings: con relatedTo vale il tipo del post corrente, se usa la tassonomia.
        // Vale il tipo corrente anche quando la tassonomia non appartiene al tipo indicato.
        $postType = sanitize_key($this->str($query['postType'] ?? null, 'post'));
        $currentFits = is_object_in_taxonomy($current->post_type, $relatedTo);
        if (($postType === 'post' && $currentFits) || !is_object_in_taxonomy($postType, $relatedTo)) {
            $query['postType'] = $current->post_type;
        }
        $args = $this->args($query);
        if ($args === null) {
            return [];
        }

        $terms = get_the_terms($current, $relatedTo);
        $ids = [];
        foreach (is_array($terms) ? $terms : [] as $term) {
            if ($term instanceof WP_Term) {
                $ids[] = $term->term_id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $clauses = [['taxonomy' => $relatedTo, 'field' => 'term_id', 'terms' => $ids, 'operator' => 'IN']];
        $fixed = $this->fixedClause($query);
        if ($fixed !== null) {
            $clauses[] = $fixed;
        }
        if (isset($args['tax_query'])) {
            // Condizioni tax: di settings.where, in AND.
            $clauses[] = $args['tax_query'];
        }
        $args['tax_query'] = count($clauses) > 1 ? ['relation' => 'AND', ...$clauses] : $clauses;
        $args['post__not_in'] = [$current->ID];

        return $this->run($args);
    }

    /**
     * @param array<string,mixed> $settings
     * @return list<WP_Post>
     */
    private function posts(array $settings): array
    {
        $args = $this->args($settings);
        if ($args === null) {
            return [];
        }

        $fixed = $this->fixedClause($settings);
        if ($fixed !== null) {
            $args['tax_query'] = ['relation' => 'AND', $fixed, ...(isset($args['tax_query']) ? [$args['tax_query']] : [])];
        }

        return $this->run($args);
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<string,mixed>|null null se il tipo di post non è ammesso
     */
    private function args(array $settings): ?array
    {
        $postType = sanitize_key($this->str($settings['postType'] ?? null, 'post'));
        // Stessa regola delle collezioni: tipi pubblici o del modello, mai tipi di sistema (niente coupon, blocchi, sezioni).
        if (!CollectionQuery::postTypeAllowed($postType)) {
            return null;
        }

        $perPage = $settings['perPage'] ?? self::DEFAULT_PER_PAGE;
        if (!is_int($perPage)) {
            $perPage = self::DEFAULT_PER_PAGE;
        }
        $perPage = max(1, min(self::PER_PAGE_CEILING, $perPage));

        $fields = $this->fieldIndex($postType);
        $requested = $this->str($settings['orderby'] ?? null, 'date');
        $orderby = $this->orderbyValid($requested, $fields) ? $requested : 'date';
        // settings.order sceglie il verso; senza, date e field: decrescenti, title e menu_order crescenti.
        $order = match ($settings['order'] ?? null) {
            'asc' => 'ASC',
            'desc' => 'DESC',
            default => in_array($orderby, ['title', 'menu_order'], true) ? 'ASC' : 'DESC',
        };

        $args = [
            'post_type' => $postType,
            'post_status' => 'publish',
            'posts_per_page' => $perPage,
            'orderby' => 'date',
            'order' => $order,
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            // Un post protetto da password non entra negli elenchi: la scheda mostrerebbe estratto e campi.
            'has_password' => false,
        ];

        // Chi non è collegato non vede nessun post dell'elenco: mai tutti i post.
        $userId = Viewer::id();
        if ($userId === 0 && $this->currentUserList($settings)) {
            return null;
        }

        // settings.where {expr}: nessuna chiamata a Where; il frammento si unisce a $args alla fine.
        $fragment = null;
        if (ExprWhere::isExpr($settings['where'] ?? null)) {
            $fragment = ExprWhere::args(ExprWhere::source($settings['where']) ?? '', $fields, WhereEnv::fromWordPress());
            if ($fragment === null) {
                return null;
            }
            $where = [];
        } else {
            // Condizioni non valide: saltate, l'errore è in validateNode.
            [$where] = Where::parse($settings['where'] ?? null, $fields, true);
        }
        $meta = Where::metaQuery($where, $fields);
        // then: seconda chiave, dopo orderby e prima della data. Con orderby date non ha effetto.
        $then = $this->str($settings['then'] ?? null, '');
        $thenValid = $orderby !== 'date' && $then !== '' && $this->orderbyValid($then, $fields);
        $thenOrder = ($settings['thenOrder'] ?? null) === 'desc' ? 'DESC' : 'ASC';
        // settings.orderBy {expr, dir} sostituisce orderby, then e order; vuoto, vale la forma vecchia.
        $orderKeys = ExprOrder::parse($settings['orderBy'] ?? null, $fields);
        if ($orderKeys !== []) {
            $ordered = ExprOrder::args($orderKeys, $fields);
            $args['orderby'] = $ordered['orderby'];
            $meta = [...$meta, ...$ordered['meta']];
        } elseif ($thenValid) {
            $keys = [];
            if ($orderby === 'title' || $orderby === 'menu_order') {
                $keys[$orderby] = $order;
            } else {
                $key = substr($orderby, 6);
                $meta[] = CollectionQuery::orderMetaClause($key, $fields[$key]);
                $keys['nc_order'] = $order;
            }
            if (str_starts_with($then, 'field:')) {
                $thenKey = substr($then, 6);
                $meta[] = CollectionQuery::orderMetaClause($thenKey, $fields[$thenKey], 'nc_then');
                $keys['nc_then'] = $thenOrder;
            } else {
                $keys[$then] = $thenOrder;
            }
            $args['orderby'] = [...$keys, 'date' => 'DESC'];
        } elseif ($orderby === 'title' || $orderby === 'menu_order') {
            $args['orderby'] = $orderby;
        } elseif (str_starts_with($orderby, 'field:')) {
            // Clausola nominata: i contenuti senza il campo restano nell'elenco.
            $key = substr($orderby, 6);
            $meta[] = CollectionQuery::orderMetaClause($key, $fields[$key]);
            $args['orderby'] = ['nc_order' => $order, 'date' => 'DESC'];
        }
        if ($meta !== []) {
            $args['meta_query'] = ['relation' => 'AND', ...$meta];
        }
        $tax = Where::taxQuery($where);
        if ($tax !== []) {
            $args['tax_query'] = ['relation' => 'AND', ...$tax];
        }
        if (($settings['author'] ?? null) === 'current') {
            $args['author'] = $userId;
        }
        if ($fragment !== null) {
            $args = ExprWhere::merge($args, $fragment);
        }

        return $args;
    }

    /**
     * Ordinamento ammesso come in nc/collection: date, title, menu_order o field:<chiave> di un campo
     * number, date, text o select.
     *
     * @param array<string,array<string,mixed>> $fields
     */
    private function orderbyValid(mixed $orderby, array $fields): bool
    {
        if (!is_string($orderby)) {
            return false;
        }
        if (in_array($orderby, ['date', 'title', 'menu_order'], true)) {
            return true;
        }
        if (!str_starts_with($orderby, 'field:')) {
            return false;
        }

        return in_array($fields[substr($orderby, 6)]['type'] ?? null, ['number', 'date', 'text', 'select'], true);
    }

    /** Il campo relation esiste in almeno un tipo del modello: il runtime usa il tipo del post corrente. */
    private function relationExists(string $key): bool
    {
        foreach (get_post_types() as $type) {
            if (CollectionQuery::postTypeAllowed($type) && ($this->fieldIndex($type)[$key]['type'] ?? null) === 'relation') {
                return true;
            }
        }

        return false;
    }

    /**
     * Campi del modello per tipo di post, per chiave.
     *
     * @return array<string,array<string,mixed>>
     */
    private function fieldIndex(string $postType): array
    {
        $index = [];
        foreach (FieldValues::fieldsFor(['postType' => $postType]) as $field) {
            if (is_string($field['key'] ?? null)) {
                $index[$field['key']] = $field;
            }
        }

        return $index;
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<string,string>|null
     */
    private function fixedClause(array $settings): ?array
    {
        $taxonomy = sanitize_key($this->str($settings['taxonomy'] ?? null, ''));
        $term = sanitize_title($this->str($settings['term'] ?? null, ''));
        if ($taxonomy === '' || $term === '' || !taxonomy_exists($taxonomy)) {
            return null;
        }

        return ['taxonomy' => $taxonomy, 'field' => 'slug', 'terms' => $term];
    }

    /**
     * @param array<string,mixed> $args
     * @return list<WP_Post>
     */
    private function run(array $args): array
    {
        $found = [];
        foreach ((new WP_Query($args))->posts ?? [] as $post) {
            if ($post instanceof WP_Post) {
                $found[] = $post;
            }
        }

        return $found;
    }

    /** @return array<string,mixed>|null */
    private function template(Node $node, RenderContext $ctx): ?array
    {
        $card = $this->cardNode($node);

        return $card === null ? null : $ctx->template($card);
    }

    /** La scheda è il primo figlio che non sia nc/collection-empty. */
    private function cardNode(Node $node): ?Node
    {
        foreach ($node->children as $child) {
            if ($child->type !== self::EMPTY) {
                return $child;
            }
        }

        return null;
    }

    /** Caso vuoto: il figlio nc/collection-empty compilato in <div class="nc-query__empty">, oppure il testo di settings.empty. */
    private function emptyHtml(Node $node, RenderContext $ctx, string $empty): string
    {
        foreach ($node->children as $child) {
            if ($child->type === self::EMPTY) {
                return '<div class="nc-query__empty">' . $ctx->renderChildren($child) . '</div>';
            }
        }

        return $empty === '' ? '' : '<div class="nc-query__empty"><p>' . esc_html($empty) . '</p></div>';
    }

    /**
     * Caso vuoto dello slot: lista di template con il div nc-query__empty attorno al figlio nc/collection-empty,
     * oppure il testo di settings.empty come HTML.
     *
     * @return list<array<string,mixed>>|string
     */
    private function emptyData(Node $node, RenderContext $ctx, string $empty): array|string
    {
        foreach ($node->children as $child) {
            if ($child->type === self::EMPTY) {
                $templates = [['html' => '<div class="nc-query__empty">', 'slots' => []]];
                foreach ($child->children as $item) {
                    $templates[] = $ctx->template($item);
                }
                $templates[] = ['html' => '</div>', 'slots' => []];

                return $templates;
            }
        }

        return $empty === '' ? '' : '<div class="nc-query__empty"><p>' . esc_html($empty) . '</p></div>';
    }

    private function card(WP_Post $post): string
    {
        $image = '';
        $thumbId = (int) get_post_thumbnail_id($post);
        if ($thumbId > 0) {
            $image = wp_get_attachment_image($thumbId, 'medium_large', false, ['loading' => 'lazy']);
        }

        return '<article class="nc-query__item">' . $image
            . '<h2><a href="' . esc_url((string) get_permalink($post)) . '">' . esc_html(get_the_title($post)) . '</a></h2>'
            . '<p>' . esc_html(get_the_excerpt($post)) . '</p>'
            . '</article>';
    }

    public function validateNode(array $node, string $path): array
    {
        $children = is_array($node['children'] ?? null) ? array_values($node['children']) : [];
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $errors = [];
        // Un figlio nc/collection-empty (al massimo uno); tutti gli altri figli sono la scheda (al massimo una).
        $cards = [];
        $empties = [];
        foreach ($children as $i => $child) {
            if (is_array($child) && ($child['type'] ?? null) === self::EMPTY) {
                $empties[] = $i;
            } else {
                $cards[] = $i;
            }
        }
        if (count($cards) > 1) {
            $errors[] = new ValidationError(
                "$path/children",
                __('nc/query accepts one child: the card', 'nucleo'),
                count($cards),
                [],
                __('wrap the card nodes in one nc/container or use a ref to a section', 'nucleo'),
                'card_missing',
            );
        }
        if (count($empties) > 1) {
            $errors[] = new ValidationError(
                "$path/children",
                __('nc/query accepts one nc/collection-empty child', 'nucleo'),
                count($empties),
                [],
                __('keep one nc/collection-empty child, with the content shown when there are no posts', 'nucleo'),
                'empty_repeated',
            );
        }
        $card = $children[$cards[0] ?? -1] ?? null;
        if (is_array($card)) {
            array_push($errors, ...CardRules::errors($card, "$path/children/{$cards[0]}"));
        }

        $postType = sanitize_key($this->str($settings['postType'] ?? null, 'post'));
        if (!CollectionQuery::postTypeAllowed($postType)) {
            $errors[] = new ValidationError(
                "$path/settings/postType",
                __('this post type cannot be listed by nc/query', 'nucleo'),
                $postType,
                [],
                __('use a public post type or a type of the content model', 'nucleo'),
                'unknown_post_type',
            );
        }

        $fields = $this->fieldIndex($postType);
        if (!$this->orderbyValid($settings['orderby'] ?? 'date', $fields)) {
            $errors[] = new ValidationError(
                "$path/settings/orderby",
                __('orderby accepts date, title, menu_order or field:<key> of a number, date, text or select field', 'nucleo'),
                $settings['orderby'] ?? null,
                [],
                __('use one of these values', 'nucleo'),
                'invalid_orderby',
            );
        }
        if (($settings['then'] ?? '') !== '' && !$this->orderbyValid($settings['then'] ?? null, $fields)) {
            $errors[] = new ValidationError(
                "$path/settings/then",
                __('then accepts date, title, menu_order or field:<key> of a number, date, text or select field', 'nucleo'),
                $settings['then'],
                [],
                __('use one of these values, or leave it empty', 'nucleo'),
                'invalid_then',
            );
        }
        if (isset($settings['thenOrder']) && !in_array($settings['thenOrder'], ['asc', 'desc'], true)) {
            $errors[] = new ValidationError(
                "$path/settings/thenOrder",
                __('thenOrder accepts asc or desc', 'nucleo'),
                $settings['thenOrder'],
                [],
                __('use asc or desc', 'nucleo'),
                'invalid_then',
            );
        }
        if (ExprWhere::isExpr($settings['where'] ?? null)) {
            array_push($errors, ...ExprWhere::errors($settings['where'], $postType, $fields, "$path/settings/where"));
        } else {
            [, $whereErrors] = Where::parse($settings['where'] ?? null, $fields, true);
            foreach ($whereErrors as $message) {
                $errors[] = new ValidationError(
                    "$path/settings/where",
                    $message,
                    $settings['where'] ?? null,
                    [],
                    __('each condition is {field, op, value} on a field of the content model', 'nucleo'),
                    'invalid_where',
                );
            }
        }
        array_push($errors, ...ExprOrder::errors($settings, $postType, $fields, "$path/settings/orderBy"));

        if (isset($settings['author']) && $settings['author'] !== 'current') {
            $errors[] = new ValidationError(
                "$path/settings/author",
                __('author accepts only current: the posts of the logged-in user', 'nucleo'),
                $settings['author'],
                [],
                __('use current, or leave author out', 'nucleo'),
                'invalid_author',
            );
        }

        $relation = $this->relationOf($settings);
        if (str_starts_with($relation, self::FIELD_PREFIX)) {
            $key = substr($relation, strlen(self::FIELD_PREFIX));
            if (!$this->relationExists($key)) {
                $errors[] = new ValidationError(
                    "$path/settings/relatedTo",
                    __('relatedTo field: must name a relation field of the content model', 'nucleo'),
                    $settings['relatedTo'] ?? null,
                    [],
                    __('use the key of a relation field of this post type, or a taxonomy slug', 'nucleo'),
                    'unknown_field',
                );
            }
        }

        if (isset($settings['group']) && $relation !== '') {
            $errors[] = new ValidationError(
                "$path/settings/group",
                __('group cannot be used with relatedTo', 'nucleo'),
                $settings['group'],
                [],
                __('remove group or relatedTo', 'nucleo'),
                'group_not_allowed',
            );
        }
        array_push($errors, ...GroupSpec::errors($settings['group'] ?? null, $postType, 24, "$path/settings/group"));

        return $errors;
    }

    private function str(mixed $value, string $default): string
    {
        return is_string($value) ? $value : $default;
    }
}
