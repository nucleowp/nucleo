<?php

declare(strict_types=1);

namespace Nucleo\Compiler;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;
use Nucleo\Expr\Wp\Destination;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Expr\Wp\ScopeContext;
use Nucleo\Runtime\Collection\ItemScope;

/**
 * Forme vecchie compilate come expr (ADR-012, docs/contracts/expr-integration.md, decisione 1).
 * Prima del rendering il compilatore riscrive nel nodo ogni forma che LegacyTranslator traduce e che passa il controllo
 * con lo scope del punto: bind → {expr, fallback}, visibility.when → {expr}, settings.where → {expr},
 * orderby/then → orderBy. Una forma che non si traduce (gap, o invalid con lo scope del punto) resta com'è e segue il
 * percorso vecchio (docs/contracts/expr-legacy-gap.md). Il documento salvato non cambia.
 */
final class LegacyLift
{
    /** Riscrive le forme vecchie traducibili del nodo; il resto del nodo non cambia. */
    public static function node(Node $node, ScopeContext $scope): Node
    {
        $bind = $node->bind;
        foreach ($bind as $path => $spec) {
            if (!is_string($path) || !is_array($spec) || array_key_exists('expr', $spec)) {
                continue;
            }
            $expr = self::translate('bind', $spec, $scope, Destination::for($path));
            if ($expr !== null) {
                $bind[$path] = ['expr' => $expr] + (is_string($spec['fallback'] ?? null) ? ['fallback' => $spec['fallback']] : []);
            }
        }

        $visibility = $node->visibility;
        $when = $visibility['when'] ?? null;
        if (is_array($when) && $when !== [] && !array_key_exists('expr', $when)) {
            $expr = self::translate('when', $when, $scope, Destination::for('visibility.when'));
            if ($expr !== null) {
                $visibility['when'] = ['expr' => $expr];
            }
        }

        $settings = in_array($node->type, ['nc/query', 'nc/collection'], true) ? self::list($node->type, $node->settings, $scope) : $node->settings;

        if ($bind === $node->bind && $visibility === $node->visibility && $settings === $node->settings) {
            return $node;
        }

        return new Node(
            id: $node->id,
            type: $node->type,
            content: $node->content,
            settings: $settings,
            style: $node->style,
            visibility: $visibility,
            bind: $bind,
            children: $node->children,
            ref: $node->ref,
            behaviors: $node->behaviors,
        );
    }

    /**
     * Condizione {is: filled} di un bind vecchio, tradotta: serve all'immagine che si toglie quando il suo src è vuoto.
     *
     * @param array<string,mixed> $condition
     */
    public static function condition(array $condition, ScopeContext $scope): ?string
    {
        return self::translate('when', [$condition], $scope, Destination::for('visibility.when'));
    }

    /**
     * where e orderby/then di nc/query e nc/collection (solo source posts), con lo scope di ItemScope::where.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private static function list(string $type, array $settings, ScopeContext $scope): array
    {
        if (($settings['source'] ?? 'posts') !== 'posts') {
            return $settings;
        }
        $postType = is_string($settings['postType'] ?? null) && $settings['postType'] !== '' ? $settings['postType'] : 'post';
        $itemScope = ItemScope::where($postType, $scope->postType);

        $where = $settings['where'] ?? null;
        if (is_array($where) && $where !== [] && !array_key_exists('expr', $where)) {
            $expr = self::translate('where', $where, $itemScope, Destination::for('where'));
            if ($expr !== null) {
                $settings['where'] = ['expr' => $expr];
            }
        }

        // orderby "date" e then "" sono i default del Normalizer: restano, come vuole ExprOrder.
        $orderby = is_string($settings['orderby'] ?? null) ? $settings['orderby'] : 'date';
        $then = is_string($settings['then'] ?? null) ? $settings['then'] : '';
        if (array_key_exists('orderBy', $settings) || ($orderby === 'date' && $then === '')) {
            return $settings;
        }
        $entries = [];
        // Verso di default come i renderer: nc/query ordina title e menu_order crescenti, il resto decrescente.
        $order = in_array($settings['order'] ?? null, ['asc', 'desc'], true)
            ? $settings['order']
            : ($type === 'nc/query' && in_array($orderby, ['title', 'menu_order'], true) ? 'asc' : 'desc');
        foreach ([[$orderby, $order], [$then, $settings['thenOrder'] ?? 'asc']] as [$key, $dir]) {
            if ($key === '') {
                continue;
            }
            $expr = self::translate('orderBy', $key, $itemScope, Destination::for('orderBy'));
            if ($expr === null) {
                return $settings;
            }
            $entries[] = ['expr' => $expr, 'dir' => $dir === 'asc' ? 'asc' : 'desc'];
        }
        $settings['orderBy'] = $entries;
        $settings['orderby'] = 'date';
        $settings['then'] = '';

        return $settings;
    }

    /** Espressione tradotta e controllata con lo scope del punto; null se resta sul percorso vecchio. */
    private static function translate(string $kind, mixed $legacy, ScopeContext $scope, Destination $dest): ?string
    {
        try {
            $translated = Expr::service()->translate($kind, $legacy, $scope);
            $expr = $translated['expr'];
            if ($translated['kind'] !== 'ok' || !is_string($expr) || $expr === '') {
                return null;
            }

            return Expr::service()->check($expr, $scope, $dest, '') === [] ? $expr : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
