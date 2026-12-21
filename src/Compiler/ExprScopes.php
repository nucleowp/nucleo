<?php

declare(strict_types=1);

namespace Nucleo\Compiler;

defined('ABSPATH') || exit;

use Nucleo\Expr\Wp\ScopeContext;
use Nucleo\Runtime\Collection\ItemScope;

/**
 * ScopeContext dei punti di un documento, uguale per validatore, compilatore ed espansione delle sezioni.
 * Il tipo del contenuto resta null (unione dei campi del modello), come FieldCatalog per le forme vecchie.
 */
final class ExprScopes
{
    /**
     * Scope della radice: section (con i parametri dichiarati), layout, oppure page (page e popup).
     *
     * @param array<string,mixed> $doc
     */
    public static function root(array $doc): ScopeContext
    {
        $kind = $doc['kind'] ?? 'page';
        if ($kind === 'section') {
            $params = [];
            foreach (is_array($doc['params'] ?? null) ? $doc['params'] : [] as $name => $decl) {
                if (is_string($name) && is_array($decl) && is_string($decl['type'] ?? null)) {
                    $params[$name] = $decl['type'];
                }
            }

            return new ScopeContext('section', null, null, null, $params);
        }

        return new ScopeContext($kind === 'layout' ? 'layout' : 'page');
    }

    /**
     * Scope dei figli di un nodo: la scheda di nc/query e nc/collection, la riga di nc/repeater (ItemScope::children,
     * con il tipo della scheda e i ripetitori annidati "a.b"), più i parametri della sezione. Gli altri blocchi lasciano
     * lo scope del genitore.
     *
     * @param array<mixed> $settings
     */
    public static function child(string $type, array $settings, ScopeContext $parent): ScopeContext
    {
        /** @var array<string,mixed> $settings */
        $scope = ItemScope::children($type, $settings, $parent);
        if ($scope === null) {
            return $parent;
        }

        return new ScopeContext($scope->place, $scope->postType, $scope->itemSource, $scope->itemType, $parent->params, collectionCard: $scope->collectionCard);
    }

    /** Valore {expr: "..."} di un bind o di una condizione: la stringa, oppure null per la forma vecchia. */
    public static function source(mixed $value): ?string
    {
        return is_array($value) && is_string($value['expr'] ?? null) ? $value['expr'] : null;
    }
}
