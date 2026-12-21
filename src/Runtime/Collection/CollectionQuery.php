<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Content\FieldValues;
use Nucleo\Content\ModelRegistrar;
use Nucleo\Content\ModelRepository;
use Nucleo\Extend\Components;
use Nucleo\Runtime\CardRenderer;
use Nucleo\Runtime\Loop;
use Nucleo\Schema\JsonSchemaValidator;
use WP_Query;
use WP_Term;
use Nucleo\Runtime\Viewer;

/** Esegue la collezione: query, schede disegnate con CardRenderer, faccette e opzioni dei filtri. */
final class CollectionQuery
{
    public const COUNT_LIMIT = 1000;
    private const MAX_PAGES = 100;
    /** Tipi di contenuto di sistema, mai in una collezione anche se pubblici. */
    private const HIDDEN_TYPES = ['nucleo_section', 'nucleo_layout', 'nucleo_submission', 'wp_block', 'shop_coupon', 'shop_order'];
    /** Anno di un preset "year" (opzione del filtro o valore di stato). */
    private const YEAR_RE = '/\A\d{4}\z/';

    /**
     * @param array<string,mixed> $template modello della scheda {html, slots}
     * @param array{taxonomy: string, term: int}|null $context termine dell'archivio (settings.archive), null senza
     */
    public static function page(CollectionConfig $config, CollectionState $state, array $template, ?array $context = null): CollectionPage
    {
        $page = self::searchPage($config, $state, $template, $context);

        return $page->total > 0 ? $page : self::correctedPage($config, $state, $template, $context) ?? $page;
    }

    /**
     * Ricerca senza risultati con filters[].fuzzy: la stessa pagina con i refusi corretti. Null se non c'è nulla da
     * correggere o se neppure il testo corretto trova qualcosa, anche togliendo gli altri filtri.
     * @param array<string,mixed> $template
     * @param array{taxonomy: string, term: int}|null $context
     */
    private static function correctedPage(CollectionConfig $config, CollectionState $state, array $template, ?array $context): ?CollectionPage
    {
        $text = trim(CollectionView::searchText($config, $state));
        $filter = array_values(array_filter($config->filters, static fn (array $f): bool => $f['type'] === 'search'))[0] ?? null;
        if ($text === '' || $filter === null || !$filter['fuzzy'] || $config->source === 'component') {
            return null;
        }
        $terms = $config->source === 'terms';
        $taxonomies = array_values(array_filter($terms ? [$config->taxonomy] : $filter['searchTax'], [self::class, 'taxonomyAllowed']));
        if (!$terms && !self::postTypeAllowed($config->postType)) {
            return null;
        }
        // Senza tipo di contenuto il vocabolario ha solo i nomi dei termini.
        $fixed = SearchCorrection::correct($text, $terms || $filter['fuzzyWords'] === 'terms' ? '' : $config->postType, $taxonomies);
        if ($fixed === '') {
            return null;
        }
        $fixedState = new CollectionState([$filter['key'] => [$fixed]] + $state->values, $state->sort, $state->page);
        $page = self::searchPage($config, $fixedState, $template, $context);
        if ($page->total === 0) {
            // Zero per colpa degli altri filtri: la correzione vale lo stesso, e i conteggi mostrano dove sono i risultati.
            $alone = new CollectionState([$filter['key'] => [$fixed]], $state->sort, 1);
            if (count($state->values) < 2 || self::searchPage($config, $alone, $template, $context)->total === 0) {
                return null;
            }
        }

        return $page->withCorrected($fixed);
    }

    /**
     * @param array<string,mixed> $template
     * @param array{taxonomy: string, term: int}|null $context
     */
    private static function searchPage(CollectionConfig $config, CollectionState $state, array $template, ?array $context): CollectionPage
    {
        // Le schede leggono il testo cercato con collection.search.
        Loop::enterCollection(trim(CollectionView::searchText($config, $state)));
        try {
            return self::sourcePage($config, $state, $template, $context);
        } finally {
            Loop::leaveCollection();
        }
    }

    /**
     * @param array<string,mixed> $template
     * @param array{taxonomy: string, term: int}|null $context
     */
    private static function sourcePage(CollectionConfig $config, CollectionState $state, array $template, ?array $context): CollectionPage
    {
        if ($config->source === 'component') {
            return self::componentPage($config, $state, $template);
        }
        if ($config->source === 'terms') {
            return self::termPage($config, $state, $template);
        }
        if ($config->source !== 'posts' || !self::postTypeAllowed($config->postType)) {
            return new CollectionPage([], 0, 1, 1, [], []);
        }

        if ($config->group !== null) {
            return self::groupPage($config, $config->group, $state, $template, $context);
        }

        $page = max(1, $state->page);
        $query = new WP_Query(self::args($config, $state, $page, $context));
        $items = [];
        $posts = is_array($query->posts) ? $query->posts : [];
        foreach ($posts as $post) {
            if ($post instanceof \WP_Post) {
                $items[] = CardRenderer::render($template, $post);
            }
        }
        $total = (int) $query->found_posts;
        $options = self::options($config);

        return new CollectionPage(
            $items,
            $total,
            $page,
            min(self::MAX_PAGES, max(1, (int) ceil($total / $config->perPage))),
            self::countsWanted($config) ? self::counts($config, $state, $options, $context) : [],
            $options,
        );
    }

    /**
     * Pagina a gruppi (settings.group, docs/21-gruppi-e-citazioni.md, "Algoritmo"): più gruppi paginati per gruppi,
     * un solo gruppo paginato per schede. Le schede sono disegnate una volta per id, anche se stanno in due gruppi.
     *
     * @param array<string,mixed> $template
     * @param array{taxonomy: string, term: int}|null $context
     */
    private static function groupPage(CollectionConfig $config, GroupSpec $spec, CollectionState $state, array $template, ?array $context): CollectionPage
    {
        $scan = new WP_Query(array_merge(self::args($config, $state, 1, $context), [
            'fields' => 'ids',
            'posts_per_page' => self::COUNT_LIMIT,
            'paged' => 1,
        ]));
        $ids = [];
        foreach ($scan->posts ?? [] as $id) {
            $ids[] = is_int($id) ? $id : $id->ID;
        }
        $groups = GroupIndex::build($spec, $config->postType, $ids, self::chosenValues($config, $state, $spec));

        $page = max(1, $state->page);
        $pages = 1;
        $shown = [];
        if (count($groups) === 1) {
            $all = $groups[0]['ids'];
            $pages = min(self::MAX_PAGES, max(1, (int) ceil(count($all) / $config->perPage)));
            $slice = array_slice($all, ($page - 1) * $config->perPage, $config->perPage);
            $shown = [[
                'value' => $groups[0]['value'],
                'label' => $groups[0]['label'],
                'url' => $groups[0]['url'],
                'count' => $groups[0]['count'],
                'ids' => $slice,
                'more' => false,
            ]];
        } elseif ($groups !== []) {
            $pages = min(self::MAX_PAGES, max(1, (int) ceil(count($groups) / $spec->groups)));
            foreach (array_slice($groups, ($page - 1) * $spec->groups, $spec->groups) as $group) {
                $shown[] = [
                    'value' => $group['value'],
                    'label' => $group['label'],
                    'url' => $group['url'],
                    'count' => $group['count'],
                    'ids' => array_slice($group['ids'], 0, $spec->limit),
                    'more' => $group['count'] > $spec->limit,
                ];
            }
        }

        $cards = self::groupCards($config, $template, array_merge(...array_column($shown, 'ids')));
        $pageGroups = [];
        foreach ($shown as $group) {
            $items = [];
            foreach ($group['ids'] as $id) {
                if (isset($cards[$id])) {
                    $items[] = $cards[$id];
                }
            }
            $pageGroups[] = [
                'value' => $group['value'],
                'label' => $group['label'],
                'url' => $group['url'],
                'count' => $group['count'],
                'items' => $items,
                'more' => $group['more'],
            ];
        }

        // Con missing false il totale conta le schede dei gruppi, non quelle senza valore.
        $total = $spec->missing && self::chosenValues($config, $state, $spec) === []
            ? (int) $scan->found_posts
            : count(array_unique(array_merge([], ...array_column($groups, 'ids'))));
        $options = self::options($config);

        return new CollectionPage(
            [],
            $total,
            $page,
            $pages,
            self::countsWanted($config) ? self::counts($config, $state, $options, $context) : [],
            $options,
            $pageGroups,
        );
    }

    /**
     * Schede degli id mostrati nella pagina a gruppi, con una sola query: id => html.
     *
     * @param list<int> $ids
     * @param array<string,mixed> $template
     * @return array<int,string>
     */
    private static function groupCards(CollectionConfig $config, array $template, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $query = new WP_Query([
            'post_type' => $config->postType,
            'post_status' => 'publish',
            'post__in' => $ids,
            'posts_per_page' => count($ids),
            'orderby' => 'post__in',
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            'has_password' => false,
        ]);
        $cards = [];
        foreach (is_array($query->posts) ? $query->posts : [] as $post) {
            if ($post instanceof \WP_Post) {
                $cards[$post->ID] = CardRenderer::render($template, $post);
            }
        }

        return $cards;
    }

    /**
     * Valori scelti nel filtro sullo stesso campo (o tassonomia) del gruppo; [] senza un filtro scelto.
     *
     * @return list<string>
     */
    private static function chosenValues(CollectionConfig $config, CollectionState $state, GroupSpec $spec): array
    {
        $chosen = [];
        foreach ($state->values as $name => $value) {
            $filter = $config->filter((string) $name);
            if ($filter === null || isset($value['min'], $value['max'])) {
                continue;
            }
            $same = $spec->kind === 'field'
                ? $filter['type'] === 'field' && ($filter['field'] ?? null) === $spec->key
                : $filter['type'] === 'taxonomy' && ($filter['taxonomy'] ?? null) === $spec->key;
            if (!$same) {
                continue;
            }
            foreach ($value as $item) {
                if (is_string($item)) {
                    $chosen[] = $item;
                }
            }
        }

        return array_values(array_unique($chosen));
    }

    /**
     * Tipo di contenuto ammesso in nc/collection e nc/query: pubblico (viewable) o tipo del modello dei contenuti
     * anche non pubblico (public false, come le certificazioni da scaricare), mai di sistema.
     */
    public static function postTypeAllowed(string $postType): bool
    {
        if ($postType === '' || in_array($postType, self::HIDDEN_TYPES, true)) {
            return false;
        }

        return is_post_type_viewable($postType) || ModelRegistrar::registered('postType', $postType);
    }

    /** Tassonomia ammessa in una collezione di termini: registrata, pubblica, non nav_menu né wp_*. */
    public static function taxonomyAllowed(string $taxonomy): bool
    {
        return $taxonomy !== ''
            && taxonomy_exists($taxonomy)
            && is_taxonomy_viewable($taxonomy)
            && $taxonomy !== 'nav_menu'
            && !str_starts_with($taxonomy, 'wp_');
    }

    /**
     * Filtro search con sorgente termini: cerca nel nome del termine (#275).
     * @return array<string,string>
     */
    private static function termSearchArgs(CollectionConfig $config, CollectionState $state): array
    {
        $search = trim(CollectionView::searchText($config, $state));

        return $search === '' ? [] : ['name__like' => $search];
    }

    /**
     * Sorgente terms: i termini della tassonomia, ognuno disegnato come scheda. Niente filtri né conteggi.
     * @param array<string,mixed> $template
     */
    private static function termPage(CollectionConfig $config, CollectionState $state, array $template): CollectionPage
    {
        $empty = new CollectionPage([], 0, 1, 1, [], []);
        if (!self::taxonomyAllowed($config->taxonomy)) {
            return $empty;
        }
        $parent = self::parentArgs($config);
        if ($parent === null) {
            return $empty;
        }

        // Stessi argomenti per elenco e totale. hierarchical false: get_terms non aggiunge i padri vuoti con figli
        // pieni, che fields=count non conterebbe; il meta_key dell'ordinamento esclude gli stessi termini in entrambi.
        $args = array_merge(
            ['taxonomy' => $config->taxonomy, 'hide_empty' => $config->hideEmpty, 'hierarchical' => false],
            $parent,
            self::termOrderArgs($config),
            self::termSearchArgs($config, $state),
        );
        $count = get_terms(array_merge($args, ['fields' => 'count']));
        $total = is_numeric($count) ? (int) $count : 0;

        $page = max(1, $state->page);
        $terms = get_terms(array_merge($args, [
            'number' => $config->perPage,
            'offset' => ($page - 1) * $config->perPage,
        ]));
        $terms = is_array($terms) ? array_values(array_filter($terms, static fn (mixed $t): bool => $t instanceof WP_Term)) : [];
        self::primeTermImages($config->taxonomy, $terms);
        $items = [];
        foreach ($terms as $term) {
            $items[] = CardRenderer::render($template, $term);
        }

        return new CollectionPage(
            $items,
            $total,
            $page,
            min(self::MAX_PAGES, max(1, (int) ceil($total / $config->perPage))),
            [],
            [],
        );
    }

    /**
     * Allegati dei campi image dei termini in una sola query, prima delle schede (get_terms ha già letto le term meta).
     * @param list<WP_Term> $terms
     */
    private static function primeTermImages(string $taxonomy, array $terms): void
    {
        $keys = [];
        foreach (FieldValues::fieldsFor(['taxonomy' => $taxonomy]) as $field) {
            if (($field['type'] ?? null) === 'image' && is_string($field['key'] ?? null)) {
                $keys[] = $field['key'];
            }
        }
        $ids = [];
        foreach ($keys === [] ? [] : $terms as $term) {
            foreach ($keys as $key) {
                $id = get_term_meta($term->term_id, $key, true);
                if (is_numeric($id) && (int) $id > 0) {
                    $ids[] = (int) $id;
                }
            }
        }
        if ($ids !== []) {
            _prime_post_caches(array_values(array_unique($ids)), false, true);
        }
    }

    /**
     * Filtro parent di get_terms: vuoto per tutti, 0 per il primo livello, id del termine per un slug.
     * Null se lo slug non esiste: la pagina è vuota.
     * @return array<string,int>|null
     */
    private static function parentArgs(CollectionConfig $config): ?array
    {
        if ($config->parent === '') {
            return [];
        }
        if ($config->parent === '0') {
            return ['parent' => 0];
        }
        $term = get_term_by('slug', $config->parent, $config->taxonomy);

        return $term instanceof WP_Term ? ['parent' => (int) $term->term_id] : null;
    }

    /** @return array<string,mixed> */
    private static function termOrderArgs(CollectionConfig $config): array
    {
        $order = strtoupper($config->order);
        if (str_starts_with($config->orderby, 'field:')) {
            $name = substr($config->orderby, 6);
            $field = self::taxonomyField($config->taxonomy, $name);

            return [
                'meta_query' => self::orderMetaClause($name, $field),
                'orderby' => 'nc_order',
                'order' => $order,
            ];
        }

        return ['orderby' => $config->orderby, 'order' => $order];
    }

    /** Vero se la sorgente component dichiara perUser nello schema, o se il where {expr} legge l'utente. */
    public static function perUser(CollectionConfig $config): bool
    {
        if ($config->source === 'posts') {
            return $config->whereExpr !== '' && ExprWhere::reads($config->whereExpr)['user'] === true;
        }
        if ($config->source !== 'component') {
            return false;
        }
        $source = Components::instance()->dataSource($config->component);

        return ($source?->schema()['perUser'] ?? false) === true;
    }

    /**
     * Sorgente component (livello 4): i parametri dei filtri param passano dallo schema della DataSource.
     * @param array<string,mixed> $template
     */
    private static function componentPage(CollectionConfig $config, CollectionState $state, array $template): CollectionPage
    {
        $empty = new CollectionPage([], 0, 1, 1, [], []);
        $source = Components::instance()->dataSource($config->component);
        if ($source === null) {
            return $empty;
        }
        // Dati per utente: il visitatore anonimo riceve un elenco vuoto, senza leggere la sorgente.
        if (self::perUser($config) && Viewer::id() === 0) {
            return $empty;
        }
        $schema = $source->schema();
        $paramSchemas = $schema['params'];
        $params = self::params($config, $state, $paramSchemas);
        $errors = (new JsonSchemaValidator())->validate($params, ['type' => 'object', 'properties' => $paramSchemas]);
        if ($errors !== []) {
            return $empty;
        }

        $page = max(1, $state->page);
        $data = $source->read($params, $page, $config->perPage);
        $items = [];
        foreach ($data->items as $item) {
            $items[] = CardRenderer::render($template, $item);
        }

        return new CollectionPage(
            $items,
            $data->total,
            $page,
            min(self::MAX_PAGES, max(1, (int) ceil($data->total / $config->perPage))),
            [],
            self::paramOptions($config, $paramSchemas),
        );
    }

    /**
     * Valori dei filtri param nello stato, convertiti al type dello schema del parametro.
     * @param array<string,array<string,mixed>> $paramSchemas
     * @return array<string,mixed>
     */
    private static function params(CollectionConfig $config, CollectionState $state, array $paramSchemas): array
    {
        // Valori fissi di settings.params: un filtro attivo li sovrascrive.
        $params = [];
        foreach ($config->params as $name => $value) {
            $def = $paramSchemas[$name] ?? null;
            if ($def === null) {
                continue;
            }
            $values = [];
            foreach (is_array($value) ? $value : [$value] as $raw) {
                $converted = self::scalar(is_bool($raw) ? ($raw ? '1' : '0') : (string) $raw, $def);
                if ($converted !== null && (!isset($def['enum']) || in_array($converted, $def['enum'], true))) {
                    $values[] = $converted;
                }
            }
            if ($values !== []) {
                $params[$name] = is_array($value) ? $values : $values[0];
            }
        }
        foreach ($config->filters as $filter) {
            if ($filter['type'] !== 'param' || !isset($state->values[$filter['key']])) {
                continue;
            }
            $value = $state->values[$filter['key']];
            if ($filter['ui'] === 'range') {
                // Ui range: un parametro per estremo (param_min, param_max), col type dello schema di quella chiave.
                foreach (['min', 'max'] as $bound) {
                    $name = $filter['param'] . '_' . $bound;
                    $def = $paramSchemas[$name] ?? null;
                    if ($def === null || ($value[$bound] ?? '') === '') {
                        continue;
                    }
                    $converted = self::scalar($value[$bound], $def);
                    if ($converted !== null) {
                        $params[$name] = $converted;
                    }
                }
                continue;
            }

            $def = $paramSchemas[$filter['param']] ?? null;
            if ($def === null) {
                continue;
            }
            $values = [];
            foreach ($value as $raw) {
                $converted = self::scalar($raw, $def);
                if ($converted !== null && (!isset($def['enum']) || in_array($converted, $def['enum'], true))) {
                    $values[] = $converted;
                }
            }
            if ($values === []) {
                continue;
            }
            // Ui text: un solo testo, come la ricerca.
            $params[$filter['param']] = $filter['multiple'] && $filter['ui'] !== 'text' ? $values : $values[0];
        }

        return $params;
    }

    /**
     * Stringa dello stato convertita al type dello schema; null se non si converte.
     * @param array<string,mixed> $def
     */
    private static function scalar(mixed $raw, array $def): int|float|bool|string|null
    {
        if (!is_string($raw)) {
            return null;
        }

        return match ($def['type'] ?? 'string') {
            'integer' => preg_match('/\A-?\d{1,15}\z/', $raw) === 1 ? (int) $raw : null,
            'number' => is_numeric($raw) ? (float) $raw : null,
            'boolean' => match ($raw) {
                '1', 'true' => true,
                '0', 'false' => false,
                default => null,
            },
            default => $raw,
        };
    }

    /**
     * Opzioni dei filtri param con enum: {value, label=value}.
     * @param array<string,array<string,mixed>> $paramSchemas
     * @return array<string,list<array{value:string,label:string}>>
     */
    private static function paramOptions(CollectionConfig $config, array $paramSchemas): array
    {
        $options = [];
        foreach ($config->filters as $filter) {
            $enum = $filter['type'] === 'param' ? ($paramSchemas[$filter['param']]['enum'] ?? null) : null;
            if (!is_array($enum)) {
                continue;
            }
            $options[$filter['key']] = array_values(array_map(
                static fn (mixed $value): array => ['value' => (string) $value, 'label' => (string) $value],
                $enum,
            ));
        }

        return $options;
    }

    /**
     * @param array{taxonomy: string, term: int}|null $context
     * @return array<string,mixed>
     */
    private static function args(CollectionConfig $config, CollectionState $state, int $page, ?array $context): array
    {
        $sort = self::sortArgs($config, $state);
        $args = array_merge(
            [
                'post_type' => $config->postType,
                'post_status' => 'publish',
                'posts_per_page' => $config->perPage,
                'paged' => $page,
                'ignore_sticky_posts' => true,
                'has_password' => false,
            ],
            $sort['args'],
            self::filterArgs($config, $state, $context),
        );
        if ($sort['meta'] !== null) {
            // Le clausole di ordinamento entrano in AND con le meta_query dei filtri e del where.
            $args['meta_query'] = ['relation' => 'AND', ...(isset($args['meta_query']) ? [$args['meta_query']] : []), ...$sort['meta']];
        }
        $args['orderby'] = self::tieBreak($args['orderby'] ?? 'date', (string) ($args['order'] ?? 'DESC'));

        return $args;
    }

    /**
     * Spareggio stabile: a parità di chiave (stessa data, stesso valore) l'ordine segue l'ID,
     * così non cambia da una ricompilazione all'altra né fra le pagine. Gli ordini senza chiave
     * (rand, none, post__in, post_name__in) e quelli che hanno già l'ID restano come sono.
     * @param mixed $orderby
     * @return mixed
     */
    public static function tieBreak(mixed $orderby, string $order): mixed
    {
        $keyless = ['rand', 'none', 'post__in', 'post_name__in', 'post_parent__in', 'ID'];
        $direction = strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';
        if (is_string($orderby)) {
            $orderby = trim($orderby);
            if ($orderby === '' || str_contains($orderby, ' ') || in_array($orderby, $keyless, true) || str_starts_with($orderby, 'RAND(')) {
                return $orderby;
            }

            return [$orderby => $direction, 'ID' => $direction];
        }
        if (!is_array($orderby) || $orderby === []) {
            return $orderby;
        }
        foreach (array_keys($orderby) as $key) {
            if (in_array($key, $keyless, true) || (is_string($key) && str_starts_with($key, 'RAND('))) {
                return $orderby;
            }
        }
        $last = end($orderby);
        $orderby['ID'] = is_string($last) && strtoupper($last) === 'ASC' ? 'ASC' : 'DESC';

        return $orderby;
    }

    /**
     * Then (seconda chiave) vale solo per l'ordine di base: un'opzione d'ordine scelta dal visitatore lo sostituisce.
     * @return array{args: array<string,mixed>, meta: list<array<int|string,mixed>>|null}
     */
    private static function sortArgs(CollectionConfig $config, CollectionState $state): array
    {
        $orderby = $config->orderby;
        $order = $config->order;
        $then = $config->then;
        $thenOrder = $config->thenOrder;
        $visitorSort = false;
        foreach ($config->sorts as $sort) {
            if ($state->sort !== null && $sort['key'] === $state->sort) {
                $orderby = $sort['orderby'];
                $order = $sort['order'];
                $then = '';
                $visitorSort = true;
            }
        }

        if (!$visitorSort && $config->orderBy !== []) {
            // settings.orderBy (forma nuova) sostituisce orderby e then; l'ordine scelto dal visitatore resta prioritario.
            $ordered = ExprOrder::args($config->orderBy, CollectionConfig::modelFields($config->postType));

            return ['args' => ['orderby' => $ordered['orderby']], 'meta' => $ordered['meta'] === [] ? null : $ordered['meta']];
        }

        $args = ['order' => strtoupper($order)];
        if ($then !== '' && $orderby !== 'date') {
            // Due chiavi: orderby, poi then, poi la data come ultima riserva.
            $keys = [];
            $meta = [];
            if (str_starts_with($orderby, 'field:')) {
                $name = substr($orderby, 6);
                $meta[] = self::orderMetaClause($name, self::modelField($config->postType, $name));
                $keys['nc_order'] = strtoupper($order);
            } else {
                $keys[$orderby] = strtoupper($order);
            }
            if (str_starts_with($then, 'field:')) {
                $name = substr($then, 6);
                $meta[] = self::orderMetaClause($name, self::modelField($config->postType, $name), 'nc_then');
                $keys['nc_then'] = strtoupper($thenOrder);
            } else {
                $keys[$then] = strtoupper($thenOrder);
            }
            $args['orderby'] = [...$keys, 'date' => 'DESC'];

            return ['args' => $args, 'meta' => $meta];
        }

        $meta = null;
        if (str_starts_with($orderby, 'field:')) {
            $name = substr($orderby, 6);
            $meta = [self::orderMetaClause($name, self::modelField($config->postType, $name))];
            $args['orderby'] = ['nc_order' => strtoupper($order), 'date' => 'DESC'];
        } else {
            $args['orderby'] = $orderby;
        }

        return ['args' => $args, 'meta' => $meta];
    }

    /**
     * Clausola meta_query nominata "nc_order" (o "nc_then") per ordinare per un campo: i contenuti senza il campo
     * restano nell'elenco (NOT EXISTS), in coda o in testa secondo l'ordine.
     * @param array<string,mixed>|null $field
     * @return array<int|string,mixed>
     */
    public static function orderMetaClause(string $key, ?array $field, string $name = 'nc_order'): array
    {
        $clause = ['key' => $key, 'compare' => 'EXISTS'];
        $type = match ($field['type'] ?? null) {
            'number' => 'NUMERIC',
            'date' => 'DATE',
            default => null,
        };
        if ($type !== null) {
            $clause['type'] = $type;
        }

        return ['relation' => 'OR', $name => $clause, ['key' => $key, 'compare' => 'NOT EXISTS']];
    }

    /**
     * Clausole dei filtri: tax_query, meta_query, date_query e s. Il termine dell'archivio e il where fisso
     * (settings.where) entrano in AND.
     * @param array{taxonomy: string, term: int}|null $context
     * @return array<string,mixed>
     */
    private static function filterArgs(CollectionConfig $config, CollectionState $state, ?array $context): array
    {
        $tax = [];
        $meta = [];
        $dates = [];
        $args = [];
        foreach ($state->values as $name => $value) {
            $name = (string) $name;
            $filter = $config->filter($name);
            if ($filter === null) {
                continue;
            }
            if (isset($value['min'], $value['max'])) {
                // Ui range: array{min,max}, stringa vuota = estremo assente.
                if ($filter['type'] === 'field') {
                    $meta[] = self::rangeClause($filter, $value);
                } elseif ($filter['type'] === 'date') {
                    if ($filter['field'] === '') {
                        $dates[] = self::dateRange($value);
                    } else {
                        $meta[] = self::rangeClause($filter, $value);
                    }
                }
                continue;
            }

            // Valori a lista: opzioni, preset di data o testo di ricerca.
            $value = array_values(array_filter($value, 'is_string'));
            if ($value === []) {
                continue;
            }
            if ($filter['type'] === 'taxonomy') {
                $tax[] = ['taxonomy' => $filter['taxonomy'], 'field' => 'slug', 'terms' => $value, 'operator' => 'IN'];
            } elseif ($filter['type'] === 'field' && $filter['fieldType'] === 'relation') {
                // Id interi positivi; uno slug (post_name) si risolve tra le destinazioni del campo, gli sconosciuti non contano.
                $ids = [];
                $slugs = [];
                foreach ($value as $item) {
                    if (preg_match('/\A[1-9]\d{0,18}\z/', $item) === 1) {
                        $ids[] = $item;
                    } elseif (preg_match('/\A[a-z0-9-]{1,200}\z/', $item) === 1) {
                        $slugs[] = $item;
                    }
                }
                // Gli slug si risolvono con una sola query.
                foreach (self::relationSlugIds($config->postType, $filter['field'], $slugs) as $id) {
                    $ids[] = (string) $id;
                }
                // Solo slug sconosciuti: nessun id valido, il filtro non trova nulla (id 0 non esiste).
                if ($ids === [] && $slugs !== []) {
                    $ids = ['0'];
                }
                if ($ids !== []) {
                    $meta[] = self::relationClause($config->postType, $filter, $ids);
                }
            } elseif ($filter['type'] === 'field') {
                $meta[] = self::optionClause($config->postType, $filter, $value);
            } elseif ($filter['type'] === 'date') {
                $clause = self::group(array_map(
                    static fn (string $preset): array => $filter['field'] === ''
                        ? self::presetDateQuery($preset)
                        : self::presetMeta($filter['field'], $preset),
                    $value,
                ));
                if ($filter['field'] === '') {
                    $dates[] = $clause;
                } else {
                    $meta[] = $clause;
                }
            } elseif ($filter['type'] === 'search') {
                $args['s'] = $value[0];
                self::searchTaxFilter($config, $filter, $value[0]);
            }
        }

        if ($context !== null) {
            $tax[] = ['taxonomy' => $context['taxonomy'], 'field' => 'term_id', 'terms' => [$context['term']], 'operator' => 'IN'];
        }
        $meta = [...$meta, ...Where::metaQuery($config->where, CollectionConfig::modelFields($config->postType))];
        $tax = [...$tax, ...Where::taxQuery($config->where)];
        if ($tax !== []) {
            $args['tax_query'] = ['relation' => 'AND', ...$tax];
        }
        if ($meta !== []) {
            $args['meta_query'] = ['relation' => 'AND', ...$meta];
        }
        if ($dates !== []) {
            $args['date_query'] = ['relation' => 'AND', ...$dates];
        }
        if ($config->whereExpr !== '') {
            // Il where {expr} viene tradotto qui: vale per i risultati, i conteggi dei filtri e l'endpoint REST.
            $expr = ExprWhere::args($config->whereExpr, CollectionConfig::modelFields($config->postType), WhereEnv::fromWordPress());
            $args = ExprWhere::merge($args, $expr ?? ['post__in' => [0]]);
        }

        return $args;
    }

    /**
     * Ricerca anche nei termini delle tassonomie searchTax del filtro: il testo cerca nel nome dei termini (get_terms)
     * e i post con uno di quei termini entrano nei risultati. Filtro posts_search one-shot: si toglie alla prima query.
     * @param array<string,mixed> $filter
     */
    private static function searchTaxFilter(CollectionConfig $config, array $filter, string $search): void
    {
        $ids = [];
        foreach ($filter['searchTax'] as $taxonomy) {
            if (!is_string($taxonomy) || !self::taxonomyAllowed($taxonomy)) {
                continue;
            }
            $found = get_terms(['taxonomy' => $taxonomy, 'name__like' => $search, 'fields' => 'tt_ids', 'hide_empty' => false, 'number' => 50]);
            if (is_array($found)) {
                array_push($ids, ...array_map('intval', $found));
            }
        }
        if ($ids === []) {
            return;
        }

        $where = static function (string $sql, \WP_Query $query) use (&$where, $ids): string {
            global $wpdb;

            remove_filter('posts_search', $where, 10);
            if (!str_starts_with($sql, ' AND ')) {
                return $sql;
            }
            $in = implode(',', $ids);

            return ' AND (' . substr($sql, 5) . " OR {$wpdb->posts}.ID IN (SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ($in)))";
        };
        add_filter('posts_search', $where, 10, 2);
    }

    /** Conteggi delle faccette: con config->counts, o se un filtro nasconde le opzioni vuote (empty hide). */
    private static function countsWanted(CollectionConfig $config): bool
    {
        foreach ($config->filters as $filter) {
            if ($filter['empty'] === 'hide') {
                return true;
            }
        }

        return $config->counts;
    }

    /**
     * @param array<string,mixed> $filter
     * @param array{min:string,max:string} $range
     * @return array<string,mixed>
     */
    private static function rangeClause(array $filter, array $range): array
    {
        $clause = [
            'key' => $filter['field'],
            'type' => $filter['fieldType'] === 'date' ? 'DATE' : 'NUMERIC',
        ];
        if ($range['min'] !== '' && $range['max'] !== '') {
            return $clause + ['value' => [$range['min'], $range['max']], 'compare' => 'BETWEEN'];
        }
        if ($range['min'] !== '') {
            return $clause + ['value' => $range['min'], 'compare' => '>='];
        }

        return $clause + ['value' => $range['max'], 'compare' => '<='];
    }

    /**
     * Select e boolean: il select multiplo del modello salva un array, quindi OR di LIKE sul valore serializzato.
     * @param array<string,mixed> $filter
     * @param list<string> $values
     * @return array<int|string,mixed>
     */
    private static function optionClause(string $postType, array $filter, array $values): array
    {
        $key = $filter['field'];
        $field = self::modelField($postType, $key);
        if ($filter['fieldType'] === 'select' && ($field['multiple'] ?? false) === true) {
            global $wpdb;

            return self::group(array_map(
                static fn (string $value): array => ['key' => $key, 'value' => '"' . $wpdb->esc_like($value) . '"', 'compare' => 'LIKE'],
                $values,
            ));
        }
        if (count($values) === 1) {
            return ['key' => $key, 'value' => $values[0], 'compare' => '='];
        }

        return ['key' => $key, 'value' => $values, 'compare' => 'IN'];
    }

    /**
     * Relazione a un contenuto: campo singolo con '=' o IN sull'id; campo multiplo (array salvato) con OR di '=',
     * LIKE su "id" e LIKE su i:id; come Where::currentUserClause.
     * @param array<string,mixed> $filter
     * @param list<string> $ids
     * @return array<int|string,mixed>
     */
    private static function relationClause(string $postType, array $filter, array $ids): array
    {
        $key = $filter['field'];
        $field = self::modelField($postType, $key);
        if (($field['multiple'] ?? false) !== true) {
            return count($ids) === 1
                ? ['key' => $key, 'value' => $ids[0], 'compare' => '=']
                : ['key' => $key, 'value' => $ids, 'compare' => 'IN'];
        }
        $clauses = [];
        foreach ($ids as $id) {
            $clauses[] = ['key' => $key, 'value' => $id, 'compare' => '='];
            $clauses[] = ['key' => $key, 'value' => '"' . $id . '"', 'compare' => 'LIKE'];
            $clauses[] = Where::serializedListClause($key, (string) $id);
        }

        return self::group($clauses);
    }

    /**
     * @param array{min:string,max:string} $range
     * @return array<string,mixed>
     */
    private static function dateRange(array $range): array
    {
        $clause = ['inclusive' => true];
        if ($range['min'] !== '') {
            $clause['after'] = $range['min'];
        }
        if ($range['max'] !== '') {
            $clause['before'] = $range['max'];
        }

        return $clause;
    }

    /**
     * Preset senza campo: date_query sulla data del post.
     * @return array<string,mixed>
     */
    private static function presetDateQuery(string $preset): array
    {
        if (preg_match(self::YEAR_RE, $preset) === 1) {
            return ['year' => (int) $preset];
        }
        $today = current_time('Y-m-d');
        if ($preset === 'upcoming') {
            return ['after' => $today, 'inclusive' => true];
        }
        if ($preset === 'past') {
            return ['before' => $today, 'inclusive' => false];
        }

        return ['year' => (int) substr($today, 0, 4), 'month' => (int) substr($today, 5, 2)];
    }

    /**
     * Preset con campo data del tipo: meta_query di tipo DATE.
     * @return array<string,mixed>
     */
    private static function presetMeta(string $field, string $preset): array
    {
        if (preg_match(self::YEAR_RE, $preset) === 1) {
            return ['key' => $field, 'value' => [$preset . '-01-01', $preset . '-12-31'], 'compare' => 'BETWEEN', 'type' => 'DATE'];
        }
        $today = current_time('Y-m-d');
        if ($preset === 'upcoming') {
            return ['key' => $field, 'value' => $today, 'compare' => '>=', 'type' => 'DATE'];
        }
        if ($preset === 'past') {
            return ['key' => $field, 'value' => $today, 'compare' => '<', 'type' => 'DATE'];
        }
        $first = substr($today, 0, 8) . '01';
        $last = (new \DateTimeImmutable($first))->format('Y-m-t');

        return ['key' => $field, 'value' => [$first, $last], 'compare' => 'BETWEEN', 'type' => 'DATE'];
    }

    /**
     * Una clausola sola, oppure OR delle clausole.
     * @param list<array<string,mixed>> $clauses
     * @return array<int|string,mixed>
     */
    private static function group(array $clauses): array
    {
        if (count($clauses) === 1) {
            return $clauses[0];
        }
        if ($clauses === []) {
            return [];
        }

        return ['relation' => 'OR', ...$clauses];
    }

    /**
     * Conteggi per i filtri taxonomy e select/boolean, con gli altri filtri attivi. Il valore '' è la voce che azzera
     * il filtro a scelta singola: il totale senza quel filtro.
     * @param array<string,list<array{value:string,label:string}>> $options
     * @param array{taxonomy: string, term: int}|null $context
     * @return array<string,array<string,int>>
     */
    private static function counts(CollectionConfig $config, CollectionState $state, array $options, ?array $context): array
    {
        $counts = [];
        // Archivio di termine con l'archivio del tipo: il filtro della stessa tassonomia porta a quell'archivio
        // (CollectionView::archive), quindi le sue opzioni contano i contenuti senza il termine corrente.
        $free = $context !== null && is_string(get_post_type_archive_link($config->postType));
        foreach ($config->filters as $filter) {
            $key = $filter['key'];
            if ($filter['type'] === 'taxonomy') {
                $own = $free && $context !== null && $filter['taxonomy'] === $context['taxonomy'];
                $free = $free && !$own;
                $scope = $own ? null : $context;
                $ids = self::matchingIds($config, $state->without($key), $scope);
                $counts[$key] = self::termCounts($ids, $filter['taxonomy']);
            } elseif ($filter['type'] === 'field' && in_array($filter['fieldType'], ['select', 'boolean', 'relation'], true)) {
                $scope = $context;
                $ids = self::matchingIds($config, $state->without($key), $scope);
                $counts[$key] = self::metaCounts($ids, $filter['field']);
            } else {
                continue;
            }
            // Ogni opzione ha un conteggio, 0 se nessun risultato.
            foreach ($options[$key] ?? [] as $option) {
                $counts[$key][$option['value']] ??= 0;
            }
            if (!$filter['multiple']) {
                $counts[$key][''] = count($ids) < self::COUNT_LIMIT ? count($ids) : self::matchingTotal($config, $state->without($key), $scope);
            }
        }

        return $counts;
    }

    /**
     * @param array{taxonomy: string, term: int}|null $context
     * @return list<int>
     */
    private static function matchingIds(CollectionConfig $config, CollectionState $state, ?array $context): array
    {
        $query = new WP_Query(array_merge(
            [
                'post_type' => $config->postType,
                'post_status' => 'publish',
                'posts_per_page' => self::COUNT_LIMIT,
                'fields' => 'ids',
                'orderby' => 'none',
                'no_found_rows' => true,
                'ignore_sticky_posts' => true,
                'has_password' => false,
            ],
            self::filterArgs($config, $state, $context),
        ));

        $ids = [];
        $posts = is_array($query->posts) ? $query->posts : [];
        foreach ($posts as $id) {
            if (is_int($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Totale esatto quando matchingIds si ferma a COUNT_LIMIT.
     * @param array{taxonomy: string, term: int}|null $context
     */
    private static function matchingTotal(CollectionConfig $config, CollectionState $state, ?array $context): int
    {
        $query = new WP_Query(array_merge(
            [
                'post_type' => $config->postType,
                'post_status' => 'publish',
                'posts_per_page' => 1,
                'fields' => 'ids',
                'orderby' => 'none',
                'ignore_sticky_posts' => true,
                'has_password' => false,
            ],
            self::filterArgs($config, $state, $context),
        ));

        return (int) $query->found_posts;
    }

    /**
     * @param list<int> $ids
     * @return array<string,int>
     */
    private static function termCounts(array $ids, string $taxonomy): array
    {
        $counts = [];
        if ($ids === []) {
            return $counts;
        }
        $terms = wp_get_object_terms($ids, $taxonomy, ['fields' => 'all_with_object_id']);
        if (!is_array($terms)) {
            return $counts;
        }
        foreach ($terms as $term) {
            if ($term instanceof WP_Term) {
                $counts[$term->slug] = ($counts[$term->slug] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @param list<int> $ids
     * @return array<string,int>
     */
    private static function metaCounts(array $ids, string $field): array
    {
        $counts = [];
        if ($ids === []) {
            return $counts;
        }
        update_meta_cache('post', $ids);
        foreach ($ids as $id) {
            $seen = [];
            foreach (get_post_meta($id, $field, false) as $raw) {
                foreach ((array) $raw as $value) {
                    if (is_scalar($value)) {
                        $seen[(string) $value] = true;
                    }
                }
            }
            foreach (array_keys($seen) as $value) {
                $counts[(string) $value] = ($counts[(string) $value] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Post referenziati dal campo relazione nei contenuti del tipo: value id, label titolo, ordinati per titolo.
     * @return list<array{value:string,label:string}>
     */
    /**
     * Tipi di contenuto a cui punta un campo relation del modello; tutti i tipi registrati se il modello non li indica.
     * @return list<string>
     */
    public static function relationTargets(string $postType, string $field): array
    {
        $types = self::modelField($postType, $field)['postTypes'] ?? null;
        $types = is_array($types) ? array_values(array_filter($types, 'is_string')) : [];

        return $types !== [] ? $types : array_values(get_post_types());
    }

    /**
     * Id dei contenuti pubblicati, senza password, con quegli slug tra le destinazioni del campo.
     * @param list<string> $slugs
     * @return list<int>
     */
    private static function relationSlugIds(string $postType, string $field, array $slugs): array
    {
        if ($slugs === []) {
            return [];
        }
        $posts = get_posts([
            'post_name__in' => array_values(array_unique($slugs)),
            'post_type' => self::relationTargets($postType, $field),
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => count($slugs),
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
        ]);

        return array_values(array_filter(array_map('intval', $posts), static fn (int $id): bool => $id > 0));
    }

    /**
     * Voci di un filtro relation: i contenuti citati dai risultati, nell'ordine del filtro (count = più citati).
     * @param array{field:string,optionFields:list<string>,orderby:string,order:string} $filter
     * @return list<array{value:string,label:string,fields?:array<string,array{value:string,label:string}>}>
     */
    private static function relationOptions(string $postType, array $filter): array
    {
        $field = $filter['field'];
        $fieldKeys = $filter['optionFields'];
        $query = new WP_Query([
            'post_type' => $postType,
            'post_status' => 'publish',
            'posts_per_page' => self::COUNT_LIMIT,
            'fields' => 'ids',
            'orderby' => 'none',
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            'has_password' => false,
        ]);
        $ids = [];
        foreach (is_array($query->posts) ? $query->posts : [] as $id) {
            if (is_int($id)) {
                $ids[] = $id;
            }
        }
        // Le chiavi numeriche diventano int: il controllo legge il testo.
        $counts = self::metaCounts($ids, $field);
        $referenced = array_filter(
            array_keys($counts),
            static fn (int|string $value): bool => preg_match('/\A[1-9]\d{0,18}\z/', (string) $value) === 1,
        );
        if ($referenced === []) {
            return [];
        }
        $posts = get_posts([
            'post__in' => array_map('intval', $referenced),
            // I tipi di destinazione del campo: 'any' escluderebbe i tipi fuori dalla ricerca, come quelli non pubblici.
            'post_type' => self::relationTargets($postType, $field),
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => -1,
            'orderby' => 'title',
            'order' => $filter['orderby'] === 'name' && $filter['order'] === 'desc' ? 'DESC' : 'ASC',
        ]);
        $options = [];
        $keys = [];
        foreach ($posts as $post) {
            if ($post instanceof \WP_Post) {
                $option = ['value' => (string) $post->ID, 'label' => $post->post_title];
                if ($fieldKeys !== []) {
                    $option['fields'] = self::optionFieldValues($fieldKeys, false, $post->ID, 'postType', $post->post_type);
                }
                $options[] = $option;
                $keys[] = self::optionSortKey($filter['orderby'], (int) ($counts[$post->ID] ?? 0), $post->post_title, static fn (string $key): mixed => get_post_meta($post->ID, $key, true));
            }
        }

        $first = $posts[0] ?? null;
        $sortField = $first instanceof \WP_Post ? self::fieldAt('postType', $first->post_type, substr($filter['orderby'], 6)) : null;

        return self::sortOptions($options, $keys, $filter['orderby'], $filter['order'], $sortField);
    }

    /** @return array<string,list<array{value:string,label:string,fields?:array<string,array{value:string,label:string}>}>> */
    private static function options(CollectionConfig $config): array
    {
        $options = [];
        foreach ($config->filters as $filter) {
            $key = $filter['key'];
            if ($filter['type'] === 'taxonomy') {
                $options[$key] = self::termOptions($filter);
            } elseif ($filter['type'] === 'field' && $filter['fieldType'] === 'select') {
                $options[$key] = self::fieldOptions(self::modelField($config->postType, $filter['field']));
            } elseif ($filter['type'] === 'field' && $filter['fieldType'] === 'relation') {
                $options[$key] = self::relationOptions($config->postType, $filter);
            } elseif ($filter['type'] === 'field' && $filter['fieldType'] === 'boolean') {
                $options[$key] = [['value' => '1', 'label' => $filter['label']]];
            } elseif ($filter['type'] === 'date' && $filter['ui'] !== 'range') {
                // Con il preset year le opzioni sono gli anni dei contenuti, al posto dei preset.
                $options[$key] = in_array('year', $filter['presets'], true)
                    ? self::yearOptions($config->postType, $filter['field'])
                    : array_map(
                        static fn (string $preset): array => ['value' => $preset, 'label' => self::presetLabel($preset)],
                        $filter['presets'],
                    );
            }
            if (isset($options[$key])) {
                $options[$key] = self::filterOptions($options[$key], $filter, $config->postType);
            }
        }

        return $options;
    }

    /**
     * Opzioni passate al filtro nucleo/collection/filter_options: si usano solo se ben formate, altrimenti restano quelle originali.
     * @param list<array{value:string,label:string,fields?:array<string,array{value:string,label:string}>}> $options
     * @param array<string,mixed> $filter
     * @return list<array{value:string,label:string,fields?:array<string,array{value:string,label:string}>}>
     */
    private static function filterOptions(array $options, array $filter, string $postType): array
    {
        $filtered = apply_filters('nucleo/collection/filter_options', $options, $filter, $postType);

        return self::wellFormedOptions($filtered, $filter['optionFields']) ? $filtered : $options;
    }

    /**
     * Vero se le opzioni sono una lista di {value, label} stringa, con fields solo per le chiavi in optionFields.
     * @param list<string> $fieldKeys
     */
    private static function wellFormedOptions(mixed $options, array $fieldKeys): bool
    {
        if (!is_array($options) || !array_is_list($options)) {
            return false;
        }
        foreach ($options as $option) {
            if (!is_array($option) || !is_string($option['value'] ?? null) || !is_string($option['label'] ?? null)) {
                return false;
            }
            if (!isset($option['fields'])) {
                continue;
            }
            if (!is_array($option['fields'])) {
                return false;
            }
            foreach ($option['fields'] as $fieldKey => $field) {
                if (!is_string($fieldKey) || !in_array($fieldKey, $fieldKeys, true) || !is_array($field)) {
                    return false;
                }
                if (!is_string($field['value'] ?? null) || !is_string($field['label'] ?? null)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Valori dei campi di un termine o di un post collegato: meta scalari non vuoti, con l'etichetta della select se presente.
     * @param list<string> $keys
     * @return array<string,array{value:string,label:string}>
     */
    private static function optionFieldValues(array $keys, bool $isTerm, int $id, string $location, string $name): array
    {
        $fields = [];
        foreach ($keys as $key) {
            $raw = $isTerm ? get_term_meta($id, $key, true) : get_post_meta($id, $key, true);
            if (is_bool($raw)) {
                $value = $raw ? '1' : '0';
            } elseif (is_int($raw) || is_float($raw) || is_string($raw)) {
                $value = trim((string) $raw);
            } else {
                continue;
            }
            if ($value === '') {
                continue;
            }
            $fields[$key] = ['value' => $value, 'label' => self::fieldLabel(self::fieldAt($location, $name, $key), $value)];
        }

        return $fields;
    }

    /**
     * Etichetta del valore nella select del campo; senza select, il valore stesso.
     * @param array<string,mixed>|null $field
     */
    private static function fieldLabel(?array $field, string $value): string
    {
        if (($field['type'] ?? null) !== 'select') {
            return $value;
        }
        foreach (self::fieldOptions($field) as $option) {
            if ($option['value'] === $value) {
                return $option['label'];
            }
        }

        return $value;
    }

    /**
     * Anni dei contenuti pubblicati, decrescenti: data del post se il campo è vuoto, altrimenti il campo data del modello.
     * @return list<array{value:string,label:string}>
     */
    private static function yearOptions(string $postType, string $field): array
    {
        global $wpdb;
        if ($field === '') {
            $rows = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT YEAR(p.post_date) FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status = 'publish' ORDER BY 1 DESC",
                $postType,
            ));
        } else {
            $rows = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT LEFT(pm.meta_value, 4) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status = 'publish' AND pm.meta_value <> '' ORDER BY 1 DESC",
                $field,
                $postType,
            ));
        }
        $options = [];
        foreach (is_array($rows) ? $rows : [] as $year) {
            $year = (string) $year;
            if (preg_match(self::YEAR_RE, $year) === 1) {
                $options[] = ['value' => $year, 'label' => $year];
            }
        }

        return $options;
    }

    /**
     * Voci di un filtro taxonomy: al più maxOptions, nell'ordine del filtro. Con field:<campo> legge i termini (fino a
     * OPTIONS_MAX), li ordina per il campo e poi taglia: così il taglio tiene i primi nell'ordine scelto.
     * @param array{taxonomy:string,optionFields:list<string>,orderby:string,order:string,maxOptions:int} $filter
     * @return list<array{value:string,label:string,fields?:array<string,array{value:string,label:string}>}>
     */
    private static function termOptions(array $filter): array
    {
        $taxonomy = $filter['taxonomy'];
        $fieldKeys = $filter['optionFields'];
        $byField = str_starts_with($filter['orderby'], 'field:');
        $terms = get_terms([
            'taxonomy' => $taxonomy,
            'hide_empty' => true,
            'number' => $byField ? CollectionConfig::OPTIONS_MAX : $filter['maxOptions'],
            'orderby' => $byField ? 'name' : $filter['orderby'],
            'order' => $byField ? 'ASC' : strtoupper($filter['order']),
        ]);
        $options = [];
        if (!is_array($terms)) {
            return $options;
        }
        $keys = [];
        foreach ($terms as $term) {
            if ($term instanceof WP_Term) {
                $option = ['value' => $term->slug, 'label' => $term->name];
                if ($fieldKeys !== []) {
                    $option['fields'] = self::optionFieldValues($fieldKeys, true, $term->term_id, 'taxonomy', $taxonomy);
                }
                $options[] = $option;
                $keys[] = self::optionSortKey($filter['orderby'], $term->count, $term->name, static fn (string $key): mixed => get_term_meta($term->term_id, $key, true));
            }
        }
        if (!$byField) {
            return $options;
        }

        return array_slice(
            self::sortOptions($options, $keys, $filter['orderby'], $filter['order'], self::taxonomyField($taxonomy, substr($filter['orderby'], 6))),
            0,
            $filter['maxOptions'],
        );
    }

    /**
     * Chiave d'ordine di una voce: il numero di contenuti per count, il valore del campo per field:<campo>, altrimenti
     * il nome. Un campo vuoto dà null: quelle voci vanno in fondo.
     * @param callable(string):mixed $meta
     */
    private static function optionSortKey(string $orderby, int $count, string $name, callable $meta): int|float|string|null
    {
        if ($orderby === 'count') {
            return $count;
        }
        if (!str_starts_with($orderby, 'field:')) {
            return $name;
        }
        $raw = $meta(substr($orderby, 6));

        return is_int($raw) || is_float($raw) || (is_string($raw) && trim($raw) !== '') ? (is_string($raw) ? trim($raw) : $raw) : null;
    }

    /**
     * Ordina le voci per le chiavi, con ordine stabile: a parità resta l'ordine di partenza (per nome). Con un campo
     * number o un valore numerico il confronto è numerico, altrimenti naturale senza maiuscole. I vuoti vanno in fondo.
     * @template T
     * @param list<T> $options
     * @param list<int|float|string|null> $keys
     * @param array<string,mixed>|null $field
     * @return list<T>
     */
    private static function sortOptions(array $options, array $keys, string $orderby, string $order, ?array $field): array
    {
        if ($orderby === 'name' || count($options) < 2) {
            return $options;
        }
        $numeric = $orderby === 'count' || ($field['type'] ?? null) === 'number';
        $positions = array_keys($options);
        usort($positions, static function (int $a, int $b) use ($keys, $numeric, $order): int {
            $left = $keys[$a];
            $right = $keys[$b];
            if ($left === null || $right === null) {
                return $left === $right ? $a <=> $b : ($left === null ? 1 : -1);
            }
            $cmp = $numeric || (is_numeric($left) && is_numeric($right))
                ? (float) $left <=> (float) $right
                : strnatcasecmp((string) $left, (string) $right);
            $cmp = $order === 'desc' ? -$cmp : $cmp;

            return $cmp !== 0 ? $cmp : $a <=> $b;
        });

        return array_map(static fn (int $i) => $options[$i], $positions);
    }

    /**
     * Etichetta di un'opzione del modello nella lingua corrente. Il filtro nucleo/model_text la legge da una mappa
     * già pronta (ModelTexts del plugin multilingua): nessuna query.
     * @param array<string,mixed>|null $field
     */
    private static function modelText(?array $field, string $value, string $label): string
    {
        $key = is_string($field['key'] ?? null) ? $field['key'] : '';
        $translated = $key === '' ? $label : apply_filters('nucleo/model_text', $label, 'field:' . $key . ':option:' . $value);

        return is_string($translated) && $translated !== '' ? $translated : $label;
    }

    /**
     * Opzioni del campo select del modello: voci stringa, oppure {value, label}.
     * @param array<string,mixed>|null $field
     * @return list<array{value:string,label:string}>
     */
    public static function fieldOptions(?array $field): array
    {
        $options = [];
        foreach ($field['options'] ?? [] as $option) {
            if (is_string($option)) {
                $options[] = ['value' => $option, 'label' => self::modelText($field, $option, $option)];
            } elseif (is_array($option) && is_string($option['value'] ?? null)) {
                $label = is_string($option['label'] ?? null) ? $option['label'] : $option['value'];
                $options[] = ['value' => $option['value'], 'label' => self::modelText($field, $option['value'], $label)];
            }
        }

        return $options;
    }

    private static function presetLabel(string $preset): string
    {
        return match ($preset) {
            'upcoming' => __('Upcoming', 'nucleo'),
            'past' => __('Past', 'nucleo'),
            default => __('This month', 'nucleo'),
        };
    }

    /** @return array<string,mixed>|null */
    private static function modelField(string $postType, string $key): ?array
    {
        return self::fieldAt('postType', $postType, $key);
    }

    /** @return array<string,mixed>|null campo del modello per la tassonomia (location taxonomy) */
    private static function taxonomyField(string $taxonomy, string $key): ?array
    {
        return self::fieldAt('taxonomy', $taxonomy, $key);
    }

    /**
     * Campo del modello di un gruppo localizzato su postType o taxonomy.
     * @return array<string,mixed>|null
     */
    private static function fieldAt(string $location, string $name, string $key): ?array
    {
        foreach (ModelRepository::model()['fieldGroups'] as $group) {
            if (($group['location'][$location] ?? null) !== $name) {
                continue;
            }
            foreach ($group['fields'] as $field) {
                if (($field['key'] ?? null) === $key) {
                    return $field;
                }
            }
        }

        return null;
    }
}
