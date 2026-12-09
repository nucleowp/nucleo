<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/**
 * Un campo raggiungibile da un'espressione. hop: seguirlo legge un altro contenuto (relazione), e conta in Limits::MAX_HOPS.
 * cost: letture stimate per valutarlo (1 = meta già in cache, di più per una query).
 */
final class FieldInfo
{
    public function __construct(
        public readonly Type $type,
        public readonly bool $hop = false,
        public readonly int $cost = 1,
    ) {
    }
}
