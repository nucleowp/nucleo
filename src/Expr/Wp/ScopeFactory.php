<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp;

defined('ABSPATH') || exit;

use Nucleo\Content\ModelRepository;
use Nucleo\Expr\EntitySchema;
use Nucleo\Expr\FieldInfo;
use Nucleo\Expr\Library;
use Nucleo\Expr\Scope;
use Nucleo\Expr\Type;
use Nucleo\Expr\TypeKind;
use Nucleo\Expr\Wp\Schema\CollectionsSchema;
use Nucleo\Expr\Wp\Schema\ExternalSchema;
use Nucleo\Expr\Wp\Schema\FieldMap;
use Nucleo\Expr\Wp\Schema\LazySchema;
use Nucleo\Expr\Wp\Schema\PageMetaSchema;
use Nucleo\Expr\Wp\Schema\RootScope;
use Nucleo\Runtime\Collection\CollectionQuery;

/**
 * Da ScopeContext a Scope, con gli EntitySchema ricavati dal modello dei contenuti (fieldGroups).
 * Gli schemi sono pigri: un campo relation costruisce lo schema del tipo collegato solo quando lo si legge.
 */
final class ScopeFactory
{
    /** @var list<array<string,mixed>> */
    private readonly array $groups;

    /** @var list<array<string,mixed>> */
    private readonly array $taxonomies;

    private readonly \Closure $postTypeExists;

    private readonly \Closure $exposedMeta;

    private readonly \Closure $externalNames;

    /** @var \Closure(?string): list<string> */
    private readonly \Closure $publicTaxonomies;

    /** @var \Closure(?string): list<string> */
    private readonly \Closure $taxonomyTypes;

    /** @var array<string,EntitySchema> */
    private array $cache = [];

    /**
     * @param array<string,mixed>                              $model          modello come ModelRepository::model()
     * @param callable(string): bool                           $postTypeExists tipo di post registrato e ammesso in refs()
     * @param (callable(string, string): list<string>)|null    $exposedMeta    chiavi meta esposte in lettura (objectType, subtype); null = nessuna
     * @param (callable(string, string): list<string>)|null    $externalNames  nomi registrati dalla fonte esterna (source, postType); null = nessuno
     * @param (callable(?string): list<string>)|null           $publicTaxonomies tassonomie pubbliche del tipo registrate in WordPress (null = di ogni tipo); null = nessuna
     * @param (callable(?string): list<string>)|null           $taxonomyTypes  tipi di contenuto ammessi che usano la tassonomia (null = di ogni tassonomia); null = nessuno
     */
    public function __construct(
        array $model,
        callable $postTypeExists,
        ?callable $exposedMeta = null,
        ?callable $externalNames = null,
        ?callable $publicTaxonomies = null,
        ?callable $taxonomyTypes = null,
    ) {
        $this->groups = self::entries($model['fieldGroups'] ?? []);
        $this->taxonomies = self::entries($model['taxonomies'] ?? []);
        $this->postTypeExists = \Closure::fromCallable($postTypeExists);
        $this->exposedMeta = \Closure::fromCallable($exposedMeta ?? static fn (string $objectType, string $subtype): array => []);
        $this->externalNames = \Closure::fromCallable($externalNames ?? static fn (string $source, string $postType): array => []);
        $this->publicTaxonomies = \Closure::fromCallable($publicTaxonomies ?? static fn (?string $postType): array => []);
        $this->taxonomyTypes = \Closure::fromCallable($taxonomyTypes ?? static fn (?string $taxonomy): array => []);
    }

    /** Istanza sul modello pubblicato e sui tipi di WordPress (CollectionQuery::postTypeAllowed, meta e fonti esterne). */
    public static function fromWordPress(): self
    {
        return new self(
            ModelRepository::model(),
            static fn (string $postType): bool => CollectionQuery::postTypeAllowed($postType),
            static fn (string $objectType, string $subtype): array => self::wpExposedMeta($objectType, $subtype),
            static fn (string $source, string $postType): array => self::wpExternalNames($source, $postType),
            static fn (?string $postType): array => self::wpPublicTaxonomies($postType),
            static fn (?string $taxonomy): array => self::wpTaxonomyTypes($taxonomy),
        );
    }

    public function make(ScopeContext $context): Scope
    {
        $roots = [
            // Fuori dalle schede post è il contenuto della pagina: legge anche le meta non registrate, come il bind vecchio.
            'post' => Type::of(TypeKind::Ref, $context->inCard() ? $this->postSchema($context->postType) : new PageMetaSchema($this->postSchema($context->postType))),
            'term' => Type::of(TypeKind::Term, $this->termSchema(null)),
            'author' => Type::of(TypeKind::User, $this->userSchema(false)),
            'site' => Type::of(TypeKind::Row, $this->siteSchema()),
            'acf' => Type::of(TypeKind::Row, new ExternalSchema()),
            'metabox' => Type::of(TypeKind::Row, new ExternalSchema()),
            'jetengine' => Type::of(TypeKind::Row, new ExternalSchema()),
        ];
        if (class_exists('WooCommerce')) {
            $roots['woo'] = Type::of(TypeKind::Row, $this->wooSchema());
        }
        if (!$context->inCard()) {
            $roots['user'] = Type::of(TypeKind::User, $this->userSchema(true));
            $roots['query'] = Type::of(TypeKind::Row, $this->querySchema());
            $roots['collection'] = Type::of(TypeKind::Row, new CollectionsSchema());
        } elseif ($context->collectionCard) {
            // Nella scheda collection è la nc/collection che la disegna, non quella di un prefisso.
            $roots['collection'] = Type::of(TypeKind::Row, new FieldMap(['search' => $this->plain(TypeKind::Text)]));
        }
        if ($context->itemSource !== null) {
            $roots['item'] = $this->itemType($context);
        }
        if ($context->place === 'section') {
            $fields = [];
            foreach ($context->params as $name => $type) {
                $fields[$name] = new FieldInfo(Type::of(self::paramKind($type)));
            }
            $roots['param'] = Type::of(TypeKind::Row, new FieldMap($fields));
        }
        if ($context->place === 'form') {
            $fields = [];
            foreach ($context->formFields as $name => $type) {
                $fields[$name] = match ($type) {
                    'number' => new FieldInfo(Type::of(TypeKind::Number)),
                    'checkboxes' => new FieldInfo(Type::list(Type::of(TypeKind::Text))),
                    default => new FieldInfo(Type::of(TypeKind::Text)),
                };
            }
            $roots['form'] = Type::of(TypeKind::Row, new FieldMap($fields));
        }
        if ($context->vars !== []) {
            $fields = [];
            foreach ($context->vars as $name) {
                $fields[$name] = $this->plain(TypeKind::Text);
            }
            $roots['var'] = Type::of(TypeKind::Row, new FieldMap($fields));
        }
        if ($context->client) {
            $roots = array_intersect_key($roots, ['form' => true]);
        }

        return new RootScope($roots, fn (string $postType): ?EntitySchema => $this->postTypeOrNull($postType));
    }

    /** Campi di un contenuto del tipo; null = qualunque tipo (unione dei campi del modello). */
    public function postSchema(?string $postType): EntitySchema
    {
        return $this->cached('post:' . ($postType ?? '*'), function () use ($postType): EntitySchema {
            $model = $this->fieldsOf('postType', $postType);

            $taxonomies = [];
            foreach ($this->taxonomySlugs($postType) as $slug) {
                $taxonomies[$slug] = new FieldInfo(Type::list(Type::of(TypeKind::Term, $this->termSchema($slug))));
            }

            $fields = [
                'id' => $this->plain(TypeKind::Number),
                'title' => $this->plain(TypeKind::Text),
                'date' => $this->plain(TypeKind::DateTime),
                'modified' => $this->plain(TypeKind::DateTime),
                'excerpt' => new FieldInfo(Type::of(TypeKind::Text), false, 2),
                'content' => new FieldInfo(Type::of(TypeKind::Html), false, 2),
                'url' => $this->plain(TypeKind::Url),
                'slug' => $this->plain(TypeKind::Text),
                'type' => $this->plain(TypeKind::Text),
                'menu_order' => $this->plain(TypeKind::Number),
                'image' => new FieldInfo(Type::of(TypeKind::Image, $this->mediaSchema(false))),
                'author' => new FieldInfo(Type::of(TypeKind::User, $this->userSchema(false))),
                'parent' => new FieldInfo(Type::of(TypeKind::Ref, new LazySchema(fn (): EntitySchema => $this->postSchema(null))), true),
                'tax' => new FieldInfo(Type::of(TypeKind::Row, new FieldMap($taxonomies))),
                'field' => new FieldInfo(Type::of(TypeKind::Row, new FieldMap($model))),
                'acf' => new FieldInfo(Type::of(TypeKind::Row, $this->externalFields('acf', $postType))),
                'metabox' => new FieldInfo(Type::of(TypeKind::Row, $this->externalFields('metabox', $postType))),
                'jetengine' => new FieldInfo(Type::of(TypeKind::Row, $this->externalFields('jetengine', $postType))),
            ];
            // Senza tipo (layout, sezioni) valgono le meta esposte di ogni tipo pubblico: '*'.
            foreach ($this->exposedMetaKeys('post', $postType ?? '*') as $key) {
                $fields['meta:' . $key] = $this->plain(TypeKind::Any);
            }
            foreach ($model as $key => $info) {
                if (!in_array($key, Library::POST_RESERVED, true)) {
                    $fields[$key] = $info;
                }
            }
            foreach ($model as $key => $info) {
                $fields['field.' . $key] = $info;
            }
            foreach ($taxonomies as $slug => $info) {
                $fields['tax.' . $slug] = $info;
            }

            return new FieldMap($fields);
        });
    }

    /** Campi di un termine della tassonomia; null = qualunque tassonomia. */
    public function termSchema(?string $taxonomy): EntitySchema
    {
        return $this->cached('term:' . ($taxonomy ?? '*'), function () use ($taxonomy): EntitySchema {
            $fields = [
                'id' => $this->plain(TypeKind::Number),
                'name' => $this->plain(TypeKind::Text),
                'slug' => $this->plain(TypeKind::Text),
                'description' => $this->plain(TypeKind::Text),
                'url' => $this->plain(TypeKind::Url),
                'count' => $this->plain(TypeKind::Number),
                'taxonomy' => $this->plain(TypeKind::Text),
            ];
            // counts.<tipo>: contenuti di un solo tipo collegati al termine (count li somma tutti).
            $counts = [];
            foreach ($this->countTypes($taxonomy) as $type) {
                $counts[$type] = $this->plain(TypeKind::Number);
                $fields['counts.' . $type] = $counts[$type];
            }
            $fields['counts'] = new FieldInfo(Type::of(TypeKind::Row, new FieldMap($counts)));
            foreach ($this->fieldsOf('taxonomy', $taxonomy) as $key => $info) {
                $fields[$key] ??= $info;
            }

            return new FieldMap($fields);
        });
    }

    /**
     * $self: l'utente collegato (tutti i campi); altrimenti un autore (solo i campi pubblici).
     * Nomi, ruoli e meta esposte: solo per l'utente collegato, tranne le meta esposte a entrambi.
     */
    public function userSchema(bool $self): EntitySchema
    {
        return $this->cached('user:' . ($self ? 'self' : 'author'), function () use ($self): EntitySchema {
            $fields = ['id' => $this->plain(TypeKind::Number), 'name' => $this->plain(TypeKind::Text)];
            if ($self) {
                $fields['email'] = $this->plain(TypeKind::Text);
                $fields['role'] = $this->plain(TypeKind::Text);
                $fields['first_name'] = $this->plain(TypeKind::Text);
                $fields['last_name'] = $this->plain(TypeKind::Text);
                $fields['roles'] = new FieldInfo(Type::list(Type::of(TypeKind::Text)));
            }
            $fields['bio'] = $this->plain(TypeKind::Text);
            $fields['slug'] = $this->plain(TypeKind::Text);
            $fields['avatar'] = $this->plain(TypeKind::Url);
            $fields['url'] = $this->plain(TypeKind::Url);
            foreach ($this->exposedMetaKeys('user', '') as $key) {
                $fields['meta:' . $key] = $this->plain(TypeKind::Any);
            }

            return new FieldMap($fields);
        });
    }

    public function mediaSchema(bool $file): EntitySchema
    {
        return $this->cached('media:' . ($file ? 'file' : 'image'), function () use ($file): EntitySchema {
            $fields = ['id' => $this->plain(TypeKind::Number), 'url' => $this->plain(TypeKind::Url)];
            if ($file) {
                $fields['title'] = $this->plain(TypeKind::Text);
                $fields['name'] = $this->plain(TypeKind::Text);
                $fields['size'] = $this->plain(TypeKind::Text);
                $fields['ext'] = $this->plain(TypeKind::Text);
            } else {
                $fields['alt'] = $this->plain(TypeKind::Text);
                $fields['title'] = $this->plain(TypeKind::Text);
                $fields['width'] = $this->plain(TypeKind::Number);
                $fields['height'] = $this->plain(TypeKind::Number);
            }

            return new FieldMap($fields);
        });
    }

    public function siteSchema(): EntitySchema
    {
        return $this->cached('site', fn (): EntitySchema => new FieldMap([
            'name' => $this->plain(TypeKind::Text),
            'description' => $this->plain(TypeKind::Text),
            'url' => $this->plain(TypeKind::Url),
            'login_url' => $this->plain(TypeKind::Url),
            'logout_url' => $this->plain(TypeKind::Url),
            'register_url' => $this->plain(TypeKind::Url),
            'lost_password_url' => $this->plain(TypeKind::Url),
        ]));
    }

    /** Radice woo: solo prodotti (WooCommerce attivo). */
    public function wooSchema(): EntitySchema
    {
        return $this->cached('woo', fn (): EntitySchema => new FieldMap([
            'price' => $this->plain(TypeKind::Text),
            'regular_price' => $this->plain(TypeKind::Text),
            'sale_price' => $this->plain(TypeKind::Text),
            'sku' => $this->plain(TypeKind::Text),
            'stock_status' => $this->plain(TypeKind::Text),
            'rating' => $this->plain(TypeKind::Number),
        ]));
    }

    /** Radice query: non esiste nelle schede. */
    public function querySchema(): EntitySchema
    {
        return $this->cached('query', fn (): EntitySchema => new FieldMap([
            'search' => $this->plain(TypeKind::Text),
            'found' => $this->plain(TypeKind::Number),
            'page' => $this->plain(TypeKind::Number),
        ]));
    }

    /**
     * Nomi dei campi che la fonte esterna ($source: acf, metabox, jetengine…) registra per il tipo di contenuto,
     * stessi criteri di BindFields. Un nome fuori elenco non si legge (null).
     */
    public function externalFields(string $source, ?string $postType): EntitySchema
    {
        return $this->cached('ext:' . $source . ':' . ($postType ?? '*'), function () use ($source, $postType): EntitySchema {
            $fields = [];
            if ($postType !== null) {
                foreach ($this->externalNames($source, $postType) as $name) {
                    $fields[$name] = new FieldInfo(Type::of(TypeKind::Any));
                }
            }

            return new FieldMap($fields);
        });
    }

    private function itemType(ScopeContext $context): Type
    {
        return match ($context->itemSource) {
            // Fuori dalle schede item è il filtro dell'elenco (where): una meta non registrata vale come oggi
            // {field: "meta:<chiave>", is: "current_user"}, che diventa una meta_query e non stampa il valore.
            'posts' => Type::of(TypeKind::Ref, $context->inCard() ? $this->postSchema($context->itemType) : new PageMetaSchema($this->postSchema($context->itemType))),
            'terms' => Type::of(TypeKind::Term, $this->termSchema($context->itemType)),
            'repeater' => $this->repeaterRow($context),
            default => Type::of(TypeKind::Row, new ExternalSchema()),
        };
    }

    /** Riga di un ripetitore: i suoi sottocampi più index; un ripetitore non trovato è una fonte esterna. */
    private function repeaterRow(ScopeContext $context): Type
    {
        $def = $context->itemType === null ? null : $this->repeaterDef($context->itemType, $context->postType);
        if ($def === null) {
            return Type::of(TypeKind::Row, new ExternalSchema());
        }
        $fields = $this->fieldMap(self::entries($def['fields'] ?? []));
        $fields['index'] = $this->plain(TypeKind::Number);

        return Type::of(TypeKind::Row, new FieldMap($fields));
    }

    /**
     * Definizione del ripetitore 'a' o 'a.b' (nidificato) tra i campi del tipo; null se non è un ripetitore.
     *
     * @return array<string,mixed>|null
     */
    private function repeaterDef(string $path, ?string $postType): ?array
    {
        $defs = $this->rawFields('postType', $postType);
        $found = null;
        foreach (explode('.', $path) as $part) {
            $found = null;
            foreach ($defs as $def) {
                if (($def['key'] ?? null) === $part) {
                    $found = $def;
                    break;
                }
            }
            if ($found === null || ($found['type'] ?? null) !== 'repeater') {
                return null;
            }
            $defs = self::entries($found['fields'] ?? []);
        }

        return $found;
    }

    /** @return array<string,FieldInfo> */
    private function fieldsOf(string $locationKey, ?string $value): array
    {
        return $this->fieldMap($this->rawFields($locationKey, $value));
    }

    /**
     * Definizioni dei campi dei gruppi la cui location ha $locationKey (= $value, o qualunque valore se null).
     *
     * @return list<array<string,mixed>>
     */
    private function rawFields(string $locationKey, ?string $value): array
    {
        $defs = [];
        foreach ($this->groups as $group) {
            $location = $group['location'] ?? null;
            if (!is_array($location) || !isset($location[$locationKey])) {
                continue;
            }
            if ($value !== null && $location[$locationKey] !== $value) {
                continue;
            }
            array_push($defs, ...self::entries($group['fields'] ?? []));
        }

        return $defs;
    }

    /**
     * Stessa chiave con tipo diverso in gruppi diversi diventa any.
     *
     * @param list<array<string,mixed>> $defs
     * @return array<string,FieldInfo>
     */
    private function fieldMap(array $defs): array
    {
        $fields = [];
        $types = [];
        foreach ($defs as $def) {
            $key = $def['key'] ?? null;
            if (!is_string($key) || $key === '') {
                continue;
            }
            $type = (string) ($def['type'] ?? 'text');
            if (!isset($types[$key])) {
                $types[$key] = $type;
                $fields[$key] = $this->fieldInfo($def);
            } elseif ($types[$key] !== $type) {
                $fields[$key] = new FieldInfo(Type::of(TypeKind::Any));
            }
        }

        return $fields;
    }

    /** @param array<string,mixed> $def */
    private function fieldInfo(array $def): FieldInfo
    {
        return match ($def['type'] ?? 'text') {
            'relation' => $this->relation($def),
            'repeater' => new FieldInfo(Type::list(Type::of(TypeKind::Row, new FieldMap($this->fieldMap(self::entries($def['fields'] ?? [])))))),
            'select' => new FieldInfo(empty($def['multiple'])
                ? Type::of(TypeKind::Option)
                : Type::list(Type::of(TypeKind::Option))),
            'image' => new FieldInfo(Type::of(TypeKind::Image, $this->mediaSchema(false))),
            'file' => new FieldInfo(Type::of(TypeKind::File, $this->mediaSchema(true))),
            'number' => $this->plain(TypeKind::Number),
            'boolean' => $this->plain(TypeKind::Boolean),
            'date' => $this->plain(TypeKind::Date),
            'datetime' => $this->plain(TypeKind::DateTime),
            'url' => $this->plain(TypeKind::Url),
            'richtext' => $this->plain(TypeKind::Html),
            default => $this->plain(TypeKind::Text),
        };
    }

    /** @param array<string,mixed> $def */
    private function relation(array $def): FieldInfo
    {
        $targets = array_values(array_filter(
            is_array($def['postTypes'] ?? null) ? $def['postTypes'] : [],
            'is_string',
        ));
        $target = count($targets) === 1 ? $targets[0] : null;

        return new FieldInfo(
            Type::list(Type::of(TypeKind::Ref, new LazySchema(fn (): EntitySchema => $this->postSchema($target)))),
            true,
        );
    }

    /** @return list<string> */
    private function taxonomySlugs(?string $postType): array
    {
        $slugs = [];
        foreach ($this->taxonomies as $taxonomy) {
            $slug = $taxonomy['slug'] ?? null;
            if (!is_string($slug) || $slug === '') {
                continue;
            }
            if ($postType !== null && !in_array($postType, (array) ($taxonomy['postTypes'] ?? []), true)) {
                continue;
            }
            $slugs[] = $slug;
        }
        // Le tassonomie registrate solo in WordPress (category, post_tag, quelle dei plugin) valgono come quelle del modello.
        foreach (($this->publicTaxonomies)($postType) as $slug) {
            if (is_string($slug) && $slug !== '' && !in_array($slug, $slugs, true)) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    /**
     * Tipi di contenuto che usano la tassonomia: quelli del modello e quelli registrati in WordPress.
     * Senza tassonomia, i tipi di ogni tassonomia.
     *
     * @return list<string>
     */
    private function countTypes(?string $taxonomy): array
    {
        $types = [];
        foreach ($this->taxonomies as $entry) {
            if ($taxonomy === null || ($entry['slug'] ?? null) === $taxonomy) {
                $types = [...$types, ...array_filter((array) ($entry['postTypes'] ?? []), 'is_string')];
            }
        }
        $types = [...$types, ...($this->taxonomyTypes)($taxonomy)];
        $out = [];
        foreach ($types as $type) {
            if ($type !== '' && !in_array($type, $out, true) && ($this->postTypeExists)($type)) {
                $out[] = $type;
            }
        }

        return $out;
    }

    /**
     * Tipi di contenuto ammessi che usano la tassonomia; senza tassonomia, quelli di ogni tassonomia pubblica.
     *
     * @return list<string>
     */
    private static function wpTaxonomyTypes(?string $taxonomy): array
    {
        $taxonomies = $taxonomy !== null ? [get_taxonomy($taxonomy)] : array_values(get_taxonomies(['public' => true], 'objects'));
        $types = [];
        foreach ($taxonomies as $object) {
            if (!$object instanceof \WP_Taxonomy) {
                continue;
            }
            foreach ($object->object_type as $type) {
                if (is_string($type) && !in_array($type, $types, true) && CollectionQuery::postTypeAllowed($type)) {
                    $types[] = $type;
                }
            }
        }

        return $types;
    }

    /**
     * Tassonomie pubbliche del tipo di contenuto; senza tipo, quelle dei tipi pubblici.
     *
     * @return list<string>
     */
    private static function wpPublicTaxonomies(?string $postType): array
    {
        $types = $postType !== null ? [$postType] : array_values(get_post_types(['public' => true]));
        $slugs = [];
        foreach ($types as $type) {
            foreach (get_object_taxonomies((string) $type, 'objects') as $slug => $taxonomy) {
                if ($taxonomy instanceof \WP_Taxonomy && $taxonomy->public && !in_array((string) $slug, $slugs, true)) {
                    $slugs[] = (string) $slug;
                }
            }
        }

        return $slugs;
    }

    /**
     * Nomi registrati dalla fonte per il tipo, dal callable del costruttore (WordPress in fromWordPress).
     *
     * @return list<string>
     */
    private function externalNames(string $source, string $postType): array
    {
        return ($this->externalNames)($source, $postType);
    }

    /**
     * Chiavi meta esposte in lettura, dal callable del costruttore (WordPress in fromWordPress).
     *
     * @return list<string>
     */
    private function exposedMetaKeys(string $objectType, string $subtype): array
    {
        return ($this->exposedMeta)($objectType, $subtype);
    }

    /**
     * Chiavi meta registrate per il tipo, con show_in_rest e non protette.
     *
     * @return list<string>
     */
    private static function wpExposedMeta(string $objectType, string $subtype): array
    {
        $subtypes = $subtype === '*' ? ['', ...array_values(get_post_types(['public' => true]))] : [$subtype];
        $keys = [];
        foreach ($subtypes as $type) {
            foreach (get_registered_meta_keys($objectType, (string) $type) as $key => $args) {
                if (is_array($args) && !empty($args['show_in_rest']) && !is_protected_meta((string) $key, $objectType) && !in_array((string) $key, $keys, true)) {
                    $keys[] = (string) $key;
                }
            }
        }

        return $keys;
    }

    /**
     * Nomi registrati dalla fonte per il tipo. Stesse fonti di BindFields::execute: acf e metabox dalle loro API,
     * le altre (e le aggiunte di qualunque fonte) dal filtro nucleo/bind_fields.
     *
     * @return list<string>
     */
    private static function wpExternalNames(string $source, string $postType): array
    {
        $names = [];
        if ($source === 'acf' && function_exists('acf_get_field_groups') && function_exists('acf_get_fields')) {
            foreach (acf_get_field_groups(['post_type' => $postType]) as $group) {
                foreach (acf_get_fields($group) ?: [] as $field) {
                    if (is_array($field) && is_string($field['name'] ?? null) && $field['name'] !== '') {
                        $names[] = $field['name'];
                    }
                }
            }
        }
        if ($source === 'metabox' && function_exists('rwmb_get_object_fields')) {
            foreach (rwmb_get_object_fields($postType) as $id => $field) {
                if (is_array($field) && (string) ($field['id'] ?? $id) !== '') {
                    $names[] = (string) ($field['id'] ?? $id);
                }
            }
        }
        $filtered = apply_filters('nucleo/bind_fields', [], $postType);
        foreach (is_array($filtered) ? $filtered : [] as $field) {
            if (is_array($field) && ($field['source'] ?? null) === $source && is_string($field['key'] ?? null) && $field['key'] !== '') {
                $names[] = $field['key'];
            }
        }

        return array_values(array_unique($names));
    }

    private function postTypeOrNull(string $postType): ?EntitySchema
    {
        return ($this->postTypeExists)($postType) ? $this->postSchema($postType) : null;
    }

    private function plain(TypeKind $kind): FieldInfo
    {
        return new FieldInfo(Type::of($kind));
    }

    private function cached(string $key, \Closure $build): EntitySchema
    {
        return $this->cache[$key] ??= $build();
    }

    /** @return list<array<string,mixed>> */
    private static function entries(mixed $list): array
    {
        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    private static function paramKind(string $type): TypeKind
    {
        return match ($type) {
            'html' => TypeKind::Html,
            'link', 'image' => TypeKind::Url,
            'boolean' => TypeKind::Boolean,
            'number' => TypeKind::Number,
            'date' => TypeKind::Date,
            default => TypeKind::Text,
        };
    }
}
