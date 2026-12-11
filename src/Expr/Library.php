<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/**
 * Unica fonte di radici, funzioni e filtri. Il controllo dei tipi usa le firme, il valutatore le implementa.
 * Firme: tipi come stringhe ("text", "number", "boolean", "date|datetime", "any", "list<any>", "list<T>", "T"),
 * "?" in fondo = argomento facoltativo, "literal:" davanti = deve essere un Literal.
 * Semantica completa in docs/contracts/expr.md.
 */
final class Library
{
    public const ROOTS = ['post', 'item', 'param', 'term', 'author', 'user', 'site', 'form', 'acf', 'metabox', 'jetengine', 'woo', 'query', 'var', 'collection'];

    /** Nomi di post che indicano il campo WordPress; un campo del modello con questi nomi si legge con post.field.<nome>. */
    public const POST_RESERVED = ['id', 'title', 'date', 'modified', 'excerpt', 'content', 'url', 'slug', 'type', 'image', 'author', 'parent', 'tax', 'field', 'menu_order'];

    /** @var array<string,array{args:list<string>,returns:string}> */
    public const FUNCTIONS = [
        'count' => ['args' => ['list<any>'], 'returns' => 'number'],
        'sum' => ['args' => ['list<number>'], 'returns' => 'number'],
        'filled' => ['args' => ['any'], 'returns' => 'boolean'],
        'empty' => ['args' => ['any'], 'returns' => 'boolean'],
        'join' => ['args' => ['list<any>', 'literal:text?'], 'returns' => 'text'],
        'first' => ['args' => ['list<T>'], 'returns' => 'T'],
        'matching' => ['args' => ['list<T>', 'text'], 'returns' => 'list<T>'],
        'if' => ['args' => ['any', 'T', 'T?'], 'returns' => 'T'],
        'refs' => ['args' => ['literal:text', 'ref?'], 'returns' => 'list<ref>'],
        'meta' => ['args' => ['any', 'literal:text'], 'returns' => 'any'],
        'param' => ['args' => ['literal:text'], 'returns' => 'text'],
    ];

    /** Il soggetto del filtro è il primo elemento di args. @var array<string,array{args:list<string>,returns:string}> */
    public const FILTERS = [
        'date' => ['args' => ['date|datetime', 'literal:text?'], 'returns' => 'text'],
        'lower' => ['args' => ['text'], 'returns' => 'text'],
        'upper' => ['args' => ['text'], 'returns' => 'text'],
        'capitalize' => ['args' => ['text'], 'returns' => 'text'],
        'map' => ['args' => ['any', 'literal:map'], 'returns' => 'text'],
        'plural' => ['args' => ['number', 'literal:text', 'literal:text', 'literal:text?'], 'returns' => 'text'],
        'slice' => ['args' => ['text', 'literal:int', 'literal:int?'], 'returns' => 'text'],
        'template' => ['args' => ['text', 'literal:text'], 'returns' => 'text'],
        'truncate' => ['args' => ['text', 'literal:number'], 'returns' => 'text'],
        'urlencode' => ['args' => ['text'], 'returns' => 'text'],
        'default' => ['args' => ['any', 'literal:text'], 'returns' => 'text'],
    ];
}
