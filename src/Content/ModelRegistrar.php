<?php

declare(strict_types=1);

namespace Nucleo\Content;

defined('ABSPATH') || exit;

use Nucleo\Services;

/**
 * Registra in WordPress tipi, tassonomie e meta del modello salvato. Legge l'artefatto dello store.
 * Con lo store vuoto (generazione nuova dopo un reset o un import, cache cancellata) legge l'opzione dal database,
 * con una query e senza scrivere: la ricostruzione la fa StoreMaintenance fuori dal frontend.
 */
final class ModelRegistrar
{
    /** @var array{postType: array<string,object>, taxonomy: array<string,object>} oggetti registrati da questa classe nella richiesta */
    private static array $registered = ['postType' => [], 'taxonomy' => []];

    /** Chiamata da Layout\PostTypes::registerTypes() su init. Senza modello non registra nulla. */
    public static function registerAll(): void
    {
        $model = self::current();
        if ($model !== null) {
            self::registerModel($model);
        }
    }

    /**
     * Registra tipi, tassonomie e meta di un modello dato: anche il dry-run di un import, solo per la richiesta in corso.
     *
     * @param array<string,mixed> $model
     */
    public static function registerModel(array $model): void
    {

        foreach ($model['postTypes'] ?? [] as $postType) {
            if (!post_type_exists($postType['slug'])) {
                $object = register_post_type($postType['slug'], self::postTypeArgs($postType));
                if ($object instanceof \WP_Post_Type) {
                    self::$registered['postType'][$postType['slug']] = $object;
                }
            }
        }

        foreach ($model['taxonomies'] ?? [] as $taxonomy) {
            if (!taxonomy_exists($taxonomy['slug'])) {
                $object = register_taxonomy($taxonomy['slug'], $taxonomy['postTypes'] ?? [], self::taxonomyArgs($taxonomy));
                if ($object instanceof \WP_Taxonomy) {
                    self::$registered['taxonomy'][$taxonomy['slug']] = $object;
                }
            }
        }

        foreach ($model['fieldGroups'] ?? [] as $group) {
            $location = $group['location'];
            foreach ($group['fields'] ?? [] as $field) {
                if (isset($location['postType'])) {
                    register_post_meta($location['postType'], $field['key'], self::metaArgs($field));
                } else {
                    register_term_meta($location['taxonomy'], $field['key'], self::metaArgs($field));
                }
            }
        }
    }

    /**
     * Il tipo ('postType') o la tassonomia ('taxonomy') registrato ora è quello registrato da questa classe:
     * se altro codice l'ha tolto e registrato di nuovo, non lo è più.
     */
    /**
     * Registra solo i tipi e le tassonomie del modello che non esistono, con i loro campi. Restituisce cosa ha
     * aggiunto, per unregister().
     *
     * @param array<string,mixed> $model
     * @return array{postType: list<string>, taxonomy: list<string>}
     */
    public static function registerMissing(array $model): array
    {
        $types = array_values(array_filter(
            is_array($model['postTypes'] ?? null) ? $model['postTypes'] : [],
            static fn (mixed $t): bool => is_array($t) && is_string($t['slug'] ?? null) && !post_type_exists($t['slug']),
        ));
        $taxonomies = array_values(array_filter(
            is_array($model['taxonomies'] ?? null) ? $model['taxonomies'] : [],
            static fn (mixed $t): bool => is_array($t) && is_string($t['slug'] ?? null) && !taxonomy_exists($t['slug']),
        ));
        $typeSlugs = array_column($types, 'slug');
        $taxonomySlugs = array_column($taxonomies, 'slug');
        if ($typeSlugs === [] && $taxonomySlugs === []) {
            return ['postType' => [], 'taxonomy' => []];
        }
        $groups = array_values(array_filter(
            is_array($model['fieldGroups'] ?? null) ? $model['fieldGroups'] : [],
            static fn (mixed $g): bool => is_array($g) && (
                in_array($g['location']['postType'] ?? null, $typeSlugs, true)
                || in_array($g['location']['taxonomy'] ?? null, $taxonomySlugs, true)
            ),
        ));
        self::registerModel(['postTypes' => $types, 'taxonomies' => $taxonomies, 'fieldGroups' => $groups]);

        return [
            'postType' => array_values(array_filter($typeSlugs, 'post_type_exists')),
            'taxonomy' => array_values(array_filter($taxonomySlugs, 'taxonomy_exists')),
        ];
    }

    /**
     * Toglie i tipi e le tassonomie aggiunti da registerMissing().
     *
     * @param array{postType: list<string>, taxonomy: list<string>} $added
     */
    public static function unregister(array $added): void
    {
        foreach ($added['taxonomy'] as $slug) {
            unregister_taxonomy($slug);
            unset(self::$registered['taxonomy'][$slug]);
        }
        foreach ($added['postType'] as $slug) {
            unregister_post_type($slug);
            unset(self::$registered['postType'][$slug]);
        }
    }

    public static function registered(string $kind, string $slug): bool
    {
        $current = $kind === 'postType' ? get_post_type_object($slug) : get_taxonomy($slug);

        return isset(self::$registered[$kind][$slug]) && self::$registered[$kind][$slug] === $current;
    }

    /**
     * Modello da registrare. Nessuna query se l'artefatto c'è, o se manca in uno store sano (con i token):
     * lì manca perché nessuno ha mai salvato un modello.
     *
     * @return array<string,mixed>|null
     */
    private static function current(): ?array
    {
        $store = Services::store();
        $model = $store->get(ModelRepository::ARTIFACT);
        if ($model !== null || $store->get('tokens') !== null) {
            return $model;
        }
        $stored = get_option(ModelRepository::OPTION, null);

        return is_array($stored) ? $stored : null;
    }

    /**
     * Visibilità: il tipo è sempre visibile nell'amministrazione; se non è pubblico non è nei menu, nella ricerca né interrogabile.
     *
     * @param array<string,mixed> $type
     * @return array<string,mixed>
     */
    private static function postTypeArgs(array $type): array
    {
        $public = $type['public'] ?? true;
        $args = [
            'label' => $type['plural'],
            'labels' => self::postTypeLabels($type['singular'], $type['plural']),
            'public' => $public,
            'show_ui' => true,
            'has_archive' => $type['hasArchive'] ?? false,
            'rewrite' => ['slug' => ($type['rewrite'] ?? '') ?: $type['slug']],
            'supports' => $type['supports'] ?? ['title'],
            'show_in_rest' => true,
        ];
        if (!$public) {
            $args['show_in_nav_menus'] = false;
            $args['publicly_queryable'] = false;
            $args['exclude_from_search'] = true;
        }
        if (isset($type['icon'])) {
            $args['menu_icon'] = $type['icon'];
        }

        return $args;
    }

    /**
     * @param array<string,mixed> $taxonomy
     * @return array<string,mixed>
     */
    private static function taxonomyArgs(array $taxonomy): array
    {
        $public = $taxonomy['public'] ?? true;
        $args = [
            'label' => $taxonomy['plural'],
            'labels' => self::taxonomyLabels($taxonomy['singular'], $taxonomy['plural']),
            'hierarchical' => $taxonomy['hierarchical'] ?? false,
            'public' => $public,
            'show_ui' => true,
            'rewrite' => ['slug' => $taxonomy['slug']],
            'show_in_rest' => true,
        ];
        if (!$public) {
            $args['show_in_nav_menus'] = false;
            $args['publicly_queryable'] = false;
            $args['exclude_from_search'] = true;
        }

        return $args;
    }

    /**
     * Etichette neutre: nessuna concordanza di genere, solo il nome singolare e plurale del modello.
     *
     * @return array<string,string>
     */
    private static function postTypeLabels(string $singular, string $plural): array
    {
        return [
            'name' => $plural,
            'singular_name' => $singular,
            'menu_name' => $plural,
            'name_admin_bar' => $singular,
            'add_new' => __('Add new', 'nucleo'),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'add_new_item' => sprintf(__('Add %s', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'new_item' => sprintf(__('New %s', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'edit_item' => sprintf(__('Edit %s', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'view_item' => sprintf(__('View %s', 'nucleo'), $singular),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'view_items' => sprintf(__('View %s', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'all_items' => sprintf(__('All %s', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'search_items' => sprintf(__('Search %s', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'not_found' => sprintf(__('No %s found', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'not_found_in_trash' => sprintf(__('No %s found in Trash', 'nucleo'), $plural),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'archives' => sprintf(__('%s archives', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'attributes' => sprintf(__('%s attributes', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'insert_into_item' => sprintf(__('Insert into %s', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'uploaded_to_this_item' => sprintf(__('Uploaded to this %s', 'nucleo'), $singular),
            'featured_image' => __('Featured image', 'nucleo'),
            'set_featured_image' => __('Set featured image', 'nucleo'),
            'remove_featured_image' => __('Remove featured image', 'nucleo'),
            'use_featured_image' => __('Use as featured image', 'nucleo'),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'filter_items_list' => sprintf(__('Filter %s list', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'items_list_navigation' => sprintf(__('%s list navigation', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'items_list' => sprintf(__('%s list', 'nucleo'), $plural),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'item_published' => sprintf(__('%s published.', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'item_updated' => sprintf(__('%s updated.', 'nucleo'), $singular),
        ];
    }

    /**
     * @return array<string,string>
     */
    private static function taxonomyLabels(string $singular, string $plural): array
    {
        return [
            'name' => $plural,
            'singular_name' => $singular,
            'menu_name' => $plural,
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'all_items' => sprintf(__('All %s', 'nucleo'), $plural),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'edit_item' => sprintf(__('Edit %s', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'view_item' => sprintf(__('View %s', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'update_item' => sprintf(__('Update %s', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'add_new_item' => sprintf(__('Add %s', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'new_item_name' => sprintf(__('New %s name', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'parent_item' => sprintf(__('Parent %s', 'nucleo'), $singular),
            /* translators: %s: singular name of the content type or taxonomy, from the content model. */
            'parent_item_colon' => sprintf(__('Parent %s:', 'nucleo'), $singular),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'search_items' => sprintf(__('Search %s', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'popular_items' => sprintf(__('Popular %s', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'separate_items_with_commas' => sprintf(__('Separate %s with commas', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'add_or_remove_items' => sprintf(__('Add or remove %s', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'choose_from_most_used' => sprintf(__('Choose from the most used %s', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'not_found' => sprintf(__('No %s found', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'no_terms' => sprintf(__('No %s', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'items_list_navigation' => sprintf(__('%s list navigation', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'items_list' => sprintf(__('%s list', 'nucleo'), $plural),
            /* translators: %s: plural name of the content type or taxonomy, from the content model. */
            'back_to_items' => sprintf(__('Back to %s', 'nucleo'), $plural),
        ];
    }

    /**
     * @param array<string,mixed> $field
     * @return array<string,mixed>
     */
    private static function metaArgs(array $field): array
    {
        $schema = self::metaSchema($field);

        return [
            'type' => $schema['type'],
            'single' => true,
            'description' => (string) $field['label'],
            'show_in_rest' => ['schema' => $schema],
        ];
    }

    /**
     * @param array<string,mixed> $field
     * @return array<string,mixed>
     */
    private static function metaSchema(array $field): array
    {
        $multiple = !empty($field['multiple']);

        return match ($field['type']) {
            'number' => ['type' => 'number'],
            'boolean' => ['type' => 'boolean'],
            'image', 'file' => ['type' => 'integer'],
            'relation' => $multiple ? ['type' => 'array', 'items' => ['type' => 'integer']] : ['type' => 'integer'],
            'select' => $multiple ? ['type' => 'array', 'items' => ['type' => 'string']] : ['type' => 'string'],
            'repeater' => ['type' => 'array', 'items' => ['type' => 'object']],
            default => ['type' => 'string'],
        };
    }
}
