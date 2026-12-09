<?php

declare(strict_types=1);

namespace Nucleo\Expr\Legacy;

defined('ABSPATH') || exit;

/**
 * Campo di una forma vecchia ({source, field, via?}) tradotto in espressione.
 * expr: espressione atomica (percorso o chiamata, mai un pipe né un operatore) del valore come lo legge il bind.
 * list: per tax:<tassonomia> la lista grezza (post.tax.x) da usare in filled/empty; altrimenti null.
 * date: null se il campo non è la data del post; '' se il bind vecchio la stampa nel formato del sito (| date);
 * 'Y-m-d' per date.raw (| date:'Y-m-d'). Un format del bind sostituisce sempre questo filtro.
 */
final class FieldRef
{
    public function __construct(
        public readonly string $expr,
        public readonly ?string $list = null,
        public readonly ?string $date = null,
    ) {
    }
}
