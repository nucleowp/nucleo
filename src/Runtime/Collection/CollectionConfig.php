<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Blocks\IconSlot;
use Nucleo\Content\FieldValues;

/**
 * Configurazione di una nc/collection, validata e normalizzata (docs/15-dati-dinamici.md, livello 2).
 * Nasce dai settings al salvataggio e viaggia come array nei dati dello slot.
 *
 * Filtro: {key, label, type: taxonomy|field|date|search|param, ui, multiple: bool, taxonomy: string,
 * field: string, fieldType: string (tipo del campo del modello, "" se non c'è), param: string, presets: list<string>}.
 * Ordinamento: {key, label, orderby, order}.
 * Sorgente terms (tassonomia): taxonomy, parent ("" tutti, "0" primo livello, "<slug>" figli diretti), hideEmpty.
 * cardSize: "auto" o "small" (classe nc-collection--small).
 * where: filtro fisso {field, op, value} di Where (solo sorgente posts). archive: solo su un archivio di termine.
 */
final class CollectionConfig
{
    private const MAX_FILTERS = 12;
    private const MAX_SORTS = 8;
    private const KEY_RE = '/\A[a-z][a-z0-9_]{0,23}\z/';
    private const NAME_RE = '/\A[a-z][a-z0-9_]{0,63}\z/';
    /** Nome libero nell'URL per la ricerca condivisa: senza _ non collide mai con <prefisso>_<chiave>. */
    public const URL_PARAM_RE = '/\A[a-z][a-z0-9-]{0,31}\z/';
    /** Nome vecchio di un parametro: anche con _, come prefisso_chiave. */
    private const ALIAS_RE = '/\A[a-z][a-z0-9_-]{0,63}\z/';
    private const TAXONOMY_RE = '/\A[a-z0-9_-]{1,32}\z/';
    /** Nome dell'icona del filtro di ricerca (IconRenderer); "" senza icona. */
    private const ICON_RE = '/\A[a-z0-9-]{1,40}\z/';
    private const POST_TYPE_RE = '/\A[a-z0-9_-]{1,20}\z/';
    private const COMPONENT_RE = '/\A[A-Za-z0-9_.:\/-]{1,64}\z/';
    /** parent della sorgente terms: "0" o uno slug (anche con %xx, come li scrive sanitize_title). */
    public const PARENT_RE = '/\A(0|[\p{L}\p{N}_%-]{1,200})\z/u';
    /** parent non valido: nessuno slug lo usa, la pagina resta vuota invece di elencare tutti i termini. */
    private const BAD_PARENT = '!';
    private const LIST_HEIGHT_RE = '/\A(none|\d+(\.\d+)?(rem|em|px|vh|dvh|svh))\z/';
    private const PREFIX_RE = '/\A[a-z]{1,8}\z/';
    private const PICK_UI = ['pills', 'select', 'checkboxes', 'dropdown'];
    private const PARAM_UI = ['pills', 'select', 'checkboxes', 'dropdown', 'text', 'range'];
    private const PRESETS = ['upcoming', 'past', 'month', 'year'];
    private const TERM_ORDERBY = ['name', 'slug', 'count'];
    private const TOOLBAR_PARTS = ['filters', 'count', 'active', 'reset', 'sort', 'views'];
    /** Campi delle opzioni di un filtro (termine o post correlato): al più 3. */
    private const OPTION_FIELD_RE = '/\A[a-z][a-z0-9_]{0,39}\z/';
    private const OPTION_FIELDS_MAX = 3;
    private const INDEX = ['alpha'];
    private const DRAWER_UI = ['list', 'pills'];
    private const DRAWER_FILTERS = ['same', 'expanded'];
    /** Voci caricate di un filtro taxonomy: 100 per default, fino a 1000 con ricerca nel menu o indice A-Z. */
    public const OPTIONS_DEFAULT = 100;
    public const OPTIONS_MAX = 1000;
    /** Ordine delle voci di un filtro taxonomy o relation: nome, numero di contenuti o un campo del termine o del post. */
    private const OPTION_ORDERBY = ['name', 'count'];

    /**
     * @param list<array{key:string,label:string,type:string,ui:string,multiple:bool,taxonomy:string,field:string,fieldType:string,param:string,presets:list<string>,placeholder:string,hideLabel:bool,urlParam:string,empty:string,count:string,searchTax:list<string>,urlAliases:list<string>,badge:bool,menuSearch:bool,actions:bool,icon:string,optionFields:list<string>,optionDetail:string,facet:string,index:string,chosen:bool,menuCount:string,limit:int,drawerUi:string,popoverWidth:string,orderby:string,order:string,maxOptions:int,fuzzy:bool,fuzzyWords:string,listMaxHeight:string}> $filters
     * @param list<array{key:string,label:string,orderby:string,order:string}> $sorts
     * @param list<string> $views
     * @param array<string,scalar|list<scalar>> $params
     */
    public function __construct(
        public readonly string $node,
        public readonly string $source,
        public readonly string $component,
        public readonly string $postType,
        public readonly int $perPage,
        public readonly string $orderby,
        public readonly string $order,
        public readonly string $prefix,
        public readonly array $filters,
        public readonly array $sorts,
        public readonly array $views,
        public readonly string $paging,
        public readonly bool $counts,
        public readonly string $mobileFilters,
        public readonly string $taxonomy = '',
        public readonly string $parent = '',
        public readonly bool $hideEmpty = true,
        public readonly string $cardSize = 'auto',
        /** @var list<array{field: string, op: string, value: mixed}> */
        public readonly array $where = [],
        public readonly bool $archive = false,
        /** Seconda chiave dell'ordine di base, come orderby; "" nessuna. */
        public readonly string $then = '',
        public readonly string $thenOrder = 'asc',
        /** Valori fissi dei parametri della sorgente component: nome → scalare o lista di scalari. */
        public readonly array $params = [],
        /** settings.group (solo source posts): risultati raggruppati, null senza */
        public readonly ?GroupSpec $group = null,
        /** settings.where nella forma {expr} (solo source posts): il testo di expr, "" senza. Con questa forma where è []. */
        public readonly string $whereExpr = '',
        /**
         * settings.orderBy (solo source posts): voci {key, dir} di ExprOrder::parse, [] senza. Prevale su orderby e then.
         * @var list<array{key: string, dir: string}>
         */
        public readonly array $orderBy = [],
        /** Posizione dell'etichetta dell'ordinamento: outside, inside o hidden (solo lettori di schermo). */
        public readonly string $sortLabelPosition = 'outside',
        /** @var array{start:list<string>,end:list<string>,below:list<string>}|null Barra degli strumenti; null senza. */
        public readonly ?array $toolbar = null,
        /** Quando applicare i filtri: instant o deferred (con il pulsante Applica). */
        public readonly string $applyMode = 'instant',
        /** Lato del cassetto dei filtri: full, bottom, left o right. */
        public readonly string $drawerSide = 'full',
        /** Icona del pulsante Applica; "" senza icona. */
        public readonly string $applyIcon = '',
        /** Icona del pulsante di chiusura del cassetto; "" testo come prima. */
        public readonly string $closeIcon = '',
        /** Dropdown del cassetto mobile: same (come sono) o expanded (aperti, con titolo). */
        public readonly string $drawerFilters = 'same',
        /** Posizione dell'icona del pulsante Applica: start o end. */
        public readonly string $applyIconPosition = 'start',
        /** Icona del pulsante Applica solo per i lettori di schermo (l'etichetta resta nascosta a vista). */
        public readonly bool $applyIconOnly = false,
    ) {
    }

    /**
     * Dai settings del nodo. Valori fuori dominio tornano al default; filtri e ordinamenti malformati si scartano.
     * Con source terms non ci sono filtri, ordinamenti né conteggi: l'ordine è orderby (default name, asc).
     * @param array<string,mixed> $settings
     * @param array<string,string> $fieldTypes chiave del campo del modello → tipo (number, date, select, boolean, text…)
     */
    public static function fromSettings(string $node, array $settings, array $fieldTypes): self
    {
        $source = self::enum($settings['source'] ?? null, ['posts', 'component', 'terms'], 'posts');
        $terms = $source === 'terms';
        $component = $source === 'component' ? self::matching($settings['component'] ?? null, self::COMPONENT_RE) : '';
        $postType = $source === 'posts' ? self::matching($settings['postType'] ?? null, self::POST_TYPE_RE) : '';
        $taxonomy = $terms ? self::matching($settings['taxonomy'] ?? null, self::TAXONOMY_RE) : '';
        $rawParent = $settings['parent'] ?? '';
        $parent = !$terms || $rawParent === '' ? '' : self::matching($rawParent, self::PARENT_RE);
        if ($terms && $rawParent !== '' && $parent === '') {
            $parent = self::BAD_PARENT;
        }
        $orderby = self::validOrderby($settings['orderby'] ?? null, $fieldTypes, $source)
            ? (string) $settings['orderby']
            : ($terms ? 'name' : 'date');
        // Senza paginazione l'elenco intero sta in una pagina: il tetto è collection.perPageAll (di serie 200) invece di
        // collection.perPage (di serie 48); oltre il tetto vale il tetto.
        $paging = self::enum($settings['paging'] ?? null, ['pages', 'more', 'none'], 'pages');
        $maxAll = \Nucleo\Policy\Policies::get('collection.perPageAll');
        $perPage = min(self::intIn($settings['perPage'] ?? null, 1, max($maxAll, \Nucleo\Policy\Policies::get('collection.perPage')), 12), $paging === 'none' ? $maxAll : \Nucleo\Policy\Policies::get('collection.perPage'));

        $prefix = self::matching($settings['prefix'] ?? null, self::PREFIX_RE);
        if ($prefix === '') {
            $prefix = 'f';
        }

        $apply = IconSlot::resolve('nc/collection', $settings, 'apply');
        $close = IconSlot::resolve('nc/collection', $settings, 'close');

        return new self(
            node: $node,
            source: $source,
            component: $component,
            postType: $postType,
            perPage: $perPage,
            orderby: $orderby,
            order: self::enum($settings['order'] ?? null, ['asc', 'desc'], $terms ? 'asc' : 'desc'),
            prefix: $prefix,
            filters: self::parseFilters($terms ? self::searchOnly(self::items($settings['filters'] ?? null)) : self::items($settings['filters'] ?? null), $fieldTypes),
            sorts: $terms ? [] : self::parseSorts(self::items($settings['sorts'] ?? null), $fieldTypes, $source),
            views: self::parseViews(self::items($settings['views'] ?? null)),
            paging: $paging,
            counts: !$terms && (is_bool($settings['counts'] ?? null) ? $settings['counts'] : true),
            mobileFilters: self::enum($settings['mobileFilters'] ?? null, ['drawer', 'inline'], 'drawer'),
            taxonomy: $taxonomy,
            parent: $parent,
            hideEmpty: is_bool($settings['hideEmpty'] ?? null) ? $settings['hideEmpty'] : true,
            cardSize: self::enum($settings['cardSize'] ?? null, ['auto', 'small'], 'auto'),
            where: $source === 'posts' && !ExprWhere::isExpr($settings['where'] ?? null) ? Where::parse($settings['where'] ?? null, self::modelFields($postType))[0] : [],
            archive: $source === 'posts' && ($settings['archive'] ?? false) === true,
            then: !$terms && self::validOrderby($settings['then'] ?? null, $fieldTypes) ? (string) $settings['then'] : '',
            thenOrder: self::enum($settings['thenOrder'] ?? null, ['asc', 'desc'], 'asc'),
            params: $source === 'component' ? self::fixedParams($settings['params'] ?? null) : [],
            group: $source === 'posts' && isset($settings['group'])
                ? GroupSpec::fromSettings($settings['group'], $postType, self::intIn($settings['perPage'] ?? null, 1, 48, 12), 48)
                : null,
            whereExpr: $source === 'posts' ? (ExprWhere::source($settings['where'] ?? null) ?? '') : '',
            orderBy: $source === 'posts' ? ExprOrder::parse($settings['orderBy'] ?? null, self::modelFields($postType)) : [],
            sortLabelPosition: self::enum($settings['sortLabelPosition'] ?? null, ['outside', 'inside', 'hidden'], 'outside'),
            toolbar: self::parseToolbar($settings['toolbar'] ?? null),
            applyMode: self::enum($settings['applyMode'] ?? null, ['instant', 'deferred'], 'instant'),
            drawerSide: self::enum($settings['drawerSide'] ?? null, ['full', 'bottom', 'left', 'right'], 'full'),
            applyIcon: self::matching($apply['name'], self::ICON_RE),
            closeIcon: self::matching($close['name'], self::ICON_RE),
            applyIconPosition: $apply['position'] === 'end' ? 'end' : 'start',
            applyIconOnly: $apply['only'],
            drawerFilters: self::enum($settings['drawerFilters'] ?? null, self::DRAWER_FILTERS, 'same'),
        );
    }

    /**
     * @param array<string,mixed> $data output di toArray(); null se malformato.
     * I campi della sorgente terms e where/archive mancanti (dati salvati prima) prendono il default.
     */
    public static function fromArray(array $data): ?self
    {
        $data += ['taxonomy' => '', 'parent' => '', 'hideEmpty' => true, 'cardSize' => 'auto', 'where' => [], 'archive' => false, 'then' => '', 'thenOrder' => 'asc', 'params' => [], 'whereExpr' => '', 'orderBy' => [], 'sortLabelPosition' => 'outside', 'toolbar' => null, 'applyMode' => 'instant', 'drawerSide' => 'full', 'applyIcon' => '', 'closeIcon' => '', 'drawerFilters' => 'same', 'applyIconPosition' => 'start', 'applyIconOnly' => false];
        if (
            !self::hasTypes($data, [
            'node' => 'string', 'source' => 'string', 'component' => 'string', 'postType' => 'string',
            'perPage' => 'int', 'orderby' => 'string', 'order' => 'string', 'prefix' => 'string',
            'filters' => 'list', 'sorts' => 'list', 'views' => 'list', 'paging' => 'string',
            'counts' => 'bool', 'mobileFilters' => 'string',
            'taxonomy' => 'string', 'parent' => 'string', 'hideEmpty' => 'bool', 'cardSize' => 'string',
            'where' => 'list', 'archive' => 'bool', 'then' => 'string', 'thenOrder' => 'string',
            'whereExpr' => 'string', 'orderBy' => 'list', 'sortLabelPosition' => 'string',
            'applyMode' => 'string', 'drawerSide' => 'string', 'applyIcon' => 'string', 'closeIcon' => 'string',
            'drawerFilters' => 'string', 'applyIconPosition' => 'string', 'applyIconOnly' => 'bool',
            ])
        ) {
            return null;
        }
        foreach ($data['where'] as $clause) {
            if (!is_array($clause) || !is_string($clause['field'] ?? null) || !is_string($clause['op'] ?? null)) {
                return null;
            }
        }
        foreach ($data['orderBy'] as $entry) {
            if (!is_array($entry) || !is_string($entry['key'] ?? null) || !is_string($entry['dir'] ?? null)) {
                return null;
            }
        }
        if ($data['node'] === '' || !in_array($data['source'], ['posts', 'component', 'terms'], true)) {
            return null;
        }
        if ($data['source'] === 'posts' && $data['postType'] === '') {
            return null;
        }
        if ($data['source'] === 'component' && $data['component'] === '') {
            return null;
        }
        if ($data['source'] === 'terms' && $data['taxonomy'] === '') {
            return null;
        }
        foreach ($data['filters'] as $key => $filter) {
            // Filtri salvati prima di placeholder e hideLabel: il default.
            if (is_array($filter)) {
                $filter += ['placeholder' => '', 'hideLabel' => false, 'urlParam' => '', 'empty' => 'disable', 'count' => 'paren', 'searchTax' => [], 'urlAliases' => [], 'badge' => false, 'menuSearch' => false, 'actions' => false, 'icon' => '', 'optionFields' => [], 'optionDetail' => '', 'facet' => '', 'index' => '', 'chosen' => false, 'menuCount' => '', 'limit' => 0, 'drawerUi' => 'list', 'popoverWidth' => '', 'fuzzy' => false, 'fuzzyWords' => 'all', 'listMaxHeight' => ''];
                $filter += [
                    'orderby' => 'name',
                    'order' => 'asc',
                    'maxOptions' => ($filter['menuSearch'] === true || $filter['index'] !== '') ? self::OPTIONS_MAX : self::OPTIONS_DEFAULT,
                ];
                $data['filters'][$key] = $filter;
            }
            if (
                !is_array($filter) || !self::hasTypes($filter, [
                'key' => 'string', 'label' => 'string', 'type' => 'string', 'ui' => 'string',
                'multiple' => 'bool', 'taxonomy' => 'string', 'field' => 'string', 'fieldType' => 'string',
                'param' => 'string', 'presets' => 'list', 'placeholder' => 'string', 'hideLabel' => 'bool',
                'urlParam' => 'string', 'empty' => 'string', 'count' => 'string', 'searchTax' => 'list', 'urlAliases' => 'list',
                'badge' => 'bool', 'menuSearch' => 'bool', 'actions' => 'bool', 'icon' => 'string',
                'optionFields' => 'list', 'optionDetail' => 'string', 'facet' => 'string', 'index' => 'string',
                'chosen' => 'bool', 'menuCount' => 'string', 'limit' => 'int', 'drawerUi' => 'string',
                'popoverWidth' => 'string', 'orderby' => 'string', 'order' => 'string', 'maxOptions' => 'int',
                'fuzzy' => 'bool', 'fuzzyWords' => 'string', 'listMaxHeight' => 'string',
                ])
            ) {
                return null;
            }
            foreach ($filter['presets'] as $preset) {
                if (!is_string($preset)) {
                    return null;
                }
            }
            foreach ($filter['optionFields'] as $name) {
                if (!is_string($name)) {
                    return null;
                }
            }
        }
        foreach ($data['sorts'] as $sort) {
            if (
                !is_array($sort) || !self::hasTypes($sort, [
                'key' => 'string', 'label' => 'string', 'orderby' => 'string', 'order' => 'string',
                ])
            ) {
                return null;
            }
        }
        foreach ($data['views'] as $view) {
            if (!is_string($view)) {
                return null;
            }
        }
        if (!is_array($data['params'])) {
            return null;
        }
        foreach ($data['params'] as $name => $value) {
            if (!is_string($name) || preg_match(self::NAME_RE, $name) !== 1 || !self::paramValue($value)) {
                return null;
            }
        }

        return new self(
            node: $data['node'],
            source: $data['source'],
            component: $data['component'],
            postType: $data['postType'],
            perPage: $data['perPage'],
            orderby: $data['orderby'],
            order: $data['order'],
            prefix: $data['prefix'],
            filters: $data['filters'],
            sorts: $data['sorts'],
            views: $data['views'],
            paging: $data['paging'],
            counts: $data['counts'],
            mobileFilters: $data['mobileFilters'],
            taxonomy: $data['taxonomy'],
            parent: $data['parent'],
            hideEmpty: $data['hideEmpty'],
            cardSize: $data['cardSize'],
            where: $data['where'],
            archive: $data['archive'],
            then: $data['then'],
            thenOrder: $data['thenOrder'],
            params: $data['params'],
            group: is_array($data['group'] ?? null) ? GroupSpec::fromArray($data['group']) : null,
            whereExpr: $data['whereExpr'],
            orderBy: $data['orderBy'],
            sortLabelPosition: $data['sortLabelPosition'],
            toolbar: self::parseToolbar($data['toolbar']),
            applyMode: $data['applyMode'],
            drawerSide: $data['drawerSide'],
            applyIcon: $data['applyIcon'],
            closeIcon: $data['closeIcon'],
            drawerFilters: $data['drawerFilters'],
            applyIconPosition: $data['applyIconPosition'],
            applyIconOnly: $data['applyIconOnly'],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $data = [
            'node' => $this->node,
            'source' => $this->source,
            'component' => $this->component,
            'postType' => $this->postType,
            'perPage' => $this->perPage,
            'orderby' => $this->orderby,
            'order' => $this->order,
            'prefix' => $this->prefix,
            'filters' => $this->filters,
            'sorts' => $this->sorts,
            'views' => $this->views,
            'paging' => $this->paging,
            'counts' => $this->counts,
            'mobileFilters' => $this->mobileFilters,
            'taxonomy' => $this->taxonomy,
            'parent' => $this->parent,
            'hideEmpty' => $this->hideEmpty,
            'cardSize' => $this->cardSize,
            'where' => $this->where,
            'archive' => $this->archive,
            'then' => $this->then,
            'thenOrder' => $this->thenOrder,
            'params' => $this->params,
            'group' => $this->group?->toArray(),
            'whereExpr' => $this->whereExpr,
            'orderBy' => $this->orderBy,
            'sortLabelPosition' => $this->sortLabelPosition,
            'toolbar' => $this->toolbar,
            'applyMode' => $this->applyMode,
            'drawerSide' => $this->drawerSide,
            'applyIcon' => $this->applyIcon,
            'closeIcon' => $this->closeIcon,
            'drawerFilters' => $this->drawerFilters,
        ];
        // Le chiavi dell'icona nuova si scrivono solo quando cambiano il default: i dati salvati restano uguali.
        if ($this->applyIconPosition !== 'start') {
            $data['applyIconPosition'] = $this->applyIconPosition;
        }
        if ($this->applyIconOnly) {
            $data['applyIconOnly'] = true;
        }

        return $data;
    }

    /**
     * Definizioni dei campi del postType per chiave (campi dei gruppi con location postType).
     * @return array<string,array<string,mixed>>
     */
    public static function modelFields(string $postType): array
    {
        $fields = [];
        foreach (FieldValues::fieldsFor(['postType' => $postType]) as $field) {
            if (is_string($field['key'] ?? null)) {
                $fields[$field['key']] = $field;
            }
        }

        return $fields;
    }

    /** Nome del parametro URL: "<prefix>_<name>" (name = chiave di filtro, "sort", "page", "<key>_min"…). */
    public function param(string $name): string
    {
        return $this->prefix . '_' . $name;
    }

    /**
     * Nome nell'URL di un filtro: urlParam per la ricerca condivisa, altrimenti "<prefix>_<key>".
     * @param array<string,mixed> $filter
     */
    public function filterName(array $filter): string
    {
        $shared = self::filterParam($filter);

        return $shared !== '' ? $shared : $this->param((string) $filter['key']);
    }

    /** @return array{key:string,label:string,type:string,ui:string,multiple:bool,taxonomy:string,field:string,fieldType:string,param:string,presets:list<string>,placeholder:string,hideLabel:bool,urlParam:string,empty:string,count:string,searchTax:list<string>,urlAliases:list<string>,badge:bool,menuSearch:bool,actions:bool,icon:string,optionFields:list<string>,optionDetail:string,facet:string,index:string,chosen:bool,menuCount:string,limit:int,drawerUi:string,popoverWidth:string,orderby:string,order:string,maxOptions:int,fuzzy:bool,fuzzyWords:string,listMaxHeight:string}|null */
    public function filter(string $key): ?array
    {
        foreach ($this->filters as $filter) {
            if ($filter['key'] === $key) {
                return $filter;
            }
        }

        return null;
    }

    /** Nome nell'URL di un filtro di ricerca (urlParam); "" per gli altri tipi e per la ricerca senza urlParam. */
    /** @param array<string,mixed> $filter */
    public static function filterParam(array $filter): string
    {
        return $filter['type'] === 'search' ? (string) ($filter['urlParam'] ?? '') : '';
    }

    /**
     * Con sorgente termini resta solo il filtro di ricerca (per nome del termine).
     * @param list<mixed> $raws
     * @return list<mixed>
     */
    private static function searchOnly(array $raws): array
    {
        return array_values(array_filter($raws, static fn ($raw): bool => is_array($raw) && ($raw['type'] ?? null) === 'search'));
    }

    /**
     * @param list<mixed> $raws
     * @param array<string,string> $fieldTypes
     * @return list<array{key:string,label:string,type:string,ui:string,multiple:bool,taxonomy:string,field:string,fieldType:string,param:string,presets:list<string>,placeholder:string,hideLabel:bool,urlParam:string,empty:string,count:string,searchTax:list<string>,urlAliases:list<string>,badge:bool,menuSearch:bool,actions:bool,icon:string,optionFields:list<string>,optionDetail:string,facet:string,index:string,chosen:bool,menuCount:string,limit:int,drawerUi:string,popoverWidth:string,orderby:string,order:string,maxOptions:int,fuzzy:bool,fuzzyWords:string,listMaxHeight:string}>
     */
    private static function parseFilters(array $raws, array $fieldTypes): array
    {
        $filters = [];
        foreach ($raws as $raw) {
            if (count($filters) >= self::MAX_FILTERS) {
                break;
            }
            $filter = self::parseFilter($raw, $fieldTypes);
            if ($filter === null || in_array($filter['key'], array_column($filters, 'key'), true)) {
                continue;
            }
            $filters[] = $filter;
        }

        return $filters;
    }

    /**
     * @param array<string,string> $fieldTypes
     * @return array{key:string,label:string,type:string,ui:string,multiple:bool,taxonomy:string,field:string,fieldType:string,param:string,presets:list<string>,placeholder:string,hideLabel:bool,urlParam:string,empty:string,count:string,searchTax:list<string>,urlAliases:list<string>,badge:bool,menuSearch:bool,actions:bool,icon:string,optionFields:list<string>,optionDetail:string,facet:string,index:string,chosen:bool,menuCount:string,limit:int,drawerUi:string,popoverWidth:string,orderby:string,order:string,maxOptions:int,fuzzy:bool,fuzzyWords:string,listMaxHeight:string}|null
     */
    private static function parseFilter(mixed $raw, array $fieldTypes): ?array
    {
        if (!is_array($raw) || !self::validKey($raw['key'] ?? null)) {
            return null;
        }
        $key = (string) $raw['key'];
        $type = is_string($raw['type'] ?? null) ? $raw['type'] : '';
        $ui = is_string($raw['ui'] ?? null) ? $raw['ui'] : '';
        $taxonomy = '';
        $field = '';
        $fieldType = '';
        $param = '';
        $presets = [];
        $placeholder = '';
        // Etichetta solo per i lettori di schermo, per ogni tipo di filtro.
        $hideLabel = ($raw['hideLabel'] ?? false) === true;
        $urlParam = '';
        $searchTax = [];
        $empty = self::enum($raw['empty'] ?? null, ['disable', 'hide'], 'disable');
        $count = self::enum($raw['count'] ?? null, ['paren', 'plain', 'none'], 'paren');
        // Nomi vecchi del parametro, letti quando manca quello attuale: i link salvati restano validi.
        $urlAliases = [];
        // Badge del conteggio, ricerca nel menu, azioni del menu e icona della ricerca: solo i flag veri contano.
        $badge = ($raw['badge'] ?? false) === true;
        $menuSearch = ($raw['menuSearch'] ?? false) === true;
        $actions = ($raw['actions'] ?? false) === true;
        $icon = self::matching($raw['icon'] ?? null, self::ICON_RE);
        // Opzioni a lista lunga: campi del termine o del post correlato (al più 3), poi dettaglio e facet tra quelli.
        $optionFields = [];
        foreach (self::items($raw['optionFields'] ?? null) as $name) {
            $name = self::matching($name, self::OPTION_FIELD_RE);
            if ($name !== '' && !in_array($name, $optionFields, true) && count($optionFields) < self::OPTION_FIELDS_MAX) {
                $optionFields[] = $name;
            }
        }
        $optionDetail = self::matching($raw['optionDetail'] ?? null, self::OPTION_FIELD_RE);
        $optionDetail = in_array($optionDetail, $optionFields, true) ? $optionDetail : '';
        $facet = self::matching($raw['facet'] ?? null, self::OPTION_FIELD_RE);
        $facet = in_array($facet, $optionFields, true) ? $facet : '';
        $index = self::enum($raw['index'] ?? null, self::INDEX, '');
        $chosen = ($raw['chosen'] ?? false) === true;
        $menuCount = is_string($raw['menuCount'] ?? null) ? mb_substr(trim($raw['menuCount']), 0, 100) : '';
        // Larghezza del pannello della tendina per questo filtro: lunghezza CSS semplice (360px, 22rem, 40vw), altrimenti vuota.
        $popoverWidth = is_string($raw['popoverWidth'] ?? null) && preg_match('/^\d+(\.\d+)?(rem|em|px|vw|%)$/', trim($raw['popoverWidth'])) === 1
            ? trim($raw['popoverWidth']) : '';
        // Altezza della lista delle voci per questo filtro: lunghezza CSS semplice o none (lista intera), altrimenti vuota.
        $listMaxHeight = self::matching(is_string($raw['listMaxHeight'] ?? null) ? trim($raw['listMaxHeight']) : null, self::LIST_HEIGHT_RE);
        $limit = self::intIn($raw['limit'] ?? null, 1, 50, 0);
        $drawerUi = self::enum($raw['drawerUi'] ?? null, self::DRAWER_UI, 'list');
        // Ordine delle voci: name, count o field:<campo>; count va per default dal più usato.
        $orderby = self::optionOrderby($raw['orderby'] ?? null);
        $order = self::enum($raw['order'] ?? null, ['asc', 'desc'], $orderby === 'count' ? 'desc' : 'asc');
        // Voci caricate: con ricerca nel menu o indice A-Z la lista lunga è prevista, quindi fino al massimo.
        $maxOptions = self::intIn(
            is_string($raw['maxOptions'] ?? null) && preg_match('/\A\d{1,4}\z/', $raw['maxOptions']) === 1 ? (int) $raw['maxOptions'] : ($raw['maxOptions'] ?? null),
            1,
            self::OPTIONS_MAX,
            ($menuSearch || $index !== '') ? self::OPTIONS_MAX : self::OPTIONS_DEFAULT,
        );
        if (($raw['ui'] ?? null) !== 'range') {
            foreach (self::items($raw['urlAliases'] ?? null) as $alias) {
                $name = self::matching($alias, self::ALIAS_RE);
                if ($name !== '' && !in_array($name, $urlAliases, true) && count($urlAliases) < 5) {
                    $urlAliases[] = $name;
                }
            }
        }

        if ($type === 'taxonomy') {
            $taxonomy = self::matching($raw['taxonomy'] ?? null, self::TAXONOMY_RE);
            if ($taxonomy === '' || !in_array($ui, self::PICK_UI, true)) {
                return null;
            }
        } elseif ($type === 'field') {
            $field = self::matching($raw['field'] ?? null, self::NAME_RE);
            $fieldType = $field === '' ? '' : (string) ($fieldTypes[$field] ?? '');
            $isOptions = in_array($fieldType, ['select', 'boolean', 'relation'], true) && in_array($ui, self::PICK_UI, true);
            $isRange = in_array($fieldType, ['number', 'date'], true) && $ui === 'range';
            if (!$isOptions && !$isRange) {
                return null;
            }
        } elseif ($type === 'date') {
            if (($raw['field'] ?? null) !== null) {
                $field = self::matching($raw['field'], self::NAME_RE);
                if ($field === '' || ($fieldTypes[$field] ?? '') !== 'date') {
                    return null;
                }
                $fieldType = 'date';
            }
            if (!in_array($ui, ['pills', 'select', 'range'], true)) {
                return null;
            }
            if ($ui !== 'range') {
                $presets = self::presets($raw['presets'] ?? null);
            }
        } elseif ($type === 'search') {
            if ($ui !== 'text') {
                return null;
            }
            // Testo del segnaposto: al più 100 caratteri; il controllo resta senza segnaposto se vuoto.
            $placeholder = is_string($raw['placeholder'] ?? null) ? mb_substr(trim($raw['placeholder']), 0, 100) : '';
            // Nome nell'URL senza prefisso di collezione (?q= vale per più collezioni); "" usa prefisso_chiave.
            $urlParam = self::matching($raw['urlParam'] ?? null, self::URL_PARAM_RE);
            // Tassonomie in cui cercare il testo: slug validi, senza doppioni.
            foreach (self::items($raw['searchTax'] ?? null) as $taxonomy) {
                $slug = self::matching($taxonomy, self::TAXONOMY_RE);
                if ($slug !== '' && !in_array($slug, $searchTax, true)) {
                    $searchTax[] = $slug;
                }
            }
        } elseif ($type === 'param') {
            $param = self::matching($raw['param'] ?? null, self::NAME_RE);
            if ($param === '' || !in_array($ui, self::PARAM_UI, true)) {
                return null;
            }
        } else {
            return null;
        }
        // Con la ricerca nel menu il placeholder è il testo del campo di ricerca ({total} = numero di opzioni).
        if ($type !== 'search' && $menuSearch) {
            $placeholder = is_string($raw['placeholder'] ?? null) ? mb_substr(trim($raw['placeholder']), 0, 100) : '';
        }

        return [
            'key' => $key,
            'label' => self::label($raw['label'] ?? null, $key),
            'type' => $type,
            'ui' => $ui,
            'multiple' => ($raw['multiple'] ?? false) === true && in_array($ui, ['pills', 'checkboxes', 'dropdown'], true),
            'taxonomy' => $taxonomy,
            'field' => $field,
            'fieldType' => $fieldType,
            'param' => $param,
            'presets' => $presets,
            'placeholder' => $placeholder,
            'hideLabel' => $hideLabel,
            'urlParam' => $urlParam,
            'empty' => $empty,
            'count' => $count,
            'searchTax' => $searchTax,
            'urlAliases' => $urlAliases,
            'badge' => $badge,
            'menuSearch' => $menuSearch,
            'actions' => $actions,
            'icon' => $icon,
            'optionFields' => $optionFields,
            'optionDetail' => $optionDetail,
            'facet' => $facet,
            'index' => $index,
            'chosen' => $chosen,
            'menuCount' => $menuCount,
            'limit' => $limit,
            'drawerUi' => $drawerUi,
            'popoverWidth' => $popoverWidth,
            'orderby' => $orderby,
            'order' => $order,
            'maxOptions' => $maxOptions,
            // Correzione dei refusi di una ricerca senza risultati: solo per il filtro search.
            'fuzzy' => $type === 'search' && ($raw['fuzzy'] ?? false) === true,
            // Parole per la correzione: titoli e termini, oppure solo i termini di searchTax.
            'fuzzyWords' => ($raw['fuzzyWords'] ?? null) === 'terms' ? 'terms' : 'all',
            'listMaxHeight' => $listMaxHeight,
        ];
    }

    /**
     * @param list<mixed> $raws
     * @param array<string,string> $fieldTypes
     * @return list<array{key:string,label:string,orderby:string,order:string}>
     */
    private static function parseSorts(array $raws, array $fieldTypes, string $source): array
    {
        $sorts = [];
        foreach ($raws as $raw) {
            if (count($sorts) >= self::MAX_SORTS) {
                break;
            }
            if (!is_array($raw) || !self::validKey($raw['key'] ?? null)) {
                continue;
            }
            $key = (string) $raw['key'];
            $orderby = $raw['orderby'] ?? null;
            $order = $raw['order'] ?? null;
            if (
                !self::validOrderby($orderby, $fieldTypes, $source) || !in_array($order, ['asc', 'desc'], true)
                || in_array($key, array_column($sorts, 'key'), true)
            ) {
                continue;
            }
            $sorts[] = [
                'key' => $key,
                'label' => self::label($raw['label'] ?? null, $key),
                'orderby' => (string) $orderby,
                'order' => (string) $order,
            ];
        }

        return $sorts;
    }

    /**
     * @param list<mixed> $raws
     * @return list<string>
     */
    private static function parseViews(array $raws): array
    {
        $views = [];
        foreach ($raws as $view) {
            if (is_string($view) && in_array($view, ['grid', 'rows'], true) && !in_array($view, $views, true)) {
                $views[] = $view;
            }
        }

        return $views === [] ? ['grid'] : $views;
    }

    /**
     * Barra degli strumenti: aree start, end e below con le parti ammesse; ogni parte una sola volta (vince la prima),
     * i nomi sconosciuti si scartano. Null se assente o se tutte le aree sono vuote.
     * @return array{start:list<string>,end:list<string>,below:list<string>}|null
     */
    private static function parseToolbar(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $toolbar = ['start' => [], 'end' => [], 'below' => []];
        $seen = [];
        foreach (array_keys($toolbar) as $area) {
            foreach (self::items($raw[$area] ?? null) as $part) {
                if (is_string($part) && in_array($part, self::TOOLBAR_PARTS, true) && !in_array($part, $seen, true)) {
                    $seen[] = $part;
                    $toolbar[$area][] = $part;
                }
            }
        }

        return $seen === [] ? null : $toolbar;
    }

    /** @return list<string> */
    private static function presets(mixed $raw): array
    {
        $presets = [];
        foreach (self::items($raw) as $preset) {
            if (is_string($preset) && in_array($preset, self::PRESETS, true) && !in_array($preset, $presets, true)) {
                $presets[] = $preset;
            }
        }

        return $presets;
    }

    /**
     * Valori fissi validi: nome con NAME_RE → scalare o lista di scalari; il resto si scarta.
     * @return array<string,mixed>
     */
    private static function fixedParams(mixed $raw): array
    {
        $params = [];
        foreach (is_array($raw) ? $raw : [] as $name => $value) {
            if (is_string($name) && preg_match(self::NAME_RE, $name) === 1 && self::paramValue($value)) {
                $params[$name] = $value;
            }
        }

        return $params;
    }

    /** Scalare (testo, numero, booleano) o lista di scalari. */
    private static function paramValue(mixed $value): bool
    {
        if (is_array($value)) {
            return array_is_list($value) && array_filter($value, 'is_scalar') === $value;
        }

        return is_scalar($value);
    }

    private static function validKey(mixed $value): bool
    {
        return is_string($value) && preg_match(self::KEY_RE, $value) === 1 && !in_array($value, ['sort', 'page'], true);
    }

    /**
     * Ordinamento ammesso: per i posts date, title, menu_order; per i terms name, slug, count. Poi field:<chiave>
     * con un campo number, date, text o select.
     * @param array<string,string> $fieldTypes
     */
    private static function validOrderby(mixed $value, array $fieldTypes, string $source = 'posts'): bool
    {
        if (!is_string($value)) {
            return false;
        }
        if ($source === 'terms' ? in_array($value, self::TERM_ORDERBY, true) : in_array($value, ['date', 'title', 'menu_order'], true)) {
            return true;
        }
        if (!str_starts_with($value, 'field:')) {
            return false;
        }
        $fieldType = $fieldTypes[substr($value, 6)] ?? '';

        return in_array($fieldType, ['number', 'date', 'text', 'select'], true);
    }

    /** Ordine delle voci di un filtro: name, count o field:<campo del termine o del post correlato>; altrimenti name. */
    private static function optionOrderby(mixed $value): string
    {
        if (is_string($value) && in_array($value, self::OPTION_ORDERBY, true)) {
            return $value;
        }

        return is_string($value) && str_starts_with($value, 'field:') && self::matching(substr($value, 6), self::OPTION_FIELD_RE) !== ''
            ? $value : 'name';
    }

    private static function matching(mixed $value, string $pattern): string
    {
        return is_string($value) && preg_match($pattern, $value) === 1 ? $value : '';
    }

    /** @param list<string> $allowed */
    private static function enum(mixed $value, array $allowed, string $default): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $default;
    }

    private static function intIn(mixed $value, int $min, int $max, int $default): int
    {
        if (is_string($value) && preg_match('/\A\d{1,3}\z/', $value) === 1) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= $min && $value <= $max ? $value : $default;
    }

    private static function label(mixed $value, string $fallback): string
    {
        $label = is_string($value) ? trim(wp_strip_all_tags($value)) : '';

        return $label !== '' ? $label : $fallback;
    }

    /** @return list<mixed> */
    private static function items(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,string> $spec chiave → tipo atteso (string, bool, int, list)
     */
    private static function hasTypes(array $data, array $spec): bool
    {
        foreach ($spec as $key => $type) {
            if (!array_key_exists($key, $data)) {
                return false;
            }
            $value = $data[$key];
            $ok = match ($type) {
                'string' => is_string($value),
                'bool' => is_bool($value),
                'int' => is_int($value),
                'list' => is_array($value) && array_is_list($value),
                default => false,
            };
            if (!$ok) {
                return false;
            }
        }

        return true;
    }
}
