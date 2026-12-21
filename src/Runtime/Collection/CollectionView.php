<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

use Nucleo\Bindings\BindSlot;
use Nucleo\Messages\MessageTemplate;
use Nucleo\Runtime\CardRenderer;

defined('ABSPATH') || exit;

/**
 * Markup della collezione (docs/15-dati-dinamici.md, "Markup").
 * $data: dati dello slot {node, config, template, empty, emptyNone, header, zero, hideZero, count, reset, countClass, resetClass, labels, class}.
 */
final class CollectionView
{
    /** Chiave di labels → chiave del messaggio, dove i nomi differiscono. */
    private const MESSAGE_KEYS = ['groupCountLabel' => 'groupCount', 'groupMissingLabel' => 'groupMissing', 'groupMoreLabel' => 'groupMore'];

    /** Preset del filtro data: con etichetta in labels, sostituisce il testo dell'opzione. */
    private const PRESETS = ['upcoming', 'past', 'month'];

    /**
     * @param array<string,mixed> $data
     * @param array{taxonomy: string, term: int}|null $context termine dell'archivio: va nell'endpoint firmato (ctx, sig)
     */
    public static function render(array $data, CollectionConfig $config, CollectionState $state, CollectionPage $page, int $doc, ?array $context = null): string
    {
        $extra = trim(is_string($data['class'] ?? null) ? $data['class'] : '');
        // Con data.layout la collection è composta: niente drawer né barra degli strumenti, solo le classi di base.
        $composed = is_array($data['layout'] ?? null);
        $class = trim(($composed ? 'nc-collection nc-collection--composed ' : 'nc-collection ') . $extra);
        if (!$composed && $config->mobileFilters === 'drawer') {
            $class .= ' nc-collection--drawer';
            if ($config->drawerSide !== 'full') {
                $class .= ' nc-collection--drawer-' . $config->drawerSide;
            }
        }
        if (!$composed && $config->mobileFilters === 'drawer' && $config->drawerFilters === 'expanded') {
            $class .= ' nc-collection--drawer-expanded';
        }
        if ($config->cardSize === 'small') {
            $class .= ' nc-collection--small';
        }
        if (!$composed && $config->toolbar !== null) {
            $class .= ' nc-collection--toolbar';
        }
        $view = $config->views[0];

        $attrs = ' data-nc-collection="' . self::e($config->node) . '"'
            . ' data-doc="' . $doc . '"'
            . ' data-prefix="' . self::e($config->prefix) . '"'
            . ' data-view="' . self::e($view) . '"'
            . ' data-found="' . $page->total . '"';
        if ($config->applyMode === 'deferred') {
            $attrs .= ' data-apply="deferred"';
        }
        $urlParams = [];
        foreach ($config->filters as $filter) {
            if ($filter['urlParam'] !== '') {
                $urlParams[] = $filter['urlParam'];
            }
            // Gli alias si tolgono dall'URL al primo aggiornamento: resta solo il nome attuale.
            array_push($urlParams, ...$filter['urlAliases']);
        }
        $urlParams = array_values(array_unique($urlParams));
        if ($urlParams !== []) {
            $attrs .= ' data-params="' . self::e(implode(' ', $urlParams)) . '"';
        }
        if ($doc > 0) {
            $endpoint = rest_url('nucleo/v1/collection/' . $doc . '/' . $config->node);
            if ($context !== null) {
                $sig = CollectionRest::signature($doc, $config->node, $context['taxonomy'], $context['term']);
                $endpoint .= '?ctx=' . rawurlencode($context['taxonomy'] . ':' . $context['term']) . '&sig=' . $sig;
            }
            $attrs .= ' data-endpoint="' . self::e($endpoint) . '"';
        }

        // Archivio di un termine: il filtro del termine mostra il valore come scelto (solo filtri e chip), il reset porta all'archivio.
        $view = null;
        $reset = '';
        $archive = $context !== null ? self::archive($config, $context) : null;
        if ($archive !== null) {
            $filter = $archive['filter'];
            $key = $filter['key'];
            $values = self::chosen($state, $key);
            if (!in_array($archive['value'], $values, true)) {
                $values[] = $archive['value'];
            }
            $view = new CollectionState(array_merge($state->values, [$key => $values]), $state->sort, $state->page);
            $query = $state->query($config);
            unset($query[$config->filterName($filter)]);
            $reset = self::e(add_query_arg($query, $archive['url']));
            $attrs .= ' data-archive-name="' . self::e($config->filterName($filter)) . '"'
                . ' data-archive-value="' . self::e($archive['value']) . '"'
                . ' data-archive-url="' . self::e($archive['url']) . '"';
        }

        // Corpo del form: l'albero del preset, oppure i pezzi nel layout della composizione.
        $body = $composed
            ? self::composed($data, $config, $state, $page, $view, $reset)
            : CollectionExpander::render(
                CollectionExpander::tree($config, $data),
                fn (array $part): string => self::part($part, $data, $config, $state, $page, '', $view, $reset)
            );

        return '<div class="' . self::e($class) . '"' . $attrs . '>'
            . '<form class="nc-collection__form" method="get" action="">'
            . $body
            . '</form>'
            . (($header = CardRenderer::parts($data['header'] ?? null)) !== '' ? '<div class="' . self::e(trim('nc-collection__header ' . self::className($data, 'headerClass', ''))) . '">' . $header . '</div>' : '')
            . '<div class="nc-collection__results" tabindex="-1">'
            . self::results($data, $config, $state, $page)
            . '</div>'
            . '<p class="nc-collection__status" role="status" aria-live="polite"></p>'
            . '</div>';
    }

    /**
     * Un pezzo (ADR-017, dati in CollectionPart): lo stesso HTML del preset, con le classi del nodo sulla radice e,
     * con $for (pezzo fuori dalla collection), data-nc-for sulla radice. Vuoto se il pezzo non ha nulla da mostrare.
     * @param array<string,mixed> $part
     * @param array<string,mixed> $data dati dello slot della collection
     * @param CollectionState|null $view stato con il valore dell'archivio: solo per filtri e chip; null = $state
     * @param string $reset href (già escapato) del link di reset; vuoto = "?"
     */
    public static function part(array $part, array $data, CollectionConfig $config, CollectionState $state, CollectionPage $page, string $for = '', ?CollectionState $view = null, string $reset = ''): string
    {
        $name = is_string($part['part'] ?? null) ? $part['part'] : '';
        $key = is_string($part['key'] ?? null) ? $part['key'] : '';
        $class = is_string($part['class'] ?? null) ? trim($part['class']) : '';
        // Icone del pezzo (CollectionPartRenderer::data), solo se il pezzo ha settings.icons.
        $icons = is_array($part['icons'] ?? null) ? $part['icons'] : [];
        $html = match ($name) {
            'filter' => self::filterPart($key, $icons, $data, $config, $view ?? $state, $page),
            'sort' => self::sortControl($data, $config, $state),
            'active' => self::activeChips($data, $config, $view ?? $state, $page),
            'apply' => '<button type="submit" class="nc-collection__apply">' . self::applyContent($data, 'apply', $config, $page, $icons) . '</button>',
            'views' => self::viewControl($data, $config),
            'count' => self::countPart($part, $data, $config, $state, $page),
            'reset' => self::resetPart($part, $reset),
            default => '',
        };

        // Conteggio e reset hanno la classe intera sul proprio tag: la classe del pezzo non va sulla radice.
        return self::onRoot($html, in_array($name, ['count', 'reset'], true) ? '' : $class, $for);
    }

    /**
     * Il composto: i pezzi nei segnaposto del layout (CardRenderer::parts); un id sconosciuto non stampa nulla.
     * @param array<string,mixed> $data
     */
    private static function composed(array $data, CollectionConfig $config, CollectionState $state, CollectionPage $page, ?CollectionState $view, string $reset): string
    {
        $parts = is_array($data['parts'] ?? null) ? $data['parts'] : [];

        return preg_replace_callback(
            CollectionPart::MARKER_RE,
            fn (array $m): string => is_array($parts[$m[1]] ?? null) ? self::part($parts[$m[1]], $data, $config, $state, $page, '', $view, $reset) : '',
            CardRenderer::parts($data['layout'])
        ) ?? '';
    }

    /**
     * Il filtro di tassonomia del termine dell'archivio, il suo slug e l'URL dell'archivio del tipo.
     * Null se manca uno dei tre: in quel caso l'archivio non cambia nulla.
     * @param array{taxonomy: string, term: int} $context
     * @return array{filter: array<string,mixed>, value: string, url: string}|null
     */
    private static function archive(CollectionConfig $config, array $context): ?array
    {
        $filter = null;
        foreach ($config->filters as $candidate) {
            if ($candidate['type'] === 'taxonomy' && $candidate['taxonomy'] === $context['taxonomy']) {
                $filter = $candidate;
                break;
            }
        }
        $term = get_term($context['term'], $context['taxonomy']);
        $url = get_post_type_archive_link($config->postType);
        if ($filter === null || !$term instanceof \WP_Term || !is_string($url) || $url === '') {
            return null;
        }

        return ['filter' => $filter, 'value' => $term->slug, 'url' => $url];
    }

    /**
     * Aggiunge la classe e data-nc-for al tag radice, subito dopo l'attributo class.
     */
    private static function onRoot(string $html, string $class, string $for): string
    {
        $end = strpos($html, '>');
        if ($end === false || ($class === '' && $for === '')) {
            return $html;
        }
        $head = substr($html, 0, $end);
        $rest = substr($html, $end);
        $extra = $for !== '' ? ' data-nc-for="' . self::e($for) . '"' : '';
        if (preg_match('/ class="[^"]*"/', $head, $m, PREG_OFFSET_CAPTURE) === 1) {
            $value = $class !== '' ? trim(substr($m[0][0], 8, -1) . ' ' . self::e($class)) : substr($m[0][0], 8, -1);
            $head = substr_replace($head, ' class="' . $value . '"' . $extra, $m[0][1], strlen($m[0][0]));
        } else {
            $head .= ($class !== '' ? ' class="' . self::e($class) . '"' : '') . $extra;
        }

        return $head . $rest;
    }

    /**
     * @param array<string,mixed> $icons icone del pezzo: ruolo search del pezzo nc/collection-filter
     * @param array<string,mixed> $data
     */
    private static function filterPart(string $key, array $icons, array $data, CollectionConfig $config, CollectionState $state, CollectionPage $page): string
    {
        foreach ($config->filters as $filter) {
            if ($filter['key'] === $key) {
                // Il pezzo nc/collection-filter (ruolo search) sovrascrive l'icona della ricerca di questo filtro soltanto.
                if (is_string($icons['search']['name'] ?? null)) {
                    $filter['icon'] = $icons['search']['name'];
                }
                return self::filterControl($data, $filter, $config, $state, $page);
            }
        }

        return '';
    }

    /**
     * Conteggio come nel preset: testo da count/zero del pezzo, classe intera del pezzo; display 'none' lo toglie.
     * @param array<string,mixed> $part
     * @param array<string,mixed> $data
     */
    private static function countPart(array $part, array $data, CollectionConfig $config, CollectionState $state, CollectionPage $page): string
    {
        $display = $part['countDisplay'] ?? 'visible';
        if ($display === 'none') {
            return '';
        }
        $hideZero = ($part['hideZero'] ?? false) === true;
        $class = trim(self::className($part, 'class', 'nc-collection-count') . ($display === 'screen-reader' ? ' screen-reader-text' : ''));

        return '<p class="' . self::e($class) . '"'
            . ($hideZero ? ' data-hide-zero' : '') . ($hideZero && $page->total === 0 ? ' hidden' : '') . '>'
            . self::e(self::countText(array_merge($data, $part), $page->total, self::usedText($config, $state, $page), self::shownCount($page))) . '</p>';
    }

    /** @param array<string,mixed> $part */
    private static function resetPart(array $part, string $href): string
    {
        $text = is_string($part['reset'] ?? null) ? $part['reset'] : '';

        return '<a class="' . self::e(self::className($part, 'class', 'nc-collection-reset')) . '" href="' . ($href !== '' ? $href : '?') . '">' . self::e($text !== '' ? $text : __('Reset filters', 'nucleo')) . '</a>';
    }

    /**
     * Contenuto di .nc-collection__results: elenco o stato vuoto, poi il pager. Con $append solo gli <li> e il pager.
     * @param array<string,mixed> $data
     */
    public static function results(array $data, CollectionConfig $config, CollectionState $state, CollectionPage $page, bool $append = false): string
    {
        $html = '';
        if (!$append && $page->corrected !== '') {
            $message = self::message($data, 'corrected');
            $html .= '<p class="nc-collection__corrected">' . self::e(
                $message !== null ? self::say($message, ['search' => $page->corrected]) : str_replace('{search}', $page->corrected, self::label($data, 'corrected'))
            ) . '</p>';
        }
        if ($config->group !== null && $page->groups !== []) {
            $html .= '<div class="nc-collection__groups">' . self::groups($data, $config, $state, $page, $config->group) . '</div>';
        } elseif ($page->items === []) {
            if (!$append && ($data['emptyNone'] ?? false) !== true) {
                $empty = CardRenderer::parts($data['empty'] ?? null);
                $html .= '<div class="' . self::e(trim('nc-collection__empty ' . self::className($data, 'emptyClass', ''))) . '">' . ($empty !== '' ? $empty : '<p>' . esc_html__('No results', 'nucleo') . '</p>') . '</div>';
            }
        } else {
            $items = '';
            foreach ($page->items as $item) {
                $items .= '<li class="nc-collection__item">' . $item . '</li>';
            }
            $html .= $append ? $items : '<ul class="nc-collection__items" role="list">' . $items . '</ul>';
        }

        if ($config->paging === 'pages' && $page->pages > 1) {
            $html .= self::pager($config, $state, $page);
        } elseif ($config->paging === 'more' && $page->page < $page->pages) {
            // Dentro .nc-collection__pager: lo script lo intercetta e lo sostituisce come il pager.
            $html .= '<div class="nc-collection__pager nc-collection__pager--more"><a class="nc-collection__more" href="'
                . self::href($config, $state, $page->page + 1) . '">' . self::e(self::label($data, 'more')) . '</a></div>';
        }

        return $html;
    }

    /**
     * Sezioni dei gruppi della pagina: schede, numero del gruppo e link «tutti» se il gruppo ha altre schede.
     * @param array<string,mixed> $data
     */
    private static function groups(array $data, CollectionConfig $config, CollectionState $state, CollectionPage $page, GroupSpec $spec): string
    {
        $html = '';
        foreach ($page->groups as $index => $group) {
            $cards = '';
            foreach ($group['items'] as $item) {
                $cards .= '<li class="nc-collection__item">' . $item . '</li>';
            }
            $label = $group['value'] === '' ? self::label($data, 'groupMissingLabel') : $group['label'];
            $groupMessage = self::message($data, 'groupCountLabel');
            $countText = !$spec->counts ? '' : ($groupMessage !== null
                ? self::say($groupMessage, ['count' => $group['count']])
                : self::fill(self::label($data, 'groupCountLabel'), $group['count']));
            $more = $group['more'] ? self::groupMore($data, $config, $state, $spec, $group['value']) : '';

            $html .= GroupView::section(
                'nc-collection',
                $config->node . '-' . $index,
                $spec,
                ['value' => $group['value'], 'label' => $label, 'url' => $group['url'], 'count' => $group['count']],
                '<ul class="nc-collection__items" role="list">' . $cards . '</ul>',
                $countText,
                $more,
            );
        }

        return $html;
    }

    /**
     * Link «tutti» del gruppo: il filtro sul campo (o tassonomia) del gruppo impostato sul valore, pagina 1.
     * Vuoto senza un filtro su quel campo o per il gruppo senza valore.
     * @param array<string,mixed> $data
     */
    private static function groupMore(array $data, CollectionConfig $config, CollectionState $state, GroupSpec $spec, string $value): string
    {
        if ($value === '') {
            return '';
        }
        foreach ($config->filters as $filter) {
            $matches = ($filter['type'] === 'field' && $filter['field'] === $spec->key)
                || ($filter['type'] === 'taxonomy' && $filter['taxonomy'] === $spec->key);
            if (!$matches) {
                continue;
            }
            $values = $state->values;
            $values[$filter['key']] = [$value];
            $next = new CollectionState($values, $state->sort, 1);

            return '<a href="' . self::href($config, $next, 1) . '" data-filter="' . self::e($filter['key']) . '" data-value="' . self::e($value) . '">'
                . self::e(self::label($data, 'groupMoreLabel')) . '</a>';
        }

        return '';
    }

    /**
     * Testo del conteggio: con zero e nessun risultato, zero (con {search}); count.one con 1, count.text altrimenti;
     * senza figlio count, labels.results; senza testi propri, la forma plurale tradotta (_n). I testi passano da fill().
     * @param array<string,mixed> $data
     */
    public static function countText(array $data, int $total, string $search = '', int $shown = 0): string
    {
        $data = self::boundCount($data);
        $remaining = max(0, $total - $shown);
        $zero = $data['zero'] ?? null;
        if ($total === 0 && is_string($zero) && $zero !== '') {
            return self::fill($zero, 0, false, $search, $remaining);
        }
        $count = $data['count'] ?? null;
        if (is_array($count)) {
            $one = is_string($count['one'] ?? null) ? $count['one'] : '';
            $text = is_string($count['text'] ?? null) ? $count['text'] : '';
            if ($total === 1 && $one !== '') {
                return self::fill($one, 1, false, $search, $remaining);
            }
            if ($text !== '') {
                return self::fill($text, $total, true, $search, $remaining);
            }
        }

        $message = self::message($data, 'results');
        if ($message !== null) {
            return self::say($message, ['count' => $total, 'search' => $search, 'remaining' => $remaining]);
        }
        $label = self::rawLabel($data, 'results');
        if ($label === '') {
            /* translators: %d: number of results. */
            return sprintf(_n('%d result', '%d results', $total, 'nucleo'), $total);
        }

        return self::fill($label, $total, true, $search, $remaining);
    }

    /**
     * Testi del conteggio con i bind letti nella richiesta (countBinds per chiave: text, one, zero): il valore prende il
     * posto del testo e riceve poi i segnaposto come un testo scritto; vuoto, vale la riserva del bind.
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function boundCount(array $data): array
    {
        $binds = $data['countBinds'] ?? null;
        if (!is_array($binds)) {
            return $data;
        }
        $count = is_array($data['count'] ?? null) ? $data['count'] : [];
        foreach (['text', 'one', 'zero'] as $key) {
            $spec = $binds[$key] ?? null;
            if (!is_array($spec)) {
                continue;
            }
            $value = BindSlot::resolve($spec) ?? '';
            if ($value === '') {
                $value = is_string($spec['fallback'] ?? null) ? $spec['fallback'] : '';
            }
            if ($key === 'zero') {
                $data['zero'] = $value;
            } else {
                $count[$key] = $value;
            }
        }
        $data['count'] = $count;

        return $data;
    }

    /**
     * Dati per il testo di stato dell'endpoint: nel composto i testi stanno nel pezzo conteggio dentro la collection.
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function statusData(array $data): array
    {
        foreach (is_array($data['parts'] ?? null) ? $data['parts'] : [] as $part) {
            if (is_array($part) && ($part['part'] ?? null) === 'count') {
                return array_merge($data, $part);
            }
        }

        return $data;
    }

    /**
     * Vero se il testo di stato legge la richiesta (un bind del conteggio): la risposta non va nelle cache condivise.
     * @param array<string,mixed> $data
     */
    public static function statusReadsRequest(array $data): bool
    {
        return is_array(self::statusData($data)['countBinds'] ?? null);
    }

    /**
     * Inserisce il numero nel testo.
     * - Due forme "singolare|plurale" (un solo | non preceduto da \): la prima con 1 risultato, la seconda con gli altri.
     *   Con più di un | il testo è una forma sola. \| è un | letterale.
     * - {count} e %d diventano il numero; %% è un % letterale.
     * - {search} diventa la ricerca della collezione (vuoto senza ricerca); {remaining} il numero non mostrato (minimo 0).
     * - Una forma senza segnaposto riceve il numero davanti ("prodotti" con 12 diventa "12 prodotti"). Fa eccezione
     *   la forma singolare quando la plurale ha un segnaposto: "Un prodotto|%d prodotti" con 1 resta "Un prodotto".
     *   Con $prefix false (count.one) il numero non va mai davanti.
     */
    public static function fill(string $template, int $total, bool $prefix = true, string $search = '', int $remaining = 0): string
    {
        $forms = preg_split('/(?<!\\\\)\|/', $template) ?: [$template];
        $text = $template;
        if (count($forms) === 2) {
            $text = trim($total === 1 ? $forms[0] : $forms[1]);
            if ($total === 1 && self::hasPlaceholder($forms[1])) {
                $prefix = false;
            }
        }
        $text = str_replace('\\|', '|', $text);
        $number = (string) $total;
        if (!self::hasPlaceholder($text)) {
            $text = str_replace('%%', '%', $text);

            return $prefix ? trim($number . ' ' . $text) : $text;
        }

        return (string) preg_replace_callback(
            '/%%|%d|\{count\}|\{search\}|\{remaining\}/',
            static fn (array $m): string => match ($m[0]) {
                '%%' => '%',
                '{search}' => $search,
                '{remaining}' => (string) $remaining,
                default => $number,
            },
            $text,
        );
    }

    /** {count}, {search}, {remaining} o %d non preceduto da un altro % (%%d è "%" seguito da "d"). */
    private static function hasPlaceholder(string $text): bool
    {
        return str_contains($text, '{count}') || str_contains($text, '{search}') || str_contains($text, '{remaining}')
            || preg_match('/(?<!%)(?:%%)*%d/', $text) === 1;
    }

    /** Ricerca della collezione (filtro di tipo search) dallo stato; vuota senza ricerca. */
    public static function searchText(CollectionConfig $config, CollectionState $state): string
    {
        foreach ($config->filters as $filter) {
            if ($filter['type'] === 'search') {
                $value = $state->values[$filter['key']] ?? [];

                return is_array($value) && is_string($value[0] ?? null) ? $value[0] : '';
            }
        }

        return '';
    }

    /** Testo che ha dato i risultati: quello corretto (filters[].fuzzy), altrimenti quello cercato. */
    public static function usedText(CollectionConfig $config, CollectionState $state, CollectionPage $page): string
    {
        return $page->corrected !== '' ? $page->corrected : self::searchText($config, $state);
    }

    /** Schede mostrate nella pagina: gli elementi, o quelle dei gruppi. */
    public static function shownCount(CollectionPage $page): int
    {
        $shown = count($page->items);
        foreach ($page->groups as $group) {
            $shown += count($group['items']);
        }

        return $shown;
    }

    /**
     * Etichetta da labels; vuota o assente, il testo predefinito tradotto a ogni richiesta (lingua del visitatore,
     * non di chi ha salvato). I preset delle date senza testo restano vuoti: vale l'etichetta dell'opzione.
     * @param array<string,mixed> $data
     */
    public static function label(array $data, string $key): string
    {
        $message = self::message($data, $key);
        if ($message !== null) {
            return self::say($message);
        }
        $labels = $data['labels'] ?? [];
        $text = is_array($labels) && is_string($labels[$key] ?? null) ? $labels[$key] : '';

        return $text !== '' ? $text : self::defaultLabel($key);
    }

    /** @param array<string,mixed> $data */
    public static function rawLabel(array $data, string $key): string
    {
        $message = self::message($data, $key);
        if ($message !== null) {
            return self::say($message);
        }
        $labels = $data['labels'] ?? [];

        return is_array($labels) && is_string($labels[$key] ?? null) ? $labels[$key] : '';
    }

    /**
     * Segmenti compilati del messaggio di una chiave di labels (docs/contracts/messages.md): testo del nodo, alias o
     * messaggio del sito. null senza: vale labels o il predefinito.
     * @param array<string,mixed> $data
     * @return list<string|array<string,mixed>>|null
     */
    private static function message(array $data, string $key): ?array
    {
        $messages = $data['messages'] ?? null;
        $segments = is_array($messages) ? ($messages[self::MESSAGE_KEYS[$key] ?? $key] ?? null) : null;

        return is_array($segments) && array_is_list($segments) ? $segments : null;
    }

    /**
     * Testo di un messaggio. Segmenti di solo testo: uniti senza caricare il motore.
     * @param list<string|array<string,mixed>> $segments
     * @param array<string,string|int|float|bool|null> $values
     */
    private static function say(array $segments, array $values = []): string
    {
        $text = '';
        foreach ($segments as $segment) {
            if (!is_string($segment)) {
                return MessageTemplate::render($segments, $values);
            }
            $text .= $segment;
        }

        return $text;
    }

    private static function defaultLabel(string $key): string
    {
        return match ($key) {
            'filters' => __('Filters', 'nucleo'),
            'apply' => __('Apply', 'nucleo'),
            'more' => __('Load more', 'nucleo'),
            'sort' => __('Sort by', 'nucleo'),
            'close' => __('Close', 'nucleo'),
            /* translators: {label} is replaced by the chosen value the chip removes. */
            'remove' => __('Remove {label}', 'nucleo'),
            'all' => __('All', 'nucleo'),
            'from' => __('From', 'nucleo'),
            'to' => __('To', 'nucleo'),
            'grid' => __('Grid', 'nucleo'),
            'rows' => __('Rows', 'nucleo'),
            'menuSearch' => __('Search options', 'nucleo'),
            'menuReset' => __('Clear', 'nucleo'),
            'menuApply' => __('Apply', 'nucleo'),
            'chosen' => __('Chosen', 'nucleo'),
            'allOptions' => __('All', 'nucleo'),
            'moreOptions' => __('+{count}', 'nucleo'),
            'index' => __('Initial letter', 'nucleo'),
            /* translators: {search} is replaced by the corrected search text. */
            'corrected' => __('Results for “{search}”', 'nucleo'),
            /* translators: number next to a group heading: singular|plural, %d is the number of results. */
            'groupCountLabel' => __('1 result|%d results', 'nucleo'),
            'groupMissingLabel' => __('Other', 'nucleo'),
            'groupMoreLabel' => __('See all', 'nucleo'),
            default => '',
        };
    }

    /**
     * Classe del nodo figlio (countClass, resetClass); senza figlio o con classe vuota, la classe di base.
     * @param array<string,mixed> $data
     */
    public static function className(array $data, string $key, string $fallback): string
    {
        $value = $data[$key] ?? null;
        $class = is_string($value) ? trim($value) : '';

        return $class !== '' ? $class : $fallback;
    }

    /**
     * Testo di un'opzione: per i filtri data, labels[valore preset] se non vuota.
     * @param array<string,mixed> $data
     */
    private static function optionLabel(array $data, string $type, string $value, string $label): string
    {
        if ($type === 'date' && in_array($value, self::PRESETS, true)) {
            $text = self::label($data, $value);
            if ($text !== '') {
                return $text;
            }
        }

        return $label;
    }

    /**
     * @param array<string,mixed> $data
     * @param array{key:string,label:string,type:string,ui:string,multiple:bool,taxonomy:string,field:string,fieldType:string,param:string,listMaxHeight?:string,urlParam:string,empty:string,count:string,presets:list<string>,placeholder:string,hideLabel:bool,badge:bool,menuSearch:bool,actions:bool,icon:string,optionFields?:list<string>,optionDetail?:string,facet?:string,index?:string,chosen?:bool,menuCount?:string,limit?:int,drawerUi?:string} $filter
     */
    private static function filterControl(array $data, array $filter, CollectionConfig $config, CollectionState $state, CollectionPage $page): string
    {
        $key = $filter['key'];
        $name = $config->filterName($filter);
        $label = self::e($filter['label']);
        $chosen = self::chosen($state, $key);
        $wrap = ' data-empty="' . self::e($filter['empty']) . '" data-count="' . self::e($filter['count']) . '"';
        $hide = $filter['empty'] === 'hide';
        $legendClass = $filter['hideLabel'] ? ' class="screen-reader-text"' : '';

        if ($filter['ui'] === 'range') {
            return self::rangeControl($data, $filter, $config, $state);
        }

        if ($filter['type'] === 'search' || $filter['ui'] === 'text') {
            $type = $filter['type'] === 'search' ? 'search' : 'text';
            $maxlength = $type === 'search' ? ' maxlength="100"' : '';
            $placeholder = $filter['placeholder'] !== '' ? ' placeholder="' . self::e($filter['placeholder']) . '"' : '';
            $input = '<input class="nc-collection__search" type="' . $type . '" name="' . self::e($name) . '" value="' . self::e($chosen[0] ?? '') . '"' . $maxlength . $placeholder . '>';
            // Icona della ricerca: senza svg (nome sconosciuto) né involucro né classe.
            $svg = $type === 'search' && $filter['icon'] !== '' ? \Nucleo\Blocks\Core\IconRenderer::svg($filter['icon']) : '';
            if ($svg !== '') {
                $input = '<span class="nc-collection__search-field"><span class="nc-collection__search-icon" aria-hidden="true">' . $svg . '</span>' . $input . '</span>';
            }
            $iconClass = $svg !== '' ? ' nc-collection__filter--icon' : '';

            return '<fieldset class="nc-collection__filter nc-collection__filter--search' . $iconClass . '" data-filter="' . self::e($key) . '"' . $wrap . '><legend' . $legendClass . '>' . $label . '</legend>'
                . $input
                . '</fieldset>';
        }

        $all = self::label($data, 'all');
        // Filtro vuoto con empty 'hide': nascosto se nessun valore è scelto e nessuna opzione ha risultati.
        $hidden = $hide && $chosen === [] && self::allEmpty($config, $page, $key) ? ' hidden' : '';

        if ($filter['ui'] === 'select') {
            $options = '<option value=""' . ($chosen === [] ? ' selected' : '') . '>' . self::e($all) . '</option>';
            foreach (self::options($page, $key) as $option) {
                $selected = in_array($option['value'], $chosen, true);
                $disabled = self::count($config, $page, $key, $option['value']) === 0 && !$selected ? ' disabled' : '';
                $text = self::optionLabel($data, $filter['type'], $option['value'], $option['label']);
                $options .= '<option value="' . self::e($option['value']) . '" data-option="' . self::e($option['value']) . '" data-label="' . self::e($text) . '"'
                    . ($selected ? ' selected' : '') . $disabled . '>' . self::e($text) . '</option>';
            }

            return '<label class="nc-collection__filter" data-filter="' . self::e($key) . '"' . $wrap . $hidden . '><span' . $legendClass . '>' . $label . '</span> '
                . '<select name="' . self::e($name) . '">' . $options . '</select></label>';
        }

        $multiple = $filter['multiple'];
        $type = $multiple ? 'checkbox' : 'radio';
        $inputName = $multiple ? $name . '[]' : $name;
        $class = $filter['ui'] === 'pills' ? 'nc-collection__pill' : 'nc-collection__option';
        $options = self::options($page, $key);
        $controls = '';
        if (!$multiple) {
            $controls .= self::control('radio', $name, '', $all, $chosen === [], self::count($config, $page, $key, ''), $class, false, $filter['count']);
        }
        // Limit: le opzioni non scelte oltre le prime "limit" si collassano dietro il bottone "+N"; le scelte restano visibili.
        $collapsed = 0;
        $seen = 0;
        $limit = (int) ($filter['limit'] ?? 0);
        foreach ($options as $option) {
            $selected = in_array($option['value'], $chosen, true);
            $optionClass = $class;
            if ($limit > 0 && !$selected) {
                $seen++;
                if ($seen > $limit) {
                    $optionClass .= ' is-collapsed';
                    $collapsed++;
                }
            }
            $controls .= self::control(
                $type,
                $inputName,
                $option['value'],
                self::optionLabel($data, $filter['type'], $option['value'], $option['label']),
                $selected,
                self::count($config, $page, $key, $option['value']),
                $optionClass,
                $hide,
                $filter['count'],
                self::optionMeta($filter, $option),
                self::optionDetail($filter, $option),
            );
        }
        $more = '';
        if ($collapsed > 0) {
            $message = self::message($data, 'moreOptions');
            $template = $message !== null ? MessageTemplate::forScript($message) : self::label($data, 'moreOptions');
            $text = $message !== null ? self::say($message, ['count' => $collapsed]) : str_replace('{count}', (string) $collapsed, $template);
            $more = '<button type="button" class="nc-collection__more-options" data-template="' . self::e($template) . '">'
                . self::e($text) . '</button>';
        }
        // Drawer a pillole: classe sul contenitore del filtro.
        $pills = ($filter['drawerUi'] ?? 'list') === 'pills' ? ' nc-collection__filter--drawer-pills' : '';
        $tools = self::tools($data, $filter, $state, $page, $options);

        if ($filter['ui'] === 'dropdown') {
            // Badge con il numero di valori scelti, nascosto a zero; ricerca e azioni nel menu se il filtro le chiede.
            $badge = $filter['badge']
                ? '<span class="nc-collection__badge" data-badge' . (count($chosen) === 0 ? ' hidden' : '') . '>' . count($chosen) . '</span>'
                : '';
            // Il placeholder del filtro, se presente, sostituisce quello predefinito; {total} è il numero di opzioni.
            $searchMessage = $filter['placeholder'] === '' ? self::message($data, 'menuSearch') : null;
            $placeholder = $searchMessage !== null ? self::say($searchMessage, ['total' => count($options)]) : str_replace(
                '{total}',
                (string) count($options),
                $filter['placeholder'] !== '' ? $filter['placeholder'] : self::label($data, 'menuSearch')
            );
            $search = $filter['menuSearch']
                ? '<input type="search" class="nc-collection__menu-search" aria-label="' . self::e($placeholder) . '" placeholder="' . self::e($placeholder) . '">'
                : '';
            $actions = $filter['actions']
                ? '<div class="nc-collection__menu-actions"><button type="button" class="nc-collection__menu-reset">' . self::e(self::label($data, 'menuReset')) . '</button>'
                    . '<button type="button" class="nc-collection__menu-apply">' . self::applyContent($data, 'menuApply', $config, $page) . '</button></div>'
                : '';

            $height = $filter['listMaxHeight'] ?? '';
            $styles = array_filter([
                ($filter['popoverWidth'] ?? '') !== '' ? '--nc-control-popover-width: ' . $filter['popoverWidth'] : '',
                // Come la chiave di stile listMaxHeight (PropertyMap), solo per questo filtro.
                $height !== '' ? "--nc-control-list-max-height: $height; --nc-control-menu-max: none; --nc-control-list-overflow: " . ($height === 'none' ? 'visible' : 'auto') : '',
            ]);
            $width = $styles !== [] ? ' style="' . self::e(implode('; ', $styles)) . '"' : '';

            return '<details class="nc-collection__dropdown' . $pills . '" data-filter="' . self::e($key) . '"' . $wrap . $width . $hidden . '><summary><span class="nc-collection__summary-label">' . $label . '</span>' . $badge . '</summary>'
                . '<div class="nc-collection__menu">' . $search . $tools
                . '<div class="nc-collection__menu-list">' . $controls . $more . '</div>' . $actions . '</div></details>';
        }

        return '<fieldset class="nc-collection__filter' . $pills . '" data-filter="' . self::e($key) . '"' . $wrap . $hidden . '><legend' . $legendClass . '>' . $label . '</legend>'
            . $tools . $controls . $more . '</fieldset>';
    }

    /**
     * Strumenti delle opzioni, nell'ordine: facet, lettere, riga dei scelti, testo del conteggio. Senza chiavi, vuoto.
     * @param array<string,mixed> $data
     * @param array<string,mixed> $filter
     * @param list<array{value:string,label:string,fields?:array<string,array{value:string,label:string}>}> $options
     */
    private static function tools(array $data, array $filter, CollectionState $state, CollectionPage $page, array $options): string
    {
        $key = $filter['key'];
        $tools = self::facet($data, $filter, $options);
        if (($filter['index'] ?? '') === 'alpha') {
            $tools .= self::index($data, $options);
        }
        if (($filter['chosen'] ?? false)) {
            $chips = self::filterChips($data, $filter, $state, $page);
            $tools .= '<div class="nc-collection__chosen" data-chosen="' . self::e($key) . '"' . ($chips === '' ? ' hidden' : '') . '>'
                . '<span class="nc-collection__chosen-label">' . self::e(self::label($data, 'chosen')) . '</span>' . $chips . '</div>';
        }
        if (($filter['menuCount'] ?? '') !== '') {
            $total = (string) count($options);
            $text = str_replace(['{shown}', '{total}', '{selected}'], [$total, $total, (string) count(self::chosen($state, $key))], ($filter['menuCount'] ?? ''));
            $tools .= '<p class="nc-collection__menu-count" data-template="' . self::e(($filter['menuCount'] ?? '')) . '">' . self::e($text) . '</p>';
        }

        return $tools;
    }

    /**
     * Pulsanti dei facet: "Tutti" e poi un valore per ogni campo facet presente tra le opzioni (ordine di apparizione).
     * @param array<string,mixed> $data
     * @param array<string,mixed> $filter
     * @param list<array{value:string,label:string,fields?:array<string,array{value:string,label:string}>}> $options
     */
    private static function facet(array $data, array $filter, array $options): string
    {
        if (($filter['facet'] ?? '') === '') {
            return '';
        }
        $field = ($filter['facet'] ?? '');
        $values = [];
        foreach ($options as $option) {
            $value = $option['fields'][$field]['value'] ?? null;
            if (is_string($value) && $value !== '' && !isset($values[$value])) {
                $text = $option['fields'][$field]['label'] ?? '';
                $values[$value] = is_string($text) && $text !== '' ? $text : $value;
            }
        }
        $buttons = '<button type="button" data-facet="" aria-pressed="true">' . self::e(self::label($data, 'allOptions')) . '</button>';
        foreach ($values as $value => $text) {
            $buttons .= '<button type="button" data-facet="' . self::e((string) $value) . '" aria-pressed="false">' . self::e($text) . '</button>';
        }

        return '<div class="nc-collection__facet" role="group" aria-label="' . self::e($filter['label']) . '" data-facet-key="' . self::e(str_replace('_', '-', $field)) . '">'
            . $buttons . '</div>';
    }

    /**
     * Lettere A-Z (disabilitate senza opzioni) e "#" se un'opzione non inizia con una lettera.
     * @param array<string,mixed> $data
     * @param list<array{value:string,label:string}> $options
     */
    private static function index(array $data, array $options): string
    {
        $counts = array_fill_keys(range('A', 'Z'), 0) + ['#' => 0];
        foreach ($options as $option) {
            $counts[self::letter($option['label'])]++;
        }
        $buttons = '';
        foreach ($counts as $letter => $count) {
            if ($letter === '#' && $count === 0) {
                continue;
            }
            $buttons .= '<button type="button" data-letter="' . $letter . '" aria-pressed="false"' . ($count === 0 ? ' disabled' : '') . '>' . $letter . '</button>';
        }

        return '<div class="nc-collection__index" role="group" aria-label="' . self::e(self::label($data, 'index')) . '">' . $buttons . '</div>';
    }

    /** Lettera dell'indice: prima lettera dell'etichetta, maiuscola e senza accenti; A-Z oppure "#". */
    private static function letter(string $label): string
    {
        $first = mb_substr(trim($label), 0, 1, 'UTF-8');
        // Lettera senza accenti, anche fuori da WordPress: decomposizione Unicode, poi via i segni diacritici.
        if (class_exists(\Normalizer::class)) {
            $first = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($first, \Normalizer::FORM_D));
        } elseif (function_exists('remove_accents')) {
            $first = remove_accents($first);
        }
        $first = strtoupper($first);

        return preg_match('/\A[A-Z]\z/', $first) === 1 ? $first : '#';
    }

    /**
     * Attributi data-meta-CHIAVE dei campi dell'opzione (valore grezzo, chiave con _ come -).
     * @param array<string,mixed> $filter
     * @param array{value:string,label:string,fields?:array<string,array{value:string,label:string}>} $option
     */
    private static function optionMeta(array $filter, array $option): string
    {
        $meta = '';
        foreach (($filter['optionFields'] ?? []) as $field) {
            $value = $option['fields'][$field]['value'] ?? null;
            if (is_string($value)) {
                $meta .= ' data-meta-' . str_replace('_', '-', $field) . '="' . self::e($value) . '"';
            }
        }

        return $meta;
    }

    /**
     * Dettaglio sotto il testo dell'opzione: l'etichetta del campo optionDetail, vuoto se il campo manca.
     * @param array<string,mixed> $filter
     * @param array{value:string,label:string,fields?:array<string,array{value:string,label:string}>} $option
     */
    private static function optionDetail(array $filter, array $option): string
    {
        if (($filter['optionDetail'] ?? '') === '') {
            return '';
        }
        $fields = $option['fields'] ?? [];
        $text = $fields[(string) $filter['optionDetail']]['label'] ?? '';

        return is_string($text) && $text !== '' ? '<span class="nc-collection__option-detail">' . self::e($text) . '</span>' : '';
    }

    /**
     * @param array<string,mixed> $data
     * @param array{key:string,label:string,type:string,ui:string,multiple:bool,taxonomy:string,field:string,fieldType:string,param:string,listMaxHeight?:string,urlParam:string,empty:string,count:string,presets:list<string>,placeholder:string,hideLabel:bool,badge:bool,menuSearch:bool,actions:bool,icon:string} $filter
     */
    private static function rangeControl(array $data, array $filter, CollectionConfig $config, CollectionState $state): string
    {
        $key = $filter['key'];
        $isDate = $filter['type'] === 'date' || $filter['fieldType'] === 'date';
        $type = $isDate ? 'date' : 'number';
        $step = $isDate ? '' : ' step="any"';
        $value = $state->values[$key] ?? null;
        $min = is_array($value) && array_key_exists('min', $value) ? $value['min'] : '';
        $max = is_array($value) && array_key_exists('max', $value) ? $value['max'] : '';

        return '<fieldset class="nc-collection__filter nc-collection__range" data-filter="' . self::e($key) . '"'
            . ' data-empty="' . self::e($filter['empty']) . '" data-count="' . self::e($filter['count']) . '"><legend' . ($filter['hideLabel'] ? ' class="screen-reader-text"' : '') . '>' . self::e($filter['label']) . '</legend>'
            . '<label>' . self::e(self::label($data, 'from')) . ' <input type="' . $type . '" name="' . self::e($config->param($filter['key'] . '_min')) . '" value="' . self::e($min) . '"' . $step . '></label> '
            . '<label>' . self::e(self::label($data, 'to')) . ' <input type="' . $type . '" name="' . self::e($config->param($filter['key'] . '_max')) . '" value="' . self::e($max) . '"' . $step . '></label>'
            . '</fieldset>';
    }

    /**
     * Opzione con il conteggio: count 'paren' "(n)", 'plain' "n", 'none' nessuno. Senza risultati e non scelta:
     * con empty 'hide' l'etichetta è nascosta (hidden), altrimenti resta disabilitata.
     */
    private static function control(string $type, string $name, string $value, string $label, bool $checked, ?int $count, string $class, bool $hide = false, string $countStyle = 'paren', string $meta = '', string $detail = ''): string
    {
        // La voce che azzera il filtro (valore vuoto) resta sempre visibile e attiva.
        $disabled = $count === 0 && !$checked && $value !== '';
        $hidden = $hide && $disabled ? ' hidden' : '';
        $html = '<label class="' . $class . '" data-option="' . self::e($value) . '" data-label="' . self::e($label) . '"' . $meta . $hidden . '><input type="' . $type . '" name="' . self::e($name) . '" value="' . self::e($value) . '"'
            . ($checked ? ' checked' : '') . ($disabled ? ' disabled' : '') . '> <span class="nc-collection__option-text">' . self::e($label) . $detail . '</span>';
        if ($count !== null && $countStyle !== 'none') {
            $text = $countStyle === 'plain' ? (string) $count : '(' . $count . ')';
            $html .= ' <span class="nc-collection__count" data-count="' . self::e($value) . '">' . $text . '</span>';
        }

        return $html . '</label>';
    }

    /** @param array<string,mixed> $data */
    private static function sortControl(array $data, CollectionConfig $config, CollectionState $state): string
    {
        if ($config->sorts === []) {
            return '';
        }
        $selected = $state->sort;
        if ($selected === null) {
            foreach ($config->sorts as $sort) {
                if ($sort['orderby'] === $config->orderby && $sort['order'] === $config->order) {
                    $selected = $sort['key'];
                    break;
                }
            }
        }
        $options = '';
        foreach ($config->sorts as $sort) {
            $options .= '<option value="' . self::e($sort['key']) . '"' . ($sort['key'] === $selected ? ' selected' : '') . '>'
                . self::e($sort['label']) . '</option>';
        }

        $text = self::e(self::label($data, 'sort'));
        $select = '<select name="' . self::e($config->param('sort')) . '">' . $options . '</select>';

        return match ($config->sortLabelPosition) {
            'inside' => '<label class="nc-collection__sort nc-collection__sort--inside"><span class="nc-collection__sort-label">' . $text . '</span>' . $select . '</label>',
            'hidden' => '<label class="nc-collection__sort"><span class="nc-collection__sort-label screen-reader-text">' . $text . '</span> ' . $select . '</label>',
            default => '<label class="nc-collection__sort">' . $text . ' ' . $select . '</label>',
        };
    }

    /** Nessuna opzione con risultati: tutti i conteggi a zero. Senza conteggi (null) nessuna opzione è vuota. */
    private static function allEmpty(CollectionConfig $config, CollectionPage $page, string $key): bool
    {
        foreach (self::options($page, $key) as $option) {
            if (self::count($config, $page, $key, $option['value']) !== 0) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string,mixed> $data */
    private static function viewControl(array $data, CollectionConfig $config): string
    {
        if (count($config->views) !== 2) {
            return '';
        }
        $current = $config->views[0];
        $buttons = '';
        foreach ($config->views as $view) {
            $pressed = $view === $current ? 'true' : 'false';
            $buttons .= '<button type="button" class="nc-collection__view" data-view="' . self::e($view) . '" aria-pressed="' . $pressed . '">'
                . self::e(self::label($data, $view)) . '</button>';
        }

        return '<div class="nc-collection__views" role="group" hidden>' . $buttons . '</div>';
    }

    /**
     * Chip dei valori scelti: una per valore dei filtri a opzioni (tassonomia, campo, date) e una per la ricerca non vuota.
     * Il contenitore c'è sempre, nascosto senza chip: lo script lo riempie dopo ogni aggiornamento.
     * @param array<string,mixed> $data
     */
    private static function activeChips(array $data, CollectionConfig $config, CollectionState $state, CollectionPage $page): string
    {
        $message = self::message($data, 'remove');
        $remove = $message !== null ? MessageTemplate::forScript($message) : self::label($data, 'remove');
        $chips = '';
        foreach ($config->filters as $filter) {
            if ($filter['ui'] === 'range') {
                continue;
            }
            $chips .= self::filterChips($data, $filter, $state, $page);
        }

        return '<div class="nc-collection__active" data-active data-remove-label="' . self::e($remove) . '"' . ($chips === '' ? ' hidden' : '') . '>' . $chips . '</div>';
    }

    /**
     * Chip di un filtro: una per valore scelto (o una per la ricerca non vuota). Usata dal contenitore attivo e dalla riga dei scelti.
     * @param array<string,mixed> $data
     * @param array<string,mixed> $filter
     */
    private static function filterChips(array $data, array $filter, CollectionState $state, CollectionPage $page): string
    {
        $message = self::message($data, 'remove');
        $remove = self::label($data, 'remove');
        $key = $filter['key'];
        // Coppie [valore, testo]: il testo della ricerca è la ricerca stessa.
        $pairs = [];
        if ($filter['type'] === 'search' || $filter['ui'] === 'text') {
            $text = trim(self::chosen($state, $key)[0] ?? '');
            if ($text !== '') {
                $pairs[] = [$text, $text];
            }
        } else {
            foreach (self::chosen($state, $key) as $value) {
                if ($value === '') {
                    continue;
                }
                $label = $value;
                foreach (self::options($page, $key) as $option) {
                    if ($option['value'] === $value) {
                        $label = $option['label'];
                        break;
                    }
                }
                $pairs[] = [$value, self::optionLabel($data, $filter['type'], $value, $label)];
            }
        }
        $chips = '';
        foreach ($pairs as [$value, $text]) {
            $chips .= '<button type="button" class="nc-collection__chip" data-filter="' . self::e($key) . '" data-value="' . self::e($value) . '"'
                . ' aria-label="' . self::e($message !== null ? self::say($message, ['label' => $text]) : str_replace('{label}', $text, $remove)) . '">' . self::e($text)
                . '<span class="nc-collection__chip-x" aria-hidden="true">×</span></button>';
        }

        return $chips;
    }

    /**
     * Contenuto del bottone Applica: icona e testo. Con {count} il testo è quello del numero di risultati e il grezzo
     * va in data-template. Senza icona né {count} resta il solo testo.
     * @param array<string,mixed> $data
     * @param array<string,mixed> $icons icona propria del pezzo nc/collection-apply (IconSlot::own), campo per campo
     */
    private static function applyContent(array $data, string $key, CollectionConfig $config, CollectionPage $page, array $icons = []): string
    {
        $message = self::message($data, $key);
        $template = $message !== null ? MessageTemplate::forScript($message) : self::label($data, $key);
        // Il pezzo nc/collection-apply (ruolo apply) sovrascrive solo i campi che imposta; il resto è quello del contenitore.
        $own = $key === 'apply' && is_array($icons['apply'] ?? null) ? $icons['apply'] : [];
        $name = $own['name'] ?? $config->applyIcon;
        $end = in_array($own['position'] ?? $config->applyIconPosition, ['end', 'after'], true);
        $only = $own['only'] ?? $config->applyIconOnly;
        $svg = $name !== '' ? \Nucleo\Blocks\Core\IconRenderer::svg($name) : '';
        // Con un messaggio il numero c'è se i segmenti hanno un segnaposto; senza, se il testo ha {count}.
        $counted = $message !== null ? MessageTemplate::constant($message) === null : str_contains($template, '{count}');
        $text = $message !== null ? self::say($message, ['count' => $page->total]) : str_replace('{count}', (string) $page->total, $template);
        if ($svg === '' && !$counted) {
            return self::e($text);
        }
        $icon = $svg !== '' ? '<span class="nc-collection__apply-icon" aria-hidden="true">' . $svg . '</span>' : '';
        $templateAttr = $counted ? ' data-template="' . self::e($template) . '"' : '';
        // Con only l'etichetta va ai lettori di schermo; senza SVG il testo resta visibile (il pulsante ha sempre un nome).
        $labelClass = $only === true && $svg !== '' ? 'nc-collection__apply-label screen-reader-text' : 'nc-collection__apply-label';
        $label = '<span class="' . $labelClass . '"' . $templateAttr . '>' . self::e($text) . '</span>';

        return $end ? $label . $icon : $icon . $label;
    }

    private static function pager(CollectionConfig $config, CollectionState $state, CollectionPage $page): string
    {
        // Prima, ultima e pagina corrente ±2; un salto tra due numeri mostrato come gap.
        $links = '';
        $previous = 0;
        for ($n = 1; $n <= $page->pages; $n++) {
            if ($n !== 1 && $n !== $page->pages && abs($n - $page->page) > 2) {
                continue;
            }
            if ($previous > 0 && $n - $previous > 1) {
                $links .= '<span class="nc-collection__gap">…</span>';
            }
            $current = $n === $page->page ? ' aria-current="page"' : '';
            $links .= '<a href="' . self::href($config, $state, $n) . '"' . $current . '>' . $n . '</a>';
            $previous = $n;
        }

        return '<nav class="nc-collection__pager" aria-label="' . esc_attr__('Pages', 'nucleo') . '">' . $links . '</nav>';
    }

    /** @return list<array{value:string,label:string}> */
    private static function options(CollectionPage $page, string $key): array
    {
        return $page->options[$key] ?? [];
    }

    /** @return list<string> */
    private static function chosen(CollectionState $state, string $key): array
    {
        $value = $state->values[$key] ?? [];

        return is_array($value) && !array_key_exists('min', $value) ? array_values($value) : [];
    }

    private static function count(CollectionConfig $config, CollectionPage $page, string $key, string $value): ?int
    {
        if (!$config->counts) {
            return null;
        }
        $count = $page->counts[$key][$value] ?? null;

        return is_int($count) ? $count : null;
    }

    /** Attributo href già escapato: "?" più i parametri dello stato per la pagina indicata. */
    private static function href(CollectionConfig $config, CollectionState $state, int $page): string
    {
        return self::e('?' . http_build_query($state->query($config, $page)));
    }

    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
