<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Forms\FormPieces;

/**
 * nc/form-field, nc/form-step, nc/form-actions: emettono i marcatori del modello del modulo (ADR-017), che FormView
 * sostituisce con campi, passi e pulsanti a ogni richiesta.
 */
final class FormPieceRenderer implements Renderer
{
    /** Nome di campo valido, come in settings.fields del modulo. */
    private const NAME = '/^[a-z][a-z0-9_]{0,31}$/D';

    public function render(Node $node, RenderContext $ctx): string
    {
        $cls = self::extraClasses($node, $ctx);

        return match ($node->type) {
            FormPieces::FIELD => sprintf(FormPieces::FIELD_MARK, self::fieldName($node), $cls),
            FormPieces::STEP => sprintf(FormPieces::STEP_OPEN, self::stepIndex($node), $cls)
                . $ctx->renderChildren($node)
                . FormPieces::STEP_CLOSE,
            FormPieces::ACTIONS => sprintf(FormPieces::ACTIONS_MARK, $cls),
            default => '',
        };
    }

    /** Classi del nodo senza la base nc-<slug>: "" se il nodo non ha stile né className. */
    private static function extraClasses(Node $node, RenderContext $ctx): string
    {
        $slash = strrpos($node->type, '/');
        $base = 'nc-' . ($slash === false ? $node->type : substr($node->type, $slash + 1));
        $classes = preg_split('/\s+/', trim($ctx->classes($node))) ?: [];

        return implode(' ', array_values(array_filter(
            $classes,
            static fn (string $c): bool => $c !== '' && $c !== $base,
        )));
    }

    private static function fieldName(Node $node): string
    {
        $name = $node->settings['name'] ?? null;

        return is_string($name) && preg_match(self::NAME, $name) === 1 ? $name : '';
    }

    private static function stepIndex(Node $node): int
    {
        $step = $node->settings['step'] ?? null;

        return is_int($step) && $step >= 0 ? $step : 0;
    }
}
