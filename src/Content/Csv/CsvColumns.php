<?php

declare(strict_types=1);

namespace Nucleo\Content\Csv;

defined('ABSPATH') || exit;

use Nucleo\Content\ContentTypes;
use Nucleo\Content\ModelRepository;
use WP_Post_Type;
use WP_Taxonomy;

/** Catalogo delle colonne CSV di un tipo di contenuto, con id stabili (vedi CsvColumn). */
final class CsvColumns
{
    /**
     * Colonne del tipo: base, tassonomie ammesse, campi del modello per gruppo, poi id, url, modified.
     * Vuoto se il tipo non è ammesso.
     *
     * @return list<CsvColumn>
     */
    public static function catalog(string $type): array
    {
        $object = get_post_type_object($type);
        if (!$object instanceof WP_Post_Type || !ContentTypes::allowsType($type)) {
            return [];
        }

        $columns = [
            new CsvColumn('slug', __('Slug', 'nucleo'), 'Content', 'slug'),
            new CsvColumn('title', __('Title', 'nucleo'), 'Content', 'text', true),
            new CsvColumn('status', __('Status', 'nucleo'), 'Content', 'status'),
            new CsvColumn('date', __('Date', 'nucleo'), 'Content', 'postdate'),
            new CsvColumn('excerpt', __('Excerpt', 'nucleo'), 'Content', 'textarea'),
            new CsvColumn('body', __('Content', 'nucleo'), 'Content', 'richtext'),
            new CsvColumn('featuredImage', __('Featured image', 'nucleo'), 'Content', 'image'),
        ];
        if ($object->hierarchical) {
            $columns[] = new CsvColumn('parent', __('Parent', 'nucleo'), 'Content', 'parent');
        }
        $columns[] = new CsvColumn('menuOrder', __('Menu order', 'nucleo'), 'Content', 'integer');

        foreach (get_object_taxonomies($type) as $slug) {
            if (!ContentTypes::allowsTaxonomy($slug)) {
                continue;
            }
            $taxonomy = get_taxonomy($slug);
            if (!$taxonomy instanceof WP_Taxonomy) {
                continue;
            }
            $columns[] = new CsvColumn('tax:' . $slug, $taxonomy->labels->name, 'Taxonomies', 'taxonomy', false, true);
        }

        // Stesso filtro di FieldValues::fieldsFor, ma con il gruppo per titolo o id.
        foreach (ModelRepository::model()['fieldGroups'] as $group) {
            if ($group['location'] !== ['postType' => $type]) {
                continue;
            }
            $title = (string) ($group['title'] ?? '');
            foreach ($group['fields'] ?? [] as $field) {
                if (!is_array($field)) {
                    continue;
                }
                $label = (string) ($field['label'] ?? '');
                $columns[] = new CsvColumn(
                    'field:' . $field['key'],
                    $label !== '' ? $label : (string) $field['key'],
                    $title !== '' ? $title : (string) $group['id'],
                    (string) $field['type'],
                    !empty($field['required']),
                    !empty($field['multiple']),
                    false,
                    $field,
                );
            }
        }

        $columns[] = new CsvColumn('id', __('ID', 'nucleo'), 'Export only', 'integer');
        $columns[] = new CsvColumn('url', __('URL', 'nucleo'), 'Export only', 'url', false, false, true);
        $columns[] = new CsvColumn('modified', __('Modified', 'nucleo'), 'Export only', 'postdate', false, false, true);

        return $columns;
    }

    /** Colonna del catalogo per id, o null. */
    public static function find(string $type, string $id): ?CsvColumn
    {
        foreach (self::catalog($type) as $column) {
            if ($column->id === $id) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Per ogni intestazione l'id della colonna importabile proposta, o null. Vedi match().
     *
     * @param list<string> $headers
     * @return list<?string>
     */
    public static function suggest(string $type, array $headers): array
    {
        return self::match(self::catalog($type), $headers);
    }

    /**
     * Abbinamento puro: intestazione e id/etichetta confrontati con normalize(). Ogni colonna al massimo una volta,
     * alla prima intestazione che la trova. Le colonne exportOnly non si propongono.
     *
     * @param list<CsvColumn> $columns
     * @param list<string> $headers
     * @return list<?string>
     */
    public static function match(array $columns, array $headers): array
    {
        $used = [];
        $matches = [];
        foreach ($headers as $header) {
            $needle = self::normalize($header);
            $found = null;
            if ($needle !== '') {
                foreach ($columns as $index => $column) {
                    if (isset($used[$index]) || $column->exportOnly) {
                        continue;
                    }
                    if (self::normalize($column->id) === $needle || self::normalize($column->label) === $needle) {
                        $used[$index] = true;
                        $found = $column->id;
                        break;
                    }
                }
            }
            $matches[] = $found;
        }

        return $matches;
    }

    /** Minuscole, senza accenti, solo [a-z0-9:]. */
    public static function normalize(string $text): string
    {
        // Lettere accentate come escape \u{…}: le stringhe sorgente restano senza testo italiano (SourceLanguageTest).
        $text = strtr(mb_strtolower($text), [
            "\u{E0}" => 'a', "\u{E1}" => 'a', "\u{E2}" => 'a', "\u{E4}" => 'a', "\u{E3}" => 'a',
            "\u{E8}" => 'e', "\u{E9}" => 'e', "\u{EA}" => 'e', "\u{EB}" => 'e',
            "\u{EC}" => 'i', "\u{ED}" => 'i', "\u{EE}" => 'i', "\u{EF}" => 'i',
            "\u{F2}" => 'o', "\u{F3}" => 'o', "\u{F4}" => 'o', "\u{F6}" => 'o', "\u{F5}" => 'o',
            "\u{F9}" => 'u', "\u{FA}" => 'u', "\u{FB}" => 'u', "\u{FC}" => 'u',
            "\u{E7}" => 'c', "\u{F1}" => 'n',
        ]);

        return preg_replace('/[^a-z0-9:]/', '', $text) ?? '';
    }
}
