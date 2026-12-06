<?php

declare(strict_types=1);

namespace Nucleo\Extend;

defined('ABSPATH') || exit;

/**
 * Azione component che si lascia provare nell'anteprima di un modulo. Facoltativa: senza, l'anteprima valida solo
 * l'input contro inputSchema() e non chiama né permitted() né run().
 */
interface PreviewableAction extends Action
{
    /**
     * Controlla l'input come run(), ma senza scrivere né inviare nulla: mai sessioni, cookie, utenti creati,
     * email o verifica della password reale. Messaggio ed errori per campo tornano al modulo come in un invio vero.
     * @param array<string,mixed> $input
     */
    public function simulate(array $input, ActionContext $context): ActionResult;
}
