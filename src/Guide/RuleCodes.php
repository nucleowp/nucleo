<?php

declare(strict_types=1);

namespace Nucleo\Guide;

defined('ABSPATH') || exit;

/**
 * Collega segnalazioni ed errori alle regole della guida a fasi (docs/16-guida-a-fasi.md).
 * Le risposte espongono il codice nel campo "guide": "rule" resta l'id della regola di qualità.
 */
final class RuleCodes
{
    /** Id della regola di qualità → codice della guida. */
    private const QUALITY = [
        'style.token.literal' => 'R1.2',
        'content.section.missing' => 'R1.5',
        'content.link.path' => 'R2.3',
        'content.link.missing' => 'R2.3',
        'content.button.inert' => 'R4.5',
        'form.action.consequential' => 'R4.4',
        'perf.expr.cost' => 'R3.7',
    ];

    /** Codice stabile di un errore (validazione, import, ability) → codice della guida. */
    private const ERRORS = [
        'card_missing' => 'R3.3',
        'card_block_not_allowed' => 'R3.3',
        'component_code' => 'R4.3',
        // Errori del linguaggio di espressioni (docs/contracts/expr.md, «Errori», e expr-integration.md).
        'expr_syntax' => 'R3.7',
        'expr_too_long' => 'R3.7',
        'expr_too_deep' => 'R3.7',
        'expr_too_costly' => 'R3.7',
        'expr_unknown_root' => 'R3.7',
        'expr_root_unavailable' => 'R3.7',
        'expr_unknown_field' => 'R3.7',
        'expr_unknown_function' => 'R3.7',
        'expr_unknown_filter' => 'R3.7',
        'expr_arity' => 'R3.7',
        'expr_type' => 'R3.7',
        'expr_hops' => 'R3.7',
        'expr_filter_arg' => 'R3.7',
        'expr_mixed_form' => 'R3.7',
        'expr_where_unsupported' => 'R3.7',
        'expr_form_mixed' => 'R3.7',
        'expr_client_unsupported' => 'R3.7',
    ];

    public static function forQuality(string $rule): ?string
    {
        return self::QUALITY[$rule] ?? null;
    }

    public static function forError(string $code): ?string
    {
        return self::ERRORS[$code] ?? null;
    }
}
