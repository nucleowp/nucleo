<?php

declare(strict_types=1);

namespace Nucleo\Blocks;

defined('ABSPATH') || exit;

use Nucleo\Schema\ValidationError;

/**
 * Controlli di un blocco che dipendono dagli antenati, non solo dal genitore diretto (manifest parents).
 * DocumentValidator li chiama con la catena dalla radice al genitore (ADR-017: pezzi di un blocco composto).
 */
interface AncestorValidator
{
    /**
     * @param array<string,mixed> $node nodo normalizzato, con i figli
     * @param list<array{type:string,id:string}> $ancestors dalla radice al genitore diretto
     * @return list<ValidationError>
     */
    public function validateAncestors(array $node, string $path, array $ancestors): array;
}
