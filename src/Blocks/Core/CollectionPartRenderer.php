<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\AncestorValidator;
use Nucleo\Blocks\BindAware;
use Nucleo\Blocks\IconSlot;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Runtime\Collection\CollectionPart;
use Nucleo\Schema\ValidationError;

/**
 * Pezzi di nc/collection come blocchi figli (ADR-017). Dentro la collection stampano il segnaposto che
 * CollectionView sostituisce con il pezzo; fuori, con settings.target, sono uno slot che la collection disegna per id.
 */
final class CollectionPartRenderer implements Renderer, AncestorValidator
{
    private const COLLECTION = 'nc/collection';
    private const COUNT = 'nc/collection-count';
    private const RESET = 'nc/collection-reset';
    private const APPLY = 'nc/collection-apply';
    private const FILTER = 'nc/collection-filter';

    /**
     * Dati del pezzo (CollectionPart): classi del nodo, senza la classe base del blocco per gli altri pezzi che count e reset.
     * @return array<string,mixed>
     */
    public static function data(Node $node, RenderContext $ctx): array
    {
        $settings = $node->settings;
        $class = $ctx->classes($node);
        if ($node->type !== self::COUNT && $node->type !== self::RESET) {
            $base = str_replace('/', '-', $node->type);
            $class = implode(' ', array_values(array_filter(
                preg_split('/\s+/', trim($class)) ?: [],
                static fn (string $c): bool => $c !== '' && $c !== $base,
            )));
        }

        $key = $settings['key'] ?? null;
        $data = [
            'part' => CollectionPart::TYPES[$node->type],
            'id' => $node->id,
            'key' => is_string($key) ? $key : '',
            'class' => $class,
        ];
        if ($node->type === self::COUNT) {
            $display = $settings['display'] ?? null;
            $data += self::countTexts($node, $ctx);
            $data['hideZero'] = ($settings['hideZero'] ?? null) === true;
            $data['countDisplay'] = in_array($display, ['visible', 'screen-reader', 'none'], true) ? $display : 'visible';
        }
        if ($node->type === self::RESET) {
            $data['reset'] = self::str($node->content['text'] ?? null, '');
        }
        // Le icone del pezzo (ruolo apply per nc/collection-apply, search per nc/collection-filter) solo se ci sono settings.icons.
        if (isset($settings['icons'])) {
            $role = match ($node->type) {
                self::APPLY => 'apply',
                self::FILTER => 'search',
                default => '',
            };
            if ($role !== '') {
                $data['icons'] = [$role => IconSlot::own($settings, $role)];
            }
        }

        return $data;
    }

    /**
     * Testi di nc/collection-count con i bind applicati: count {text, one} e zero. Un bind che si legge nella richiesta
     * resta in countBinds, per chiave, e CollectionView lo risolve; il testo scritto nel nodo è la sua riserva.
     * @return array{count:array{text:string,one:string},zero:string,countBinds?:array<string,array<string,mixed>>}
     */
    public static function countTexts(Node $node, RenderContext $ctx): array
    {
        // Dal rendering il nodo arriva già applicato (token in content): applicarlo due volte perderebbe i token.
        $applied = preg_match('/__NCB\d+__/', implode(' ', array_filter($node->content, 'is_string'))) === 1;
        $bound = !$applied && $ctx instanceof BindAware ? $ctx->bound($node) : $node;
        $texts = [];
        $binds = [];
        foreach (['text', 'one', 'zero'] as $key) {
            $value = self::str($bound->content[$key] ?? null, '');
            $spec = $bound->bind['content.' . $key] ?? null;
            if (is_array($spec) && preg_match('/__NCB\d+__/', $value) === 1) {
                $value = $applied ? '' : self::str($node->content[$key] ?? null, '');
                $binds[$key] = $spec + ['fallback' => $value];
            }
            $texts[$key] = $value;
        }

        return ['count' => ['text' => $texts['text'], 'one' => $texts['one']], 'zero' => $texts['zero']]
            + ($binds === [] ? [] : ['countBinds' => $binds]);
    }

    public function render(Node $node, RenderContext $ctx): string
    {
        if (!array_key_exists($node->type, CollectionPart::TYPES)) {
            return '';
        }
        $target = self::target($node->settings);
        if ($target !== '') {
            return $ctx->slot(CollectionPart::SLOT, ['target' => $target, 'part' => self::data($node, $ctx)], '');
        }

        return sprintf(CollectionPart::MARKER, $node->id);
    }

    public function validateAncestors(array $node, string $path, array $ancestors): array
    {
        $type = $node['type'] ?? null;
        if (!is_string($type) || !array_key_exists($type, CollectionPart::TYPES)) {
            return [];
        }
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $target = self::target($settings);
        $inside = false;
        foreach ($ancestors as $ancestor) {
            if (($ancestor['type'] ?? null) === self::COLLECTION) {
                $inside = true;
                break;
            }
        }

        if ($inside && $target !== '') {
            return [new ValidationError(
                "$path/settings/target",
                __('a collection part inside its collection takes no target', 'nucleo'),
                $settings['target'],
                [],
                __('remove settings.target: inside the collection the layout places the part', 'nucleo'),
                'part_target_inside',
            )];
        }
        if (!$inside && $target === '') {
            return [new ValidationError(
                $path,
                __('collection part outside its collection', 'nucleo'),
                $type,
                [],
                __('set settings.target to the id of the nc/collection', 'nucleo'),
                'part_outside_collection',
            )];
        }

        return [];
    }

    /** @param array<string,mixed> $settings */
    private static function target(array $settings): string
    {
        $target = $settings['target'] ?? null;

        return is_string($target) ? trim($target) : '';
    }

    private static function str(mixed $value, string $default): string
    {
        return is_string($value) ? $value : $default;
    }
}
