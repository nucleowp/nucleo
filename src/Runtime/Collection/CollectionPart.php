<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

/**
 * Pezzi di nc/collection come blocchi figli (ADR-017).
 *
 * Dati di un pezzo (CollectionRenderer li compila, CollectionView::part li disegna):
 * array{
 *   part: 'filter'|'sort'|'active'|'apply'|'views'|'count'|'reset',
 *   id: string,        id del nodo del pezzo
 *   key: string,       chiave del filtro (solo filter, altrimenti '')
 *   class: string,     classi del nodo: per count e reset l'attributo class intero (come countClass/resetClass),
 *                      per gli altri solo le classi aggiunte (stile, className), senza la classe base del blocco
 *   count?: array{text:string,one:string}, zero?: string, hideZero?: bool, countDisplay?: string,   solo count
 *   reset?: string,    testo del link, solo reset
 * }
 *
 * Composizione: nei dati dello slot di nc/collection
 *   layout: list<template>  figli diversi da card, empty e header, compilati con RenderContext::template, nell'ordine;
 *   parts: array<string, dati di un pezzo>  per id del nodo, ogni pezzo a qualunque profondità.
 * Il renderer di un pezzo dentro la collection stampa il segnaposto MARKER con il proprio id; CollectionView lo sostituisce.
 * Un pezzo fuori (settings.target) è lo slot SLOT con {target, part}.
 */
final class CollectionPart
{
    /** Blocco → nome del pezzo. */
    public const TYPES = [
        'nc/collection-filter' => 'filter',
        'nc/collection-sort' => 'sort',
        'nc/collection-active' => 'active',
        'nc/collection-apply' => 'apply',
        'nc/collection-views' => 'views',
        'nc/collection-count' => 'count',
        'nc/collection-reset' => 'reset',
    ];

    /** Pezzi nuovi: un solo figlio diretto di questi tipi fa la collection composta. */
    public const NEW_TYPES = ['nc/collection-filter', 'nc/collection-sort', 'nc/collection-active', 'nc/collection-apply', 'nc/collection-views'];

    /** Figli che restano fuori dalla disposizione in tutti e due i modi. */
    public const FIXED_TYPES = ['nc/collection-card', 'nc/collection-empty', 'nc/collection-header'];

    /** Segnaposto del pezzo nel template compilato; %s è l'id del nodo ([a-z0-9]{1,12}). */
    public const MARKER = '<!--nc-collection-part:%s-->';

    /** Espressione del segnaposto: gruppo 1 l'id. */
    public const MARKER_RE = '/<!--nc-collection-part:([a-z0-9]{1,12})-->/';

    /** Slot del pezzo fuori dalla collection. */
    public const SLOT = 'nc/collection-part';

    /** Impostazioni di sola disposizione: errore in composizione (settings della collection). drawerUi è dei filtri. */
    public const LAYOUT_SETTINGS = ['toolbar', 'drawerSide', 'drawerFilters', 'mobileFilters'];

    /** Default del manifest delle chiavi di disposizione: il salvataggio li scrive, quindi non sono una scelta. */
    public const LAYOUT_DEFAULTS = ['drawerSide' => 'full', 'drawerFilters' => 'same', 'mobileFilters' => 'drawer'];
}
