<?php

declare(strict_types=1);

namespace Nucleo\Forms;

use Nucleo\Content\FieldValues;
use Nucleo\Runtime\Collection\CollectionQuery;
use Nucleo\Runtime\Collection\ExprWhere;
use Nucleo\Runtime\Collection\WhereEnv;

defined('ABSPATH') || exit;

/**
 * Opzioni di select, radio e checkboxes prese dai post (fields[].optionsFrom), risolte una volta per richiesta.
 * Spec: {postType, where?: {expr}, orderBy, order, value, label, limit}.
 */
final class OptionsSource
{
    private const POST_TYPE_RE = '/^[a-z0-9_-]{1,20}$/D';
    private const ORDER_BY = ['title', 'date', 'menu_order'];
    private const ORDER = ['asc', 'desc'];
    private const VALUES = ['id', 'slug'];
    private const LABELS = ['title'];
    private const DEFAULT_LIMIT = 100;
    private const MAX_LIMIT = 200;

    /** @var array<string,list<array{value:string,label:string}>> risultati della richiesta, per md5 della spec */
    private static array $cache = [];

    /**
     * Spec validata con i default compilati; null se una chiave non è valida.
     * @return array{postType:string,where?:array{expr:string},orderBy:string,order:string,value:string,label:string,limit:int}|null
     */
    public static function normalize(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $postType = $raw['postType'] ?? null;
        if (!is_string($postType) || preg_match(self::POST_TYPE_RE, $postType) !== 1) {
            return null;
        }
        $spec = ['postType' => $postType];
        if (isset($raw['where'])) {
            $source = ExprWhere::source($raw['where']);
            if ($source === null) {
                return null;
            }
            $spec['where'] = ['expr' => $source];
        }

        $orderBy = $raw['orderBy'] ?? 'title';
        if (!is_string($orderBy) || !in_array($orderBy, self::ORDER_BY, true)) {
            return null;
        }
        $order = $raw['order'] ?? ($orderBy === 'date' ? 'desc' : 'asc');
        if (!is_string($order) || !in_array($order, self::ORDER, true)) {
            return null;
        }
        $value = $raw['value'] ?? 'id';
        if (!is_string($value) || !in_array($value, self::VALUES, true)) {
            return null;
        }
        $label = $raw['label'] ?? 'title';
        if (!is_string($label) || !in_array($label, self::LABELS, true)) {
            return null;
        }
        $limit = $raw['limit'] ?? self::DEFAULT_LIMIT;
        if (!is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT) {
            return null;
        }

        return [
            ...$spec,
            'orderBy' => $orderBy,
            'order' => $order,
            'value' => $value,
            'label' => $label,
            'limit' => $limit,
        ];
    }

    /**
     * Opzioni dei post pubblicati del tipo indicato. Tipo non ammesso o where senza risultato: nessuna opzione.
     * @param array<string,mixed> $spec risultato di normalize()
     * @return list<array{value:string,label:string}>
     */
    public static function resolve(array $spec): array
    {
        $key = md5((string) wp_json_encode($spec));
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        $options = [];
        $postType = (string) $spec['postType'];
        if (CollectionQuery::postTypeAllowed($postType)) {
            $args = [
                'post_type' => $postType,
                'post_status' => 'publish',
                'posts_per_page' => (int) $spec['limit'],
                'orderby' => (string) $spec['orderBy'],
                'order' => strtoupper((string) $spec['order']),
                'no_found_rows' => true,
                'ignore_sticky_posts' => true,
                // Un post protetto da password non entra nell'elenco delle scelte.
                'has_password' => false,
            ];
            $fragment = [];
            $valid = true;
            if (isset($spec['where']['expr'])) {
                $fragment = ExprWhere::args((string) $spec['where']['expr'], self::fieldIndex($postType), WhereEnv::fromWordPress());
                $valid = $fragment !== null;
            }
            if ($valid) {
                foreach (get_posts(ExprWhere::merge($args, $fragment ?? [])) as $post) {
                    if (is_int($post)) {
                        continue;
                    }
                    $options[] = [
                        'value' => $spec['value'] === 'slug' ? (string) $post->post_name : (string) $post->ID,
                        'label' => (string) $post->post_title,
                    ];
                }
            }
        }
        self::$cache[$key] = $options;

        return $options;
    }

    /**
     * Campi del modello per chiave, come in nc/query.
     * @return array<string,array<string,mixed>>
     */
    private static function fieldIndex(string $postType): array
    {
        $index = [];
        foreach (FieldValues::fieldsFor(['postType' => $postType]) as $field) {
            if (is_string($field['key'] ?? null)) {
                $index[$field['key']] = $field;
            }
        }

        return $index;
    }
}
