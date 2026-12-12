<?php

declare(strict_types=1);

namespace Nucleo\Blocks;

defined('ABSPATH') || exit;

/** Parsed block.nucleo.json (see schema/block.schema.json). */
final class Manifest
{
    /**
     * @param array<string,array<string,mixed>> $content property name → property schema
     * @param array<string,array<string,mixed>> $settings
     * @param array<string,mixed> $supports keys: style (list<string>), responsive, visibility, bind
     * @param bool|list<string> $children true = any, false = none, list = allowed types
     * @param list<string>|null $parents
     * @param array{style?:string|null,script?:string|null,strategy?:string} $assets paths relative to $dir; strategy eager|visible|interaction|idle
     * @param array<string,mixed> $semantics
     * @param list<string> $deps invalidation keys, templates like "menu:{settings.menu}"
     */
    public function __construct(
        public readonly string $name,
        public readonly int $version,
        public readonly string $title,
        public readonly string $dir,
        public readonly string $category = 'general',
        public readonly string $description = '',
        public readonly string $aiHints = '',
        public readonly array $content = [],
        public readonly array $settings = [],
        public readonly array $supports = [],
        public readonly bool|array $children = false,
        public readonly ?array $parents = null,
        public readonly array $assets = [],
        public readonly array $semantics = [],
        public readonly string $renderer = '',
        public readonly array $deps = [],
        /** @var array<string,string> parti stilizzabili: nome → selettore dentro il nodo (" legend", " input::placeholder") */
        public readonly array $parts = [],
        /**
         * Anatomia (ADR-015): ruolo → selettore dentro il nodo (stessa forma di parts, "{key}" nei modelli "nome:*"),
         * elemento HTML ("a|button" se varia), stati di CustomRules::STATES, script true se l'elemento lo crea view.js.
         * @var array<string,array{selector:string,element:string,states?:list<string>,script?:bool}>
         */
        public readonly array $anatomy = [],
        /** @var list<array<string,mixed>> eventi pubblici di view.js (ADR-016): name, when, detail, cancelable */
        public readonly array $events = [],
        /** @var list<array<string,mixed>> metodi di root.nc<Blocco> (ADR-016): method, args, returns, effect */
        public readonly array $api = [],
        /**
         * Messaggi del blocco (docs/contracts/messages.md): chiave → default, placeholders, where, alias?, legacy?, live?, syntax?
         * @var array<string,array{default:string,placeholders:array<string,string>,where:string,alias?:string,legacy?:string,live?:bool,syntax?:string}>
         */
        public readonly array $messages = [],
        /**
         * Antenati ammessi (ADR-017): il blocco sta a qualunque profondità sotto uno di questi tipi, anche dentro
         * contenitori. null = nessun vincolo. parents resta il vincolo sul genitore diretto.
         * @var list<string>|null
         */
        public readonly ?array $ancestor = null,
        /**
         * Slot icon dei ruoli dell'anatomia (piano 3.4, IconSlot): ruolo → posizioni ammesse (vuote: posto fisso),
         * only (il testo può restare solo ai lettori di schermo), default e preset (impostazioni di oggi che lo slot sostituisce).
         * @var array<string,array{positions:list<string>,only:bool,default:array{name?:string,position?:string,only?:bool},preset:array{name?:string,position?:string,only?:string}}>
         */
        public readonly array $icons = [],
    ) {
    }
}
