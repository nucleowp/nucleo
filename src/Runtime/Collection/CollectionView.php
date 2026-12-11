<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

use Nucleo\Runtime\CardRenderer;

defined('ABSPATH') || exit;

/**
 * Markup della collezione (docs/15-dati-dinamici.md, "Markup").
 * $data: dati dello slot {node, config, template, empty, emptyNone, header, zero, hideZero, count, reset, countClass, resetClass, labels, class}.
 */
final class CollectionView
{
    /** Preset del filtro data: con etichetta in labels, sostituisce il testo dell'opzione. */
    private const PRESETS = ['upcoming', 'past', 'month'];

    /**
     * @param array<string,mixed> $data
     * @param array{taxonomy: string, term: int}|null $context termine dell'archivio: va nell'endpoint firmato (ctx, sig)
     */
    public static function render(array $data, CollectionConfig $config, CollectionState $state, CollectionPage $page, int $doc, ?array $context = null): string
    {
        $extra = trim(is_string($data['class'] ?? null) ? $data['class'] : '');
        $class = trim('nc-collection ' . $extra);
        if ($config->mobileFilters === 'drawer') {
            $class .= ' nc-collection--drawer';
            if ($config->drawerSide !== 'full') {
                $class .= ' nc-collection--drawer-' . $config->drawerSide;
            }
        }
        if ($config->mobileFilters === 'drawer' && $config->drawerFilters === 'expanded') {
            $class .= ' nc-collection--drawer-expanded';
        }
        if ($config->cardSize === 'small') {
            $class .= ' nc-collection--small';
        }
        if ($config->toolbar !== null) {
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

        $panelId = 'nc-' . $config->node . '-panel';
        $reset = is_string($data['reset'] ?? null)
            ? '<a class="' . self::e(self::className($data, 'resetClass', 'nc-collection-reset')) . '" href="?">' . self::e($data['reset'] !== '' ? $data['reset'] : __('Reset filters', 'nucleo')) . '</a>'
            : '';
        // Senza filtri non ci sono né pannello né bottone per aprirlo; il bottone serve solo con il drawer mobile.
        $panel = '';
        if ($config->filters !== []) {
            $open = $config->mobileFilters === 'drawer'
                ? '<button type="button" class="nc-collection__open" aria-expanded="false" aria-controls="' . self::e($panelId) . '" hidden>'
                    . self::e(self::label($data, 'filters')) . '</button>'
                : '';
            // Maniglia solo nel drawer dal basso; titolo del drawer = etichetta dei filtri se non ne ha una sua.
            $handle = $config->drawerSide === 'bottom' ? '<span class="nc-collection__handle" aria-hidden="true"></span>' : '';
            $drawerTitle = self::rawLabel($data, 'drawerTitle') !== '' ? self::label($data, 'drawerTitle') : self::label($data, 'filters');
            $closeLabel = self::e(self::label($data, 'close'));
            $closeSvg = $config->closeIcon !== '' ? \Nucleo\Blocks\Core\IconRenderer::svg($config->closeIcon) : '';
            $close = $closeSvg !== ''
                ? '<button type="button" class="nc-collection__close" hidden aria-label="' . $closeLabel . '"><span class="nc-collection__close-icon" aria-hidden="true">' . $closeSvg . '</span></button>'
                : '<button type="button" class="nc-collection__close" hidden>' . $closeLabel . '</button>';
            $panel = $open
                . '<div class="nc-collection__panel" id="' . self::e($panelId) . '">'
                . $handle
                . '<div class="nc-collection__panel-head"><span class="nc-collection__panel-title">' . self::e($drawerTitle) . '</span>' . $close . '</div>'
                . self::filters($data, $config, $state, $page)
                . '<div class="nc-collection__panel-foot">' . $reset
                . '<button type="submit" class="nc-collection__apply">' . self::applyContent($data, 'apply', $config, $page) . '</button></div>'
                . '</div>';
        }
        // Il conteggio c'è con il figlio nc/collection-count o quando ci sono filtri da riassumere;
        // display del figlio: 'none' lo toglie, 'screen-reader' lo lascia solo ai lettori di schermo.
        $hideZero = ($data['hideZero'] ?? false) === true;
        $countDisplay = $data['countDisplay'] ?? 'visible';
        $countParagraph = $countDisplay !== 'none' && (is_array($data['count'] ?? null) || $config->filters !== [])
            ? '<p class="' . self::e(trim(self::className($data, 'countClass', 'nc-collection-count') . ($countDisplay === 'screen-reader' ? ' screen-reader-text' : ''))) . '"'
                . ($hideZero ? ' data-hide-zero' : '') . ($hideZero && $page->total === 0 ? ' hidden' : '') . '>'
                . self::e(self::countText($data, $page->total, self::searchText($config, $state), self::shownCount($page))) . '</p>'
            : '';

        // Con la barra degli strumenti le parti vanno nelle sue aree; senza, pannello e barra come sempre.
        $sort = self::sortControl($data, $config, $state);
        $views = self::viewControl($data, $config);
        $body = $config->toolbar === null
            ? $panel . '<div class="nc-collection__bar">' . $countParagraph . $sort . $views . '</div>'
            : self::toolbarAreas($config->toolbar, [
                'filters' => $panel,
                'count' => $countParagraph,
                'active' => self::activeChips($data, $config, $state, $page),
                'reset' => $reset,
                'sort' => $sort,
                'views' => $views,
            ]);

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
     * Contenuto di .nc-collection__results: elenco o stato vuoto, poi il pager. Con $append solo gli <li> e il pager.
     * @param array<string,mixed> $data
     */
    public static function results(array $data, CollectionConfig $config, CollectionState $state, CollectionPage $page, bool $append = false): string
    {
        $html = '';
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
            $countText = $spec->counts ? self::fill(self::label($data, 'groupCountLabel'), $group['count']) : '';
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

        $label = self::rawLabel($data, 'results');
        if ($label === '') {
            /* translators: %d: number of results. */
            return sprintf(_n('%d result', '%d results', $total, 'nucleo'), $total);
        }

        return self::fill($label, $total, true, $search, $remaining);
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
    private static function label(array $data, string $key): string
    {
        $labels = $data['labels'] ?? [];
        $text = is_array($labels) && is_string($labels[$key] ?? null) ? $labels[$key] : '';

        return $text !== '' ? $text : self::defaultLabel($key);
    }

    /** @param array<string,mixed> $data */
    private static function rawLabel(array $data, string $key): string
    {
        $labels = $data['labels'] ?? [];

        return is_array($labels) && is_string($labels[$key] ?? null) ? $labels[$key] : '';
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
    private static function className(array $data, string $key, string $fallback): string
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

    /** @param array<string,mixed> $data */
    private static function filters(array $data, CollectionConfig $config, CollectionState $state, CollectionPage $page): string
    {
        $html = '';
        foreach ($config->filters as $filter) {
            $html .= self::filterControl($data, $filter, $config, $state, $page);
        }

        return $html;
    }

    /**
     * @param array<string,mixed> $data
     * @param array{key:string,label:string,type:string,ui:string,multiple:bool,taxonomy:string,field:string,fieldType:string,param:string,urlParam:string,empty:string,count:string,presets:list<string>,placeholder:string,hideLabel:bool,badge:bool,menuSearch:bool,actions:bool,icon:string,optionFields?:list<string>,optionDetail?:string,facet?:string,index?:string,chosen?:bool,menuCount?:string,limit?:int,drawerUi?:string} $filter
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
            $controls .= self::control('radio', $name, '', $all, $chosen === [], null, $class);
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
            $template = self::label($data, 'moreOptions');
            $more = '<button type="button" class="nc-collection__more-options" data-template="' . self::e($template) . '">'
                . self::e(str_replace('{count}', (string) $collapsed, $template)) . '</button>';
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
            $placeholder = str_replace(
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

            $width = ($filter['popoverWidth'] ?? '') !== '' ? ' style="--nc-control-popover-width: ' . self::e($filter['popoverWidth']) . '"' : '';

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
     * @param array{key:string,label:string,type:string,ui:string,multiple:bool,taxonomy:string,field:string,fieldType:string,param:string,urlParam:string,empty:string,count:string,presets:list<string>,placeholder:string,hideLabel:bool,badge:bool,menuSearch:bool,actions:bool,icon:string} $filter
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
        $disabled = $count === 0 && !$checked;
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
     * Aree della barra degli strumenti: start e end nel contenitore .nc-collection__toolbar, below sotto. Le aree vuote non si stampano.
     * @param array{start:list<string>,end:list<string>,below:list<string>} $toolbar
     * @param array<string,string> $parts html di ogni parte
     */
    private static function toolbarAreas(array $toolbar, array $parts): string
    {
        $areas = '';
        foreach (['start', 'end'] as $area) {
            $inner = '';
            foreach ($toolbar[$area] as $part) {
                $inner .= $parts[$part] ?? '';
            }
            if ($inner !== '') {
                $areas .= '<div class="nc-collection__' . $area . '">' . $inner . '</div>';
            }
        }
        $html = $areas !== '' ? '<div class="nc-collection__toolbar">' . $areas . '</div>' : '';

        $below = '';
        foreach ($toolbar['below'] as $part) {
            $below .= $parts[$part] ?? '';
        }

        return $below !== '' ? $html . '<div class="nc-collection__below">' . $below . '</div>' : $html;
    }

    /**
     * Chip dei valori scelti: una per valore dei filtri a opzioni (tassonomia, campo, date) e una per la ricerca non vuota.
     * Il contenitore c'è sempre, nascosto senza chip: lo script lo riempie dopo ogni aggiornamento.
     * @param array<string,mixed> $data
     */
    private static function activeChips(array $data, CollectionConfig $config, CollectionState $state, CollectionPage $page): string
    {
        $remove = self::label($data, 'remove');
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
                . ' aria-label="' . self::e(str_replace('{label}', $text, $remove)) . '">' . self::e($text)
                . '<span class="nc-collection__chip-x" aria-hidden="true">×</span></button>';
        }

        return $chips;
    }

    /**
     * Contenuto del bottone Applica: icona e testo. Con {count} il testo è quello del numero di risultati e il grezzo
     * va in data-template. Senza icona né {count} resta il solo testo.
     * @param array<string,mixed> $data
     */
    private static function applyContent(array $data, string $key, CollectionConfig $config, CollectionPage $page): string
    {
        $template = self::label($data, $key);
        $svg = $config->applyIcon !== '' ? \Nucleo\Blocks\Core\IconRenderer::svg($config->applyIcon) : '';
        $counted = str_contains($template, '{count}');
        if ($svg === '' && !$counted) {
            return self::e($template);
        }
        $icon = $svg !== '' ? '<span class="nc-collection__apply-icon" aria-hidden="true">' . $svg . '</span>' : '';
        $templateAttr = $counted ? ' data-template="' . self::e($template) . '"' : '';

        return $icon . '<span class="nc-collection__apply-label"' . $templateAttr . '>'
            . self::e(str_replace('{count}', (string) $page->total, $template)) . '</span>';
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

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
