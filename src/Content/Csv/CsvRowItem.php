<?php

declare(strict_types=1);

namespace Nucleo\Content\Csv;

defined('ABSPATH') || exit;

/**
 * Una riga CSV → un elemento per ContentWriter::upsert, con l'elemento esistente trovato per chiave.
 * Un'istanza per blocco: ricorda gli slug già usati nel blocco.
 */
final class CsvRowItem
{
    /** Colonne di base scritte con la stessa chiave dell'elemento (id e slug hanno un trattamento proprio). */
    private const BASE = ['title', 'status', 'date', 'excerpt', 'body', 'featuredImage', 'parent', 'menuOrder'];

    /**
     * Slug già prodotti da questa istanza, come chiavi.
     *
     * @var array<string,true>
     */
    private array $usedSlugs = [];

    /** @param array<int,CsvColumn> $mapped indice della colonna CSV → colonna del catalogo */
    public function __construct(
        private readonly string $type,
        private readonly array $mapped,
        private readonly CsvImportRules $rules,
        private readonly CsvCellOptions $cells,
    ) {
    }

    /**
     * existing: ID dell'elemento trovato per chiave, o null. newTerms: tassonomia → [slug => nome] da creare.
     * urls: URL http(s) delle celle immagine/file, che nell'elemento restano come stringhe.
     * errors: index = indice della colonna CSV, null se riguarda la riga.
     *
     * @param list<string> $row
     * @return array{item:array<string,mixed>, existing:?int, newTerms:array<string,array<string,string>>, urls:list<string>, errors:list<array{index:?int,code:string,message:string}>}
     */
    public function build(array $row): array
    {
        $item = ['type' => $this->type];
        $errors = [];
        $urls = [];
        $newTerms = [];

        // Celle ripulite, per indice di colonna mappata.
        $values = [];
        foreach ($this->mapped as $index => $column) {
            $values[$index] = trim($row[$index] ?? '');
        }

        // Elemento esistente, cercato con la chiave di confronto.
        $existing = null;
        $keyIndex = $this->indexOf($this->rules->key);
        if ($keyIndex !== null && $values[$keyIndex] !== '') {
            $existing = $this->findExisting($keyIndex, $values[$keyIndex], $errors);
        }

        foreach ($this->mapped as $index => $column) {
            $id = $column->id;
            $cell = $values[$index];
            if (!self::isPlaced($id)) {
                continue;
            }

            if ($cell === '') {
                if ($this->rules->empty === 'ignore') {
                    continue;
                }
                $value = CsvCells::clearValue($column);
                if ($value === null) {
                    continue;
                }
                if ($id === 'featuredImage' || $id === 'parent') {
                    $value = null;
                }
                $this->place($item, $id, $value);
                continue;
            }

            $error = null;
            $value = CsvCells::import($column, $cell, $this->cells, $error);
            if ($error !== null) {
                $errors[] = $this->error($index, $error['code'], $error['message']);
                continue;
            }
            if (str_starts_with($id, 'tax:')) {
                // Con un errore sulla colonna non scrive i termini: la colonna resta invariata.
                $before = count($errors);
                $value = $this->resolveTerms($id, is_array($value) ? $value : [], $index, $newTerms, $errors);
                if (count($errors) > $before) {
                    continue;
                }
            }
            $this->place($item, $id, $value);
            if ($id === 'featuredImage' || in_array($column->fieldType, ['image', 'file'], true)) {
                $this->collectUrls($value, $urls);
            }
        }

        // Slug: quello dell'elemento esistente, altrimenti quello della cella o generato dal titolo.
        $slugIndex = $this->indexOf('slug');
        $slugCell = $slugIndex === null ? '' : $values[$slugIndex];
        $slug = '';
        if ($existing !== null) {
            $slug = (string) get_post_field('post_name', $existing);
            $item['slug'] = $slug;
            if ($slugCell !== '' && sanitize_title($slugCell) !== $slug) {
                $errors[] = $this->error($slugIndex, 'slug_rename', __('The slug of an existing item cannot be changed.', 'nucleo'));
            }
        } elseif ($slugCell !== '') {
            $slug = $slugCell;
            $item['slug'] = $slug;
            // Senza elemento esistente, uno slug già usato farebbe sovrascrivere l'altro elemento da upsert.
            if ($this->slugExists(sanitize_title($slugCell))) {
                $errors[] = $this->error($slugIndex, 'slug_taken', __('Another item of this type already uses this slug.', 'nucleo'));
            }
        } else {
            $titleIndex = $this->indexOf('title');
            $base = sanitize_title($titleIndex === null ? '' : $values[$titleIndex]);
            if ($base === '') {
                $errors[] = $this->error($titleIndex, 'missing_slug', __('Missing slug: the title does not produce one.', 'nucleo'));
            } else {
                $slug = $this->uniqueSlug($base);
                $item['slug'] = $slug;
            }
        }
        if ($slug !== '') {
            $this->usedSlugs[$slug] = true;
        }

        if ($existing === null && !isset($item['status'])) {
            $item['status'] = $this->rules->newStatus;
        }

        return [
            'item' => $item,
            'existing' => $existing,
            'newTerms' => $newTerms,
            'urls' => array_values($urls),
            'errors' => $errors,
        ];
    }

    /** Indice della colonna mappata con questo id di catalogo, o null. */
    private function indexOf(string $id): ?int
    {
        foreach ($this->mapped as $index => $column) {
            if ($column->id === $id) {
                return $index;
            }
        }

        return null;
    }

    /** Vero per le colonne che finiscono nell'elemento. */
    private static function isPlaced(string $id): bool
    {
        return in_array($id, self::BASE, true) || str_starts_with($id, 'tax:') || str_starts_with($id, 'field:');
    }

    /**
     * tax:<t> → terms[t], field:<k> → fields[k], altrimenti la chiave stessa.
     *
     * @param array<string,mixed> $item
     * @param-out array<string,mixed> $item
     */
    private function place(array &$item, string $id, mixed $value): void
    {
        if (str_starts_with($id, 'tax:')) {
            $item['terms'][substr($id, 4)] = $value;
        } elseif (str_starts_with($id, 'field:')) {
            $item['fields'][substr($id, 6)] = $value;
        } else {
            $item[$id] = $value;
        }
    }

    /**
     * Elemento esistente per la chiave di confronto, o null. Errori: id non trovato, chiave di campo ambigua.
     *
     * @param list<array{index:?int,code:string,message:string}> $errors
     */
    private function findExisting(int $index, string $cell, array &$errors): ?int
    {
        $column = $this->mapped[$index];
        if ($this->rules->key === 'id') {
            $error = null;
            $id = CsvCells::import($column, $cell, $this->cells, $error);
            if ($error !== null) {
                $errors[] = $this->error($index, $error['code'], $error['message']);

                return null;
            }
            $post = get_post((int) $id);
            if (!$post instanceof \WP_Post || $post->post_type !== $this->type) {
                $errors[] = $this->error($index, 'not_found', __('No item of this type has this ID.', 'nucleo'));

                return null;
            }

            return (int) $post->ID;
        }

        $query = ['post_type' => $this->type, 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => 2];
        if ($this->rules->key === 'slug') {
            $query['name'] = $cell;
        } else {
            $query['meta_query'] = [['key' => substr($this->rules->key, 6), 'value' => $cell]];
        }
        $ids = get_posts($query);
        if (count($ids) > 1) {
            $errors[] = $this->error(null, 'ambiguous', __('More than one item matches this key.', 'nucleo'));

            return null;
        }

        return isset($ids[0]) ? (int) $ids[0] : null;
    }

    /**
     * Pezzi di una colonna tax:<t> → slug dei termini. Termine non trovato: creato se createTerms e l'utente può farlo.
     *
     * @param array<mixed> $pieces
     * @param array<string,array<string,string>> $newTerms
     * @param list<array{index:?int,code:string,message:string}> $errors
     * @return list<string>
     */
    private function resolveTerms(string $id, array $pieces, int $index, array &$newTerms, array &$errors): array
    {
        $taxonomy = substr($id, 4);
        $object = get_taxonomy($taxonomy);
        $slugs = [];
        foreach ($pieces as $piece) {
            if (!is_string($piece)) {
                continue;
            }
            $term = get_term_by('slug', $piece, $taxonomy) ?: get_term_by('name', $piece, $taxonomy);
            if ($term instanceof \WP_Term) {
                $slugs[] = $term->slug;
                continue;
            }

            $slug = sanitize_title($piece);
            if (!$this->rules->createTerms || $object === false || $slug === '') {
                /* translators: %s: term name. */
                $errors[] = $this->error($index, 'term_not_found', sprintf(__('Term not found: %s.', 'nucleo'), $piece));
            } elseif (!current_user_can($object->cap->edit_terms)) {
                $errors[] = $this->error($index, 'forbidden', __('You are not allowed to create terms in this taxonomy.', 'nucleo'));
            } else {
                $newTerms[$taxonomy][$slug] = $piece;
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    /**
     * Valori URL di una colonna immagine/file (anche dentro una lista) → urls, senza duplicati.
     *
     * @param list<string> $urls
     * @param-out list<string> $urls
     */
    private function collectUrls(mixed $value, array &$urls): void
    {
        $pieces = is_array($value) ? $value : [$value];
        foreach ($pieces as $piece) {
            if (is_string($piece) && CsvCells::isUrl($piece) && !in_array($piece, $urls, true)) {
                $urls[] = $piece;
            }
        }
    }

    /** Slug base, base-2, base-3… non usato né in questo blocco né tra gli elementi del tipo. */
    private function uniqueSlug(string $base): string
    {
        $slug = $base;
        for ($n = 2; isset($this->usedSlugs[$slug]) || $this->slugExists($slug); $n++) {
            $slug = $base . '-' . $n;
        }

        return $slug;
    }

    /** Vero se uno slug è già di un elemento del tipo, anche nel cestino. */
    private function slugExists(string $slug): bool
    {
        // WordPress aggiunge "__trashed" al post_name degli elementi nel cestino
        $names = [$slug, $slug . '__trashed'];
        $ids = get_posts(['post_name__in' => $names, 'post_type' => $this->type, 'post_status' => ['any', 'trash'], 'fields' => 'ids', 'numberposts' => 1]);

        return $ids !== [];
    }

    /** @return array{index:?int,code:string,message:string} */
    private function error(?int $index, string $code, string $message): array
    {
        return ['index' => $index, 'code' => $code, 'message' => $message];
    }
}
