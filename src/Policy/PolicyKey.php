<?php

declare(strict_types=1);

namespace Nucleo\Policy;

defined('ABSPATH') || exit;

/** Una chiave del registro delle politiche (docs/contracts/policy.md). Solo interi. */
final class PolicyKey
{
    public const CLASSES = ['security', 'budget', 'preference'];
    public const UNITS = ['count', 'seconds', 'minutes', 'megabytes', 'bytes', 'characters', 'cost'];
    public const NODE_MODES = ['default', 'cap'];

    /**
     * @param 'security'|'budget'|'preference' $class
     * @param ?int $window secondi della finestra di una frequenza, come intero; null se non è una frequenza
     * @param ?string $node 'default' o 'cap' (come partecipa il nodo); null se vale solo il sito
     */
    public function __construct(
        public readonly string $key,
        public readonly int $default,
        public readonly int $min,
        public readonly int $max,
        public readonly string $unit,
        public readonly string $class,
        public readonly string $description,
        public readonly ?int $window = null,
        public readonly ?string $node = null,
        public readonly ?string $nodeSetting = null,
    ) {
    }

    /** Le chiavi di sicurezza sono in sola lettura: valgono sempre il valore di serie. */
    public function readonly(): bool
    {
        return $this->class === 'security';
    }
}
