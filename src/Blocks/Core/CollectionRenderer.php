<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\CardRules;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\NodeValidator;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Content\ModelRepository;
use Nucleo\Extend\Components;
use Nucleo\Messages\BlockMessages;
use Nucleo\Runtime\Collection\CollectionConfig;
use Nucleo\Runtime\Collection\CollectionPart;
use Nucleo\Runtime\Collection\CollectionQuery;
use Nucleo\Runtime\Collection\GroupSpec;
use Nucleo\Runtime\Collection\CollectionState;
use Nucleo\Runtime\Collection\CollectionView;
use Nucleo\Runtime\Collection\ExprOrder;
use Nucleo\Runtime\Collection\ExprWhere;
use Nucleo\Runtime\Collection\Where;
use Nucleo\Schema\JsonSchemaValidator;
use Nucleo\Schema\ValidationError;

/**
 * nc/collection (docs/15-dati-dinamici.md, livello 2). Al salvataggio compila configurazione, scheda, testi e
 * primo stato senza filtri; lo slot nc/collection disegna la collezione a ogni richiesta.
 */
final class CollectionRenderer implements Renderer, NodeValidator
{
    private const CARD = 'nc/collection-card';
    private const EMPTY = 'nc/collection-empty';
    private const HEADER = 'nc/collection-header';
    private const COUNT = 'nc/collection-count';
    private const RESET = 'nc/collection-reset';
    private const FILTER = 'nc/collection-filter';
    private const COLLECTION = 'nc/collection';
    private const PICK_UI = ['pills', 'select', 'checkboxes', 'dropdown'];
    private const SORT_TYPES = ['number', 'date', 'text', 'select'];
    private const PICK_TYPES = ['select', 'boolean'];
    private const RANGE_TYPES = ['number', 'date'];
    /** Blocchi che leggono il post: nella scheda di un termine non ammessi. */
    private const TERM_BLOCKS = ['nc/post-title', 'nc/post-image', 'nc/post-meta', 'nc/repeater'];
    /** Sorgenti di dato legate al post o al ripetitore: nella scheda di un termine non ammesse (si usa term). */
    private const TERM_OTHER_SOURCES = ['post', 'nucleo', 'item', 'author', 'acf', 'metabox', 'jetengine'];
    /** Chiave di labels → campo di content. */
    private const LABELS = [
        'filters' => 'filtersLabel', 'apply' => 'applyLabel', 'more' => 'moreLabel', 'sort' => 'sortLabel',
        'close' => 'closeLabel', 'results' => 'resultsLabel', 'all' => 'allLabel', 'upcoming' => 'upcomingLabel',
        'past' => 'pastLabel', 'month' => 'monthLabel', 'from' => 'fromLabel', 'to' => 'toLabel',
        'grid' => 'gridLabel', 'rows' => 'rowsLabel', 'groupCountLabel' => 'groupCountLabel',
        'groupMissingLabel' => 'groupMissingLabel', 'groupMoreLabel' => 'groupMoreLabel',
        'menuSearch' => 'menuSearchLabel', 'menuReset' => 'menuResetLabel', 'menuApply' => 'menuApplyLabel',
        'drawerTitle' => 'drawerTitleLabel', 'remove' => 'removeLabel',
        'chosen' => 'chosenLabel', 'allOptions' => 'allOptionsLabel', 'moreOptions' => 'moreOptionsLabel',
        'index' => 'indexLabel', 'corrected' => 'correctedLabel',
    ];

    public function render(Node $node, RenderContext $ctx): string
    {
        $postType = $this->str($node->settings['postType'] ?? null, '');
        $source = $node->settings['source'] ?? null;
        if ($source === 'component') {
            $types = $this->paramTypes($this->str($node->settings['component'] ?? null, ''));
        } elseif ($source === 'terms') {
            $types = $this->fieldTypes('', $this->str($node->settings['taxonomy'] ?? null, ''));
        } else {
            $types = $this->fieldTypes($postType);
        }
        $config = CollectionConfig::fromSettings($node->id, $node->settings, $types);

        $cardNode = $this->child($node, self::CARD);
        $card = $cardNode?->children[0] ?? null;
        $template = $card === null ? ['html' => '', 'slots' => []] : $ctx->template($card);

        // Empty e header sono liste di template: la stampa riempie gli slot con CardRenderer::parts.
        $emptyNode = $this->child($node, self::EMPTY);
        $empty = $emptyNode === null ? [] : $this->templates($emptyNode, $ctx);
        $emptyNone = $emptyNode !== null && $emptyNode->children === [];
        $emptyClass = $emptyNode === null ? '' : $ctx->classes($emptyNode);

        // L'intestazione è resa una volta sola e non si aggiorna con il REST.
        $headerNode = $this->child($node, self::HEADER);
        $header = $headerNode === null ? [] : $this->templates($headerNode, $ctx);
        $headerClass = $headerNode === null ? '' : $ctx->classes($headerNode);

        // Solo i testi del documento: i predefiniti si traducono a ogni richiesta in CollectionView.
        $labels = [];
        foreach (self::LABELS as $key => $field) {
            $labels[$key] = $this->str($node->content[$field] ?? null, '');
        }
        // Messaggi (docs/contracts/messages.md): content.messages, alias e messaggi del sito, compilati qui;
        // i predefiniti restano in CollectionView, tradotti a ogni richiesta.
        $manifest = BlockMessages::manifest('nc/collection');
        $messages = $manifest !== null ? BlockMessages::compiled($manifest, $node->content) : [];

        $countNode = $this->child($node, self::COUNT);
        $count = null;
        $countBinds = [];
        $countClass = '';
        $zero = '';
        $hideZero = false;
        $countDisplay = 'visible';
        if ($countNode !== null) {
            $texts = CollectionPartRenderer::countTexts($countNode, $ctx);
            $count = $texts['count'];
            $countBinds = $texts['countBinds'] ?? [];
            $countClass = $ctx->classes($countNode);
            $zero = $texts['zero'];
            $hideZero = ($countNode->settings['hideZero'] ?? null) === true;
            $display = $countNode->settings['display'] ?? null;
            $countDisplay = in_array($display, ['visible', 'screen-reader', 'none'], true) ? $display : 'visible';
        }

        $resetNode = $this->child($node, self::RESET);
        $reset = $resetNode === null ? null : $this->str($resetNode->content['text'] ?? null, '');
        $resetClass = $resetNode === null ? '' : $ctx->classes($resetNode);

        $classes = preg_split('/\s+/', trim($ctx->classes($node))) ?: [];
        $class = implode(' ', array_values(array_filter(
            $classes,
            static fn (string $c): bool => $c !== '' && $c !== 'nc-collection',
        )));

        // Composta (ADR-017): un figlio che non è fisso né conteggio o reset; le parti sono in layout e parts.
        $composed = array_filter($node->children, static fn (Node $child): bool => self::composedChild($child->type)) !== [];

        $data = [
            'node' => $node->id,
            'config' => $config->toArray(),
            'template' => $template,
            'empty' => $empty,
            'emptyNone' => $emptyNone,
            'emptyClass' => $emptyClass,
            'header' => $header,
            'headerClass' => $headerClass,
            'count' => $count,
            'zero' => $zero,
            'hideZero' => $hideZero,
            'countDisplay' => $countDisplay,
            'reset' => $reset,
            'countClass' => $countClass,
            'resetClass' => $resetClass,
            'labels' => $labels,
            'class' => $class,
        ];
        if ($messages !== []) {
            $data['messages'] = $messages;
        }
        if ($countBinds !== []) {
            $data['countBinds'] = $countBinds;
        }
        if ($composed) {
            // Il layout sono i figli non fissi, già resi come template; le parti sono i dati per id.
            unset($data['count'], $data['countBinds'], $data['reset'], $data['countClass'], $data['resetClass']);
            $layout = [];
            foreach ($node->children as $child) {
                if (!in_array($child->type, CollectionPart::FIXED_TYPES, true)) {
                    $layout[] = $ctx->template($child);
                }
            }
            $data['layout'] = $layout;
            $data['parts'] = $this->partsData($node, $ctx);
        }

        $state = CollectionState::fromRequest($config, []);
        $fallback = CollectionView::render($data, $config, $state, CollectionQuery::page($config, $state, $template), 0);

        return $ctx->slot('nc/collection', $data, $fallback);
    }

    public function validateNode(array $node, string $path): array
    {
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $children = is_array($node['children'] ?? null) ? array_values($node['children']) : [];
        $errors = [];
        $source = $settings['source'] ?? 'posts';

        if ($source === 'component') {
            $name = is_string($settings['component'] ?? null) ? $settings['component'] : '';
            $dataSource = Components::instance()->dataSource($name);
            if ($dataSource === null) {
                $errors[] = $this->error(
                    "$path/settings/source",
                    __('the component source is not registered', 'nucleo'),
                    $settings['source'] ?? null,
                    __('use source posts, or a component registered by a plugin', 'nucleo'),
                    'unknown_component',
                );
            } else {
                $errors = array_merge(
                    $errors,
                    $this->paramErrors(self::items($settings['filters'] ?? null), $dataSource->schema()['params'], $path),
                    $this->paramsErrors($settings['params'] ?? null, $dataSource->schema()['params'], $path),
                );
            }
        } elseif ($source === 'terms') {
            $errors = array_merge($errors, $this->termErrors($settings, $path));
        } else {
            $postType = is_string($settings['postType'] ?? null) ? $settings['postType'] : '';
            if ($postType === '' || !CollectionQuery::postTypeAllowed($postType)) {
                $errors[] = $this->error(
                    "$path/settings/postType",
                    __('post type not registered', 'nucleo'),
                    $settings['postType'] ?? null,
                    __('use the slug of a post type of the model, public or not', 'nucleo'),
                    'unknown_post_type',
                );
            } else {
                $fieldTypes = $this->fieldTypes($postType);
                if (ExprWhere::isExpr($settings['where'] ?? null)) {
                    $errors = array_merge(
                        $errors,
                        ExprWhere::errors($settings['where'], $postType, CollectionConfig::modelFields($postType), "$path/settings/where"),
                    );
                } else {
                    foreach (Where::parse($settings['where'] ?? null, CollectionConfig::modelFields($postType))[1] as $message) {
                        $errors[] = $this->error(
                            "$path/settings/where",
                            $message,
                            $settings['where'] ?? null,
                            __('use a list of {field, op, value} conditions on fields of the content model', 'nucleo'),
                            'invalid_where',
                        );
                    }
                }
                $errors = array_merge(
                    $errors,
                    ExprOrder::errors($settings, $postType, CollectionConfig::modelFields($postType), "$path/settings/orderBy"),
                );
                if ($this->badOrderby($settings['orderby'] ?? null, $fieldTypes)) {
                    $errors[] = $this->error(
                        "$path/settings/orderby",
                        __('field not sortable', 'nucleo'),
                        $settings['orderby'],
                        __('sort by a number, date, text or select field of the post type', 'nucleo'),
                        'unknown_field',
                    );
                }
                $errors = array_merge(
                    $errors,
                    $this->filterErrors(self::items($settings['filters'] ?? null), $postType, $fieldTypes, $path),
                    $this->sortErrors(self::items($settings['sorts'] ?? null), $fieldTypes, $path),
                    GroupSpec::errors($settings['group'] ?? null, $postType, 48, "$path/settings/group"),
                );
            }
        }

        if ($source !== 'posts') {
            // where {expr} e orderBy esistono solo con source posts, come il where di lista.
            if (ExprWhere::isExpr($settings['where'] ?? null)) {
                $errors[] = $this->error(
                    "$path/settings/where",
                    __('where expressions are only allowed with source posts', 'nucleo'),
                    $settings['where'],
                    __('use a where list, or source posts', 'nucleo'),
                    'invalid_where',
                );
            }
            if (($settings['orderBy'] ?? null) !== null) {
                $errors[] = $this->error(
                    "$path/settings/orderBy",
                    __('orderBy is only allowed with source posts', 'nucleo'),
                    $settings['orderBy'],
                    __('use orderby, or source posts', 'nucleo'),
                    'invalid_orderby',
                );
            }
        }

        if ($source !== 'component' && ($settings['params'] ?? null) !== null) {
            $errors[] = $this->error(
                "$path/settings/params",
                __('params are only allowed with source component', 'nucleo'),
                $settings['params'],
                __('remove params, or use source component', 'nucleo'),
                'params_not_allowed',
            );
        }

        if (in_array($source, ['terms', 'component'], true) && ($settings['group'] ?? null) !== null) {
            $errors[] = $this->error(
                "$path/settings/group",
                __('groups are only allowed with source posts', 'nucleo'),
                $settings['group'],
                __('remove group, or use source posts', 'nucleo'),
                'group_not_allowed',
            );
        }

        $composed = array_filter($children, static fn (mixed $child): bool => is_array($child) && self::composedChild($child['type'] ?? null)) !== [];
        if ($composed) {
            $errors = array_merge($errors, $this->composedErrors($settings, $children, $path));
        }

        return array_merge($errors, $this->childErrors($children, $path, $source === 'terms'));
    }

    /**
     * Figlio che rende la collection composta: non è scheda, vuoto, intestazione, conteggio o reset (ADR-017).
     */
    private static function composedChild(mixed $type): bool
    {
        return is_string($type) && !in_array($type, [...CollectionPart::FIXED_TYPES, self::COUNT, self::RESET], true);
    }

    /**
     * Parti per id di una collection composta: ogni discendente dei figli del layout con un tipo di parte e senza
     * settings.target; non si entra in un nc/collection annidato.
     * @return array<string,array<string,mixed>>
     */
    private function partsData(Node $node, RenderContext $ctx): array
    {
        $parts = [];
        foreach ($node->children as $child) {
            if (!in_array($child->type, CollectionPart::FIXED_TYPES, true)) {
                $this->collectParts($child, $ctx, $parts);
            }
        }

        return $parts;
    }

    /** @param array<string,array<string,mixed>> $parts */
    private function collectParts(Node $node, RenderContext $ctx, array &$parts): void
    {
        if ($node->type === self::COLLECTION) {
            return;
        }
        if (array_key_exists($node->type, CollectionPart::TYPES) && !self::hasTarget($node->settings)) {
            $parts[$node->id] = CollectionPartRenderer::data($node, $ctx);
        }
        foreach ($node->children as $child) {
            $this->collectParts($child, $ctx, $parts);
        }
    }

    /**
     * Errori della collection composta: impostazioni del layout, filtri con drawerUi, parti senza filtro o doppie.
     * @param array<mixed> $settings
     * @param list<mixed> $children
     * @return list<ValidationError>
     */
    private function composedErrors(array $settings, array $children, string $path): array
    {
        $errors = [];
        foreach (CollectionPart::LAYOUT_SETTINGS as $key) {
            $value = $settings[$key] ?? null;
            if ($value !== null && $value !== (CollectionPart::LAYOUT_DEFAULTS[$key] ?? null)) {
                $errors[] = $this->error(
                    "$path/settings/$key",
                    __('a composed collection takes its layout from its parts, not from this setting', 'nucleo'),
                    $settings[$key],
                    __('remove the setting, and place the parts in the layout', 'nucleo'),
                    'layout_setting_composed',
                );
            }
        }
        $keys = [];
        foreach (self::items($settings['filters'] ?? null) as $i => $filter) {
            if (!is_array($filter)) {
                continue;
            }
            if (!in_array($filter['drawerUi'] ?? null, [null, 'list'], true)) {
                $errors[] = $this->error(
                    "$path/settings/filters/$i/drawerUi",
                    __('a composed collection takes its drawer from its parts, not from this setting', 'nucleo'),
                    $filter['drawerUi'],
                    __('remove drawerUi, and place the filter part in the drawer', 'nucleo'),
                    'layout_setting_composed',
                );
            }
            if (is_string($filter['key'] ?? null)) {
                $keys[] = $filter['key'];
            }
        }

        $seen = [];
        foreach (self::partNodes($children, "$path/children") as [$part, $partPath]) {
            $partSettings = is_array($part['settings'] ?? null) ? $part['settings'] : [];
            if ($part['type'] === self::FILTER) {
                $key = is_string($partSettings['key'] ?? null) ? $partSettings['key'] : '';
                if (!in_array($key, $keys, true)) {
                    $errors[] = $this->error(
                        "$partPath/settings/key",
                        __('filter part for a key not in the filters of the collection', 'nucleo'),
                        $key,
                        __('add the filter to settings.filters, or remove the part', 'nucleo'),
                        'unknown_filter_part',
                    );
                }
                $identity = "filter:$key";
            } else {
                $identity = (string) $part['type'];
            }
            if (isset($seen[$identity])) {
                $errors[] = $this->error(
                    $partPath,
                    __('a part appears twice in the collection', 'nucleo'),
                    $part['type'],
                    __('keep one part of each type, and one filter part per key', 'nucleo'),
                    'duplicate_part',
                );
            }
            $seen[$identity] = true;
        }

        return $errors;
    }

    /**
     * Parti di una collection composta (vedi partsData), come nodi grezzi con il loro percorso.
     * @param list<mixed> $children
     * @return list<array{0: array<mixed>, 1: string}>
     */
    private static function partNodes(array $children, string $path): array
    {
        $found = [];
        foreach ($children as $i => $child) {
            if (is_array($child) && !in_array($child['type'] ?? null, CollectionPart::FIXED_TYPES, true)) {
                self::collectPartNodes($child, "$path/$i", $found);
            }
        }

        return $found;
    }

    /**
     * @param array<mixed> $node
     * @param list<array{0: array<mixed>, 1: string}> $found
     */
    private static function collectPartNodes(array $node, string $path, array &$found): void
    {
        $type = $node['type'] ?? null;
        if ($type === self::COLLECTION) {
            return;
        }
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        if (is_string($type) && array_key_exists($type, CollectionPart::TYPES) && !self::hasTarget($settings)) {
            $found[] = [$node, $path];
        }
        foreach (is_array($node['children'] ?? null) ? array_values($node['children']) : [] as $i => $child) {
            if (is_array($child)) {
                self::collectPartNodes($child, "$path/children/$i", $found);
            }
        }
    }

    /** @param array<mixed> $settings */
    private static function hasTarget(array $settings): bool
    {
        return is_string($settings['target'] ?? null) && trim($settings['target']) !== '';
    }

    /**
     * Filtri che una collection di termini non accetta: tutti tranne search (#275).
     * @param list<mixed> $filters
     * @return list<mixed>
     */
    private static function nonSearchFilters(array $filters): array
    {
        return array_values(array_filter($filters, static fn ($f): bool => !is_array($f) || ($f['type'] ?? null) !== 'search'));
    }

    /**
     * Sorgente terms: tassonomia ammessa, parent esistente (slug, oppure "0" o vuoto), orderby ammesso, nessun
     * filtro né ordinamento.
     * @param array<string,mixed> $settings
     * @return list<ValidationError>
     */
    private function termErrors(array $settings, string $path): array
    {
        $taxonomy = is_string($settings['taxonomy'] ?? null) ? $settings['taxonomy'] : '';
        if (!CollectionQuery::taxonomyAllowed($taxonomy)) {
            return [$this->error(
                "$path/settings/taxonomy",
                __('taxonomy not registered or not public', 'nucleo'),
                $settings['taxonomy'] ?? null,
                __('use the slug of a public taxonomy, not nav_menu or wp_*', 'nucleo'),
                'unknown_taxonomy',
            )];
        }

        $errors = [];
        $parent = $settings['parent'] ?? '';
        // Stessa regola di CollectionConfig: un valore che la configurazione scarterebbe è un errore, non "tutti".
        $badParent = !is_string($parent) || ($parent !== '' && preg_match(CollectionConfig::PARENT_RE, $parent) !== 1);
        if ($badParent || ($parent !== '' && $parent !== '0' && get_term_by('slug', $parent, $taxonomy) === false)) {
            $errors[] = $this->error(
                "$path/settings/parent",
                __('parent term not found in the taxonomy', 'nucleo'),
                $parent,
                __('use the slug of an existing term, 0 for the top level, or leave it empty for all terms', 'nucleo'),
                'unknown_term',
            );
        }

        if ($this->badOrderby($settings['orderby'] ?? null, $this->fieldTypes('', $taxonomy), 'terms')) {
            $errors[] = $this->error(
                "$path/settings/orderby",
                __('field not sortable', 'nucleo'),
                $settings['orderby'],
                __('sort by name, slug, count, or a number, date, text or select field of the taxonomy', 'nucleo'),
                'unknown_field',
            );
        }

        if (self::nonSearchFilters(self::items($settings['filters'] ?? null)) !== [] || self::items($settings['sorts'] ?? null) !== []) {
            $errors[] = $this->error(
                "$path/settings/filters",
                __('a terms collection accepts only the search filter and no sorts', 'nucleo'),
                null,
                __('keep at most a filter of type search (it searches the term name); use orderby instead of sorts', 'nucleo'),
                'terms_no_filters',
            );
        }

        return $errors;
    }

    /**
     * @param list<mixed> $filters
     * @param array<string,string> $fieldTypes
     * @return list<ValidationError>
     */
    private function filterErrors(array $filters, string $postType, array $fieldTypes, string $path): array
    {
        $errors = [];
        $keys = [];
        foreach ($filters as $i => $filter) {
            if (!is_array($filter)) {
                continue;
            }
            $base = "$path/settings/filters/$i";
            $key = $filter['key'] ?? null;
            if (is_string($key)) {
                if ($key === 'sort' || $key === 'page' || in_array($key, $keys, true)) {
                    $errors[] = $this->error(
                        "$base/key",
                        __('filter key repeated or reserved', 'nucleo'),
                        $key,
                        __('use a unique key, different from sort and page', 'nucleo'),
                        'duplicate_key',
                    );
                }
                $keys[] = $key;
            }

            $type = $filter['type'] ?? null;
            $ui = $filter['ui'] ?? null;
            if ($type === 'taxonomy') {
                $taxonomy = $filter['taxonomy'] ?? null;
                if (!is_string($taxonomy) || !taxonomy_exists($taxonomy) || !in_array($taxonomy, get_object_taxonomies($postType), true)) {
                    $errors[] = $this->error(
                        "$base/taxonomy",
                        __('taxonomy not registered or not attached to the post type', 'nucleo'),
                        $taxonomy ?? null,
                        __('use a taxonomy attached to the post type', 'nucleo'),
                        'unknown_taxonomy',
                    );
                }
                if (!in_array($ui, self::PICK_UI, true)) {
                    $errors[] = $this->badUi("$base/ui", $ui, self::PICK_UI);
                }
            } elseif ($type === 'field') {
                $field = $filter['field'] ?? null;
                $fieldType = is_string($field) ? ($fieldTypes[$field] ?? null) : null;
                // La relazione si filtra come una scelta: stessi ui del select.
                if (!in_array($fieldType, array_merge(self::PICK_TYPES, self::RANGE_TYPES, ['relation']), true)) {
                    $errors[] = $this->unknownField("$base/field", $field);
                } elseif (in_array($fieldType, array_merge(self::PICK_TYPES, ['relation']), true)) {
                    if (!in_array($ui, self::PICK_UI, true)) {
                        $errors[] = $this->badUi("$base/ui", $ui, self::PICK_UI);
                    }
                } elseif ($ui !== 'range') {
                    $errors[] = $this->badUi("$base/ui", $ui, ['range']);
                }
            } elseif ($type === 'date') {
                $field = $filter['field'] ?? null;
                if ($field !== null && (!is_string($field) || ($fieldTypes[$field] ?? null) !== 'date')) {
                    $errors[] = $this->unknownField("$base/field", $filter['field']);
                }
                if (!in_array($ui, ['pills', 'select', 'range'], true)) {
                    $errors[] = $this->badUi("$base/ui", $ui, ['pills', 'select', 'range']);
                }
            } elseif ($type === 'search') {
                if ($ui !== 'text') {
                    $errors[] = $this->badUi("$base/ui", $ui, ['text']);
                }
            }

            // Il parametro URL si legge solo nei filtri di ricerca, e non può coprire le variabili di WordPress o di Nucleo.
            $urlParam = $filter['urlParam'] ?? null;
            if ($urlParam !== null) {
                $publicVars = isset($GLOBALS['wp']) && is_array($GLOBALS['wp']->public_query_vars ?? null) ? $GLOBALS['wp']->public_query_vars : [];
                $reserved = ['append', 'ctx', 'sig', 'rest_route', 's'];
                if ($type !== 'search' || !is_string($urlParam) || in_array($urlParam, $reserved, true) || in_array($urlParam, $publicVars, true)) {
                    $errors[] = $this->error(
                        "$base/urlParam",
                        __('url parameter not allowed for this filter', 'nucleo'),
                        $urlParam,
                        __('use a search filter with a parameter that is not a WordPress or Nucleo variable', 'nucleo'),
                        'bad_url_param',
                    );
                }
            }
            // Un alias non può coprire la ricerca del sito né le variabili di WordPress o di Nucleo.
            $publicVars = isset($GLOBALS['wp']) && is_array($GLOBALS['wp']->public_query_vars ?? null) ? $GLOBALS['wp']->public_query_vars : [];
            foreach (is_array($filter['urlAliases'] ?? null) ? $filter['urlAliases'] : [] as $i => $alias) {
                if (!is_string($alias) || in_array($alias, ['append', 'ctx', 'sig', 'rest_route', 's'], true) || in_array($alias, $publicVars, true)) {
                    $errors[] = $this->error(
                        "$base/urlAliases/$i",
                        __('url parameter not allowed for this filter', 'nucleo'),
                        $alias,
                        __('use an old parameter name that is not a WordPress or Nucleo variable', 'nucleo'),
                        'bad_url_param',
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * Filtri param: il parametro deve esistere in schema().params della sorgente component.
     * @param list<mixed> $filters
     * @param array<string,mixed> $params
     * @return list<ValidationError>
     */
    private function paramErrors(array $filters, array $params, string $path): array
    {
        $errors = [];
        foreach ($filters as $i => $filter) {
            if (!is_array($filter) || ($filter['type'] ?? null) !== 'param') {
                continue;
            }
            $param = $filter['param'] ?? null;
            // Ui range: servono entrambe le chiavi param_min e param_max nello schema.
            $needed = ($filter['ui'] ?? null) === 'range' && is_string($param)
                ? [$param . '_min', $param . '_max']
                : [$param];
            foreach ($needed as $name) {
                if (!is_string($name) || !array_key_exists($name, $params)) {
                    $errors[] = $this->unknownField("$path/settings/filters/$i/param", $param);
                    break;
                }
            }
        }

        return $errors;
    }

    /**
     * settings.params della sorgente component: ogni chiave deve esistere in schema()['params'] e il valore
     * deve rispettare il suo schema (scalare o lista di scalari).
     * @param array<string,mixed> $params
     * @return list<ValidationError>
     */
    private function paramsErrors(mixed $values, array $params, string $path): array
    {
        if ($values === null) {
            return [];
        }
        if (!is_array($values) || (array_is_list($values) && $values !== [])) {
            return [$this->error(
                "$path/settings/params",
                __('params must be an object of param values', 'nucleo'),
                $values,
                __('use an object with the keys of schema params of the source', 'nucleo'),
                'invalid_param',
            )];
        }

        $validator = new JsonSchemaValidator();
        $errors = [];
        foreach ($values as $key => $value) {
            $base = "$path/settings/params/$key";
            $def = is_string($key) ? ($params[$key] ?? null) : null;
            if (!is_array($def)) {
                $errors[] = $this->unknownField($base, $key);
                continue;
            }
            foreach ($validator->validate($value, $def) as $error) {
                $errors[] = $this->error(
                    $base,
                    $error->message,
                    $value,
                    __('use a value valid for the param schema of the source', 'nucleo'),
                    'invalid_param',
                );
            }
        }

        return $errors;
    }

    /**
     * Tipi dei parametri della sorgente component (type dello schema), come fieldTypes.
     * @return array<string,string>
     */
    private function paramTypes(string $name): array
    {
        $source = Components::instance()->dataSource($name);
        if ($source === null) {
            return [];
        }
        $types = [];
        foreach ($source->schema()['params'] as $key => $def) {
            if (is_string($def['type'] ?? null)) {
                $types[(string) $key] = $def['type'];
            }
        }

        return $types;
    }

    /**
     * @param list<mixed> $sorts
     * @param array<string,string> $fieldTypes
     * @return list<ValidationError>
     */
    private function sortErrors(array $sorts, array $fieldTypes, string $path): array
    {
        $errors = [];
        $keys = [];
        foreach ($sorts as $i => $sort) {
            if (!is_array($sort)) {
                continue;
            }
            $base = "$path/settings/sorts/$i";
            $key = $sort['key'] ?? null;
            if (is_string($key)) {
                if ($key === 'sort' || $key === 'page' || in_array($key, $keys, true)) {
                    $errors[] = $this->error(
                        "$base/key",
                        __('sort key repeated or reserved', 'nucleo'),
                        $key,
                        __('use a unique key, different from sort and page', 'nucleo'),
                        'duplicate_key',
                    );
                }
                $keys[] = $key;
            }
            if ($this->badOrderby($sort['orderby'] ?? null, $fieldTypes)) {
                $errors[] = $this->unknownField("$base/orderby", $sort['orderby'] ?? null);
            }
        }

        return $errors;
    }

    /**
     * Ordinamento non ammesso. Con source terms, name, slug e count sono sempre ammessi; null vale il default.
     * @param array<string,string> $fieldTypes
     */
    private function badOrderby(mixed $orderby, array $fieldTypes, string $source = 'posts'): bool
    {
        if ($source === 'terms' && $orderby !== null) {
            if (in_array($orderby, ['name', 'slug', 'count'], true)) {
                return false;
            }
            if (!is_string($orderby) || !str_starts_with($orderby, 'field:')) {
                return true;
            }
        }
        if (!is_string($orderby) || !str_starts_with($orderby, 'field:')) {
            return false;
        }

        return !in_array($fieldTypes[substr($orderby, 6)] ?? null, self::SORT_TYPES, true);
    }

    /**
     * @param list<mixed> $children
     * @return list<ValidationError>
     */
    private function childErrors(array $children, string $path, bool $terms = false): array
    {
        $errors = [];
        $cards = [];
        $headers = 0;
        foreach ($children as $i => $child) {
            if (!is_array($child)) {
                continue;
            }
            if (($child['type'] ?? null) === self::CARD) {
                $cards[] = $i;
            }
            if (($child['type'] ?? null) === self::HEADER) {
                $headers++;
            }
            // Le parti della collezione sono lette come dati e mai compilate: una condizione su di loro sarebbe ignorata.
            $when = $child['visibility']['when'] ?? null;
            if (in_array($child['type'] ?? null, [self::CARD, self::EMPTY, self::HEADER, self::COUNT, self::RESET], true) && is_array($when) && $when !== []) {
                $errors[] = $this->error(
                    "$path/children/$i/visibility/when",
                    __('collection parts do not take visibility conditions: the collection is cached and shared by every visitor', 'nucleo'),
                    null,
                    __('put filled or empty on a node inside the part; put visitor conditions on the nc/collection node', 'nucleo'),
                    'card_block_not_allowed',
                );
            }
        }
        if (count($cards) !== 1) {
            $errors[] = $this->error(
                "$path/children",
                __('nc/collection needs exactly one card: nc/collection-card', 'nucleo'),
                count($cards),
                __('add one nc/collection-card child with one node inside', 'nucleo'),
                'card_missing',
            );
        }
        if ($headers > 1) {
            $errors[] = $this->error(
                "$path/children",
                __('nc/collection accepts one header: nc/collection-header', 'nucleo'),
                $headers,
                __('keep one nc/collection-header child and move the rest of the text into it', 'nucleo'),
                'header_duplicate',
            );
        }
        if ($cards === []) {
            return $errors;
        }

        $card = $children[$cards[0]];
        $cardChildren = is_array($card['children'] ?? null) ? array_values($card['children']) : [];
        $cardPath = "$path/children/{$cards[0]}/children";
        if (count($cardChildren) > 1) {
            $errors[] = $this->error(
                $cardPath,
                __('the card accepts one child', 'nucleo'),
                count($cardChildren),
                __('wrap the card nodes in one nc/container or use a ref to a section', 'nucleo'),
                'card_missing',
            );
        }
        if (is_array($cardChildren[0] ?? null)) {
            array_push($errors, ...CardRules::errors($cardChildren[0], "$cardPath/0"));
            if ($terms && self::readsOtherThanTerm($cardChildren[0])) {
                $errors[] = $this->error(
                    "$cardPath/0",
                    __('the card of a terms collection reads the term, not the post or other sources', 'nucleo'),
                    $cardChildren[0]['type'] ?? null,
                    __('the card of a term reads the term with source term', 'nucleo'),
                    'card_term_source',
                );
            }
        }

        return $errors;
    }

    /**
     * Scheda di un termine: blocchi che leggono il post, o sorgenti diverse da term, a ogni profondità.
     * @param array<mixed> $node
     */
    private static function readsOtherThanTerm(array $node): bool
    {
        foreach ($node as $key => $value) {
            if ($key === 'type' && is_string($value) && in_array($value, self::TERM_BLOCKS, true)) {
                return true;
            }
            if ($key === 'source' && is_string($value) && in_array($value, self::TERM_OTHER_SOURCES, true)) {
                return true;
            }
            if (is_array($value) && self::readsOtherThanTerm($value)) {
                return true;
            }
        }

        return false;
    }

    private function unknownField(string $path, mixed $value): ValidationError
    {
        return $this->error(
            $path,
            __('field not in the model of the post type, or type not allowed here', 'nucleo'),
            $value,
            __('use a field of the post type with a type allowed for this filter or sort', 'nucleo'),
            'unknown_field',
        );
    }

    /** @param list<string> $allowed */
    private function badUi(string $path, mixed $value, array $allowed): ValidationError
    {
        return new ValidationError(
            $path,
            __('ui not allowed for this filter type', 'nucleo'),
            $value,
            $allowed,
            __('use one of the allowed ui values', 'nucleo'),
            'bad_ui',
        );
    }

    private function error(string $path, string $message, mixed $value, string $hint, string $code): ValidationError
    {
        return new ValidationError($path, $message, $value, [], $hint, $code);
    }

    /**
     * Tipi dei campi del modello per la localizzazione: il tipo di contenuto (postType) oppure la tassonomia.
     * @return array<string,string>
     */
    private function fieldTypes(string $postType, string $taxonomy = ''): array
    {
        $types = [];
        $location = $taxonomy !== '' ? ['taxonomy', $taxonomy] : ['postType', $postType];
        $groups = ModelRepository::model()['fieldGroups'] ?? [];
        if ($location[1] === '' || !is_array($groups)) {
            return $types;
        }
        foreach ($groups as $group) {
            if (!is_array($group) || ($group['location'][$location[0]] ?? null) !== $location[1]) {
                continue;
            }
            foreach (self::items($group['fields'] ?? null) as $field) {
                if (is_array($field) && is_string($field['key'] ?? null) && is_string($field['type'] ?? null)) {
                    $types[$field['key']] = $field['type'];
                }
            }
        }

        return $types;
    }

    /**
     * Un template per figlio, da riempire al momento della stampa (gli slot non si perdono nel fallback).
     * @return list<array<string,mixed>>
     */
    private function templates(Node $node, RenderContext $ctx): array
    {
        $templates = [];
        foreach ($node->children as $child) {
            $templates[] = $ctx->template($child);
        }

        return $templates;
    }

    private function child(Node $node, string $type): ?Node
    {
        foreach ($node->children as $child) {
            if ($child->type === $type) {
                return $child;
            }
        }

        return null;
    }

    /** @return list<mixed> */
    private static function items(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    private function str(mixed $value, string $default): string
    {
        return is_string($value) ? $value : $default;
    }
}
