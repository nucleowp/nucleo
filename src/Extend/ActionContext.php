<?php

declare(strict_types=1);

namespace Nucleo\Extend;

defined('ABSPATH') || exit;

/** Contesto di un'azione: modulo, documento, post della pagina, IP del visitatore e utente collegato (0 se anonimo). */
final class ActionContext
{
    public function __construct(
        public readonly string $formId,
        public readonly int $documentId,
        public readonly int $contextPostId,
        public readonly string $ip,
        public readonly int $userId = 0,
    ) {
    }
}
