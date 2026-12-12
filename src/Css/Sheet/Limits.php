<?php

declare(strict_types=1);

namespace Nucleo\Css\Sheet;

defined('ABSPATH') || exit;

/** Confini del foglio del sito: nomi dei file, pesi, profondità. Gli stessi valori li usa la CLI (cli/src/site-styles.js). */
final class Limits
{
    /** Nome del file senza ".css": styles/<nome>.css. */
    public const NAME = '/^[a-z0-9][a-z0-9-]{0,40}\z/';
    public const MAX_FILES = 20;
    /** Byte del sorgente per file. */
    public const MAX_FILE_BYTES = 102400;
    /** Byte del sorgente di tutti i file insieme. */
    public const MAX_TOTAL_BYTES = 262144;
    /** Blocchi { } annidati, at-rule comprese. */
    public const MAX_DEPTH = 8;
    /** Classi in settings.className: da 1 a 8 nomi separati da uno spazio. */
    public const CLASS_NAME = '/^[a-z][a-z0-9-]{0,40}( [a-z][a-z0-9-]{0,40}){0,7}\z/';
    /** Prefisso stampato nell'HTML davanti a ogni nome di settings.className. */
    public const CLASS_PREFIX = 'u-';
    /** Budget di qualità del foglio compilato, in byte (filtro nucleo/quality/site_css_budget). */
    public const BUDGET = 40960;
}
