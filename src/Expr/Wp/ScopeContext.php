<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp;

defined('ABSPATH') || exit;

/**
 * Dove si trova un'espressione nel documento. Lo costruisce chi valida o compila;
 * ScopeFactory (E1) lo trasforma in Scope. Contratto: docs/contracts/expr-integration.md.
 *
 * place: page, layout, section, card, repeater, form.
 * postType: tipo del contenuto del documento (null per layout e sezioni: qualunque).
 * itemSource: posts, terms, component, repeater (solo dentro un elenco o un ripetitore).
 * itemType: tipo di post (posts), tassonomia (terms), nome del componente o del campo ripetitore.
 * params: nome => tipo del parametro di sezione (text, html, link, image, boolean, number, date).
 * formFields: nome => tipo del campo del modulo (text, email, select, checkbox…).
 * vars: nomi delle variabili restituite dopo la verifica del codice.
 * client: la condizione si valuta anche nel browser (solo form e var).
 * collectionCard: scheda di nc/collection (anche una riga di ripetitore al suo interno): la radice collection dà search.
 */
final class ScopeContext
{
    /**
     * @param array<string,string> $params
     * @param array<string,string> $formFields
     * @param list<string>         $vars
     */
    public function __construct(
        public readonly string $place = 'page',
        public readonly ?string $postType = null,
        public readonly ?string $itemSource = null,
        public readonly ?string $itemType = null,
        public readonly array $params = [],
        public readonly array $formFields = [],
        public readonly array $vars = [],
        public readonly bool $client = false,
        public readonly bool $collectionCard = false,
    ) {
    }

    /** Dentro una scheda (query, collection, repeater) le radici del visitatore non esistono. */
    public function inCard(): bool
    {
        return $this->place === 'card' || $this->place === 'repeater';
    }
}
