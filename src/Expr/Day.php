<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/**
 * Data senza ora (tipo Date): mezzanotte nel fuso del sito. Il DataReader la restituisce per i campi Date,
 * il valutatore per today. Un confronto con almeno un lato Day vale per giorno; tra due DateTimeImmutable
 * al secondo, anche a mezzanotte.
 */
final class Day extends \DateTimeImmutable
{
}
