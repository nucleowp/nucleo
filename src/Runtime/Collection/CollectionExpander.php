<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

/**
 * Albero del preset della collection (ADR-017): cornici con apertura e chiusura, foglie statiche o pezzi (CollectionPart).
 * Nodo: ['html'=>string] statico; ['part'=>array] pezzo; ['open','close','children','skipEmpty'] cornice.
 * La cornice con skipEmpty non si stampa quando i figli non danno html (aree vuote della barra degli strumenti).
 */
final class CollectionExpander
{
    /**
     * @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    public static function tree(CollectionConfig $config, array $data): array
    {
        if ($config->toolbar === null) {
            return [
                ...self::area('filters', $config, $data),
                self::frame('<div class="nc-collection__bar">', '</div>', [
                    ...self::area('count', $config, $data),
                    ...self::area('sort', $config, $data),
                    ...self::area('views', $config, $data),
                ]),
            ];
        }

        return [
            self::frame('<div class="nc-collection__toolbar">', '</div>', [
                self::frame('<div class="nc-collection__start">', '</div>', self::areas($config->toolbar['start'], $config, $data), true),
                self::frame('<div class="nc-collection__end">', '</div>', self::areas($config->toolbar['end'], $config, $data), true),
            ], true),
            self::frame('<div class="nc-collection__below">', '</div>', self::areas($config->toolbar['below'], $config, $data), true),
        ];
    }

    /**
     * Disegna l'albero: $part rende ogni pezzo dal suo array.
     * @param list<array<string,mixed>> $tree
     * @param callable(array<string,mixed>): string $part
     */
    public static function render(array $tree, callable $part): string
    {
        $html = '';
        foreach ($tree as $node) {
            if (isset($node['html'])) {
                $html .= $node['html'];
            } elseif (isset($node['part'])) {
                $html .= $part($node['part']);
            } else {
                $inner = self::render($node['children'], $part);
                if ($inner === '' && ($node['skipEmpty'] ?? false) === true) {
                    continue;
                }
                $html .= $node['open'] . $inner . $node['close'];
            }
        }

        return $html;
    }

    /**
     * Pannello dei filtri: solo con filtri. Il bottone per aprirlo esiste solo con il drawer mobile.
     * @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    private static function panel(CollectionConfig $config, array $data): array
    {
        if ($config->filters === []) {
            return [];
        }
        $panelId = 'nc-' . $config->node . '-panel';
        $open = $config->mobileFilters === 'drawer'
            ? '<button type="button" class="nc-collection__open" aria-expanded="false" aria-controls="' . CollectionView::e($panelId) . '" hidden>'
                . CollectionView::e(CollectionView::label($data, 'filters')) . '</button>'
            : '';
        // Maniglia solo nel drawer dal basso; titolo del drawer = etichetta dei filtri se non ne ha una sua.
        $handle = $config->drawerSide === 'bottom' ? '<span class="nc-collection__handle" aria-hidden="true"></span>' : '';
        $drawerTitle = CollectionView::rawLabel($data, 'drawerTitle') !== ''
            ? CollectionView::label($data, 'drawerTitle')
            : CollectionView::label($data, 'filters');
        $closeLabel = CollectionView::e(CollectionView::label($data, 'close'));
        $closeSvg = $config->closeIcon !== '' ? \Nucleo\Blocks\Core\IconRenderer::svg($config->closeIcon) : '';
        $close = $closeSvg !== ''
            ? '<button type="button" class="nc-collection__close" hidden aria-label="' . $closeLabel . '"><span class="nc-collection__close-icon" aria-hidden="true">' . $closeSvg . '</span></button>'
            : '<button type="button" class="nc-collection__close" hidden>' . $closeLabel . '</button>';

        $filters = [];
        foreach ($config->filters as $filter) {
            $filters[] = self::leaf('filter', $filter['key']);
        }

        return [
            ['html' => $open],
            self::frame('<div class="nc-collection__panel" id="' . CollectionView::e($panelId) . '">', '</div>', [
                ['html' => $handle],
                self::frame('<div class="nc-collection__panel-head"><span class="nc-collection__panel-title">' . CollectionView::e($drawerTitle) . '</span>' . $close, '</div>', []),
                ...$filters,
                self::frame('<div class="nc-collection__panel-foot">', '</div>', [...self::resetNodes($data), self::leaf('apply')]),
            ]),
        ];
    }

    /**
     * Il conteggio c'è con il figlio nc/collection-count o quando ci sono filtri da riassumere; display 'none' lo toglie.
     * @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    private static function countNodes(CollectionConfig $config, array $data): array
    {
        $display = $data['countDisplay'] ?? 'visible';
        if ($display === 'none' || !(is_array($data['count'] ?? null) || $config->filters !== [])) {
            return [];
        }
        $part = [
            'part' => 'count',
            'id' => 'count',
            'key' => '',
            'class' => CollectionView::className($data, 'countClass', 'nc-collection-count'),
            'hideZero' => ($data['hideZero'] ?? false) === true,
            'countDisplay' => $display,
        ] + array_intersect_key($data, ['count' => true, 'zero' => true]);

        return [['part' => $part]];
    }

    /**
     * Il reset c'è solo con il testo reset nei dati.
     * @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    private static function resetNodes(array $data): array
    {
        if (!is_string($data['reset'] ?? null)) {
            return [];
        }

        return [['part' => [
            'part' => 'reset',
            'id' => 'reset',
            'key' => '',
            'class' => CollectionView::className($data, 'resetClass', 'nc-collection-reset'),
            'reset' => $data['reset'],
        ]]];
    }

    /**
     * Nodi di un'area della barra: il nome è quello di CollectionPart::TOOLBAR_PARTS; i nomi sconosciuti non danno nodi.
     * @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    private static function area(string $name, CollectionConfig $config, array $data): array
    {
        return match ($name) {
            'filters' => self::panel($config, $data),
            'count' => self::countNodes($config, $data),
            'active' => [self::leaf('active')],
            'reset' => self::resetNodes($data),
            'sort' => [self::leaf('sort')],
            'views' => [self::leaf('views')],
            default => [],
        };
    }

    /**
     * @param list<string> $names
     * @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    private static function areas(array $names, CollectionConfig $config, array $data): array
    {
        $nodes = [];
        foreach ($names as $name) {
            array_push($nodes, ...self::area($name, $config, $data));
        }

        return $nodes;
    }

    /** @return array{part: array<string,mixed>} */
    private static function leaf(string $name, string $key = ''): array
    {
        return ['part' => ['part' => $name, 'id' => $name, 'key' => $key, 'class' => '']];
    }

    /**
     * @param list<array<string,mixed>> $children
     * @return array<string,mixed>
     */
    private static function frame(string $open, string $close, array $children, bool $skipEmpty = false): array
    {
        return ['open' => $open, 'close' => $close, 'children' => $children, 'skipEmpty' => $skipEmpty];
    }
}
