<?php

declare(strict_types=1);

namespace Nucleo\Blocks;

defined('ABSPATH') || exit;

/** Contesto che sa applicare i bind di un nodo: serve a un blocco che legge un figlio senza renderlo (nc/collection). */
interface BindAware
{
    /**
     * Il nodo con i bind applicati, come prima del suo rendering: i valori noti al salvataggio stanno in content e
     * settings; quelli da leggere nella richiesta lasciano un token __NCBn__ e, in bind, la forma per BindSlot::resolve.
     * Solo per un nodo non ancora passato dal rendering: su un nodo già applicato i token si perdono.
     */
    public function bound(Node $node): Node;
}
