<?php

declare(strict_types=1);

namespace Nucleo\Tokens;

defined('ABSPATH') || exit;

/**
 * Fonte dei @keyframes dichiarati dal sito (tokens motion.keyframes).
 */
interface KeyframeSource
{
    /**
     * Mappa nome → passi (from, to, N%) → dichiarazioni, già validata. Vuota se il gruppo motion è assente.
     *
     * @return array<string, array<string, array<string, string|int|float>>>
     */
    public function siteKeyframes(): array;
}
