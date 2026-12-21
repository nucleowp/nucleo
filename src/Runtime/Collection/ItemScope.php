<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Expr\Wp\ScopeContext;

/**
 * Dove si valutano le espressioni degli elenchi. Lo usano i renderer di nc/query, nc/collection e nc/repeater
 * e, per i figli della scheda o della riga, chi valida e compila il documento.
 */
final class ItemScope
{
    /**
     * where e orderBy di nc/query e nc/collection: item del tipo elencato; user resta (solo user.id, lo impone ExprWhere).
     * Non è place card: nella scheda user e query non esistono.
     */
    public static function where(string $postType, ?string $docPostType = null): ScopeContext
    {
        return new ScopeContext('page', $docPostType, 'posts', $postType);
    }

    /**
     * Contesto dei figli di un elenco: la scheda di nc/query e nc/collection, la riga di nc/repeater.
     * null per gli altri tipi: i figli restano nel contesto del padre.
     * Un ripetitore dentro una riga legge il sottoripetitore ("a.b"); dentro una scheda di post, i campi di quel tipo.
     *
     * @param array<string,mixed> $settings
     */
    public static function children(string $type, array $settings, ScopeContext $parent): ?ScopeContext
    {
        $text = static fn (string $key, string $default = ''): string => is_string($settings[$key] ?? null) && $settings[$key] !== '' ? $settings[$key] : $default;

        if ($type === 'nc/query') {
            return new ScopeContext('card', $parent->postType, 'posts', $text('postType', 'post'));
        }
        if ($type === 'nc/collection') {
            $source = in_array($settings['source'] ?? null, ['posts', 'terms', 'component'], true) ? (string) $settings['source'] : 'posts';
            $itemType = match ($source) {
                'terms' => $text('taxonomy'),
                'component' => $text('component'),
                default => $text('postType'),
            };

            return new ScopeContext('card', $parent->postType, $source, $itemType === '' ? null : $itemType, collectionCard: true);
        }
        if ($type === 'nc/repeater') {
            $field = $text('field');
            $postType = $parent->itemSource === 'posts' ? $parent->itemType : $parent->postType;
            if ($parent->itemSource === 'repeater' && $parent->itemType !== null && $field !== '') {
                $field = $parent->itemType . '.' . $field;
            }

            return new ScopeContext('repeater', $postType, 'repeater', $field === '' ? null : $field, collectionCard: $parent->collectionCard);
        }

        return null;
    }
}
