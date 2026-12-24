<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

/** Nc/collection della richiesta per settings.prefix: radice collection.<prefix> nelle espressioni. Il primo prefisso vince. */
final class CollectionIndex
{
    /** Stessa regola del prefisso di CollectionConfig. */
    public const PREFIX_RE = '/\A[a-z]{1,8}\z/';

    /** @var array<string,array{doc:int,data:array<string,mixed>}> */
    private static array $slots = [];

    /** @var array<string,list<array{doc:int,data:array<string,mixed>}>> Per id del nodo: le parti (ADR-017) lo cercano così. */
    private static array $nodes = [];

    /** @param array<int,array{block:string,data:array<string,mixed>}> $slots */
    public static function add(int $doc, array $slots): void
    {
        foreach ($slots as $slot) {
            if ($slot['block'] !== 'nc/collection') {
                continue;
            }
            $node = $slot['data']['node'] ?? null;
            if (is_string($node) && $node !== '') {
                self::$nodes[$node][] = ['doc' => $doc, 'data' => $slot['data']];
            }
            $config = $slot['data']['config'] ?? null;
            $prefix = is_array($config) ? ($config['prefix'] ?? null) : null;
            if (!is_string($prefix) || preg_match(self::PREFIX_RE, $prefix) !== 1 || isset(self::$slots[$prefix])) {
                continue;
            }
            self::$slots[$prefix] = ['doc' => $doc, 'data' => $slot['data']];
        }
    }

    /** Pagina della collection con quel prefisso, con lo stato della richiesta; null se non c'è o non è valida. */
    public static function page(string $prefix): ?CollectionPage
    {
        $entry = self::$slots[$prefix] ?? null;
        if ($entry === null) {
            return null;
        }
        $resolved = CollectionSlot::resolve($entry['data'], $entry['doc']);

        return $resolved['page'] ?? null;
    }

    /**
     * Pagina corrente delle collection della richiesta, dalla seconda in poi, per nome del parametro nell'URL.
     * Vuoto con un filtro o un ordinamento attivo (la pagina 2 filtrata non è la pagina 2 della lista) e oltre l'ultima pagina.
     * @return array<string,int>
     */
    public static function pageParams(): array
    {
        $params = [];
        foreach (self::$slots as $prefix => $entry) {
            $raw = $entry['data']['config'] ?? null;
            $config = is_array($raw) ? CollectionConfig::fromArray($raw) : null;
            if ($config === null) {
                continue;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- parametri pubblici della lista, in sola lettura, sanificati da pickParams.
            $state = CollectionState::fromRequest($config, CollectionState::pickParams($config, $_GET));
            if (!$state->isEmpty() || $state->sort !== null) {
                return [];
            }
            if ($state->page >= 2 && $state->page <= (self::page($prefix)->pages ?? 0)) {
                $params[$config->param('page')] = $state->page;
            }
        }
        ksort($params);

        return $params;
    }

    /**
     * Nomi vecchi (filters[].urlAliases) di un parametro condiviso (filters[].urlParam) nelle collection della richiesta.
     * @return list<string>
     */
    public static function aliasesOf(string $urlParam): array
    {
        $aliases = [];
        foreach (self::$slots as $entry) {
            $filters = $entry['data']['config']['filters'] ?? null;
            foreach (is_array($filters) ? $filters : [] as $filter) {
                if (!is_array($filter) || ($filter['urlParam'] ?? null) !== $urlParam || !is_array($filter['urlAliases'] ?? null)) {
                    continue;
                }
                foreach ($filter['urlAliases'] as $alias) {
                    if (is_string($alias) && !in_array($alias, $aliases, true)) {
                        $aliases[] = $alias;
                    }
                }
            }
        }

        return $aliases;
    }

    /**
     * Parametri dei filtri e della pagina delle collection che la ricerca $target comanda, anche in sezioni non mostrate.
     * Restano fuori la ricerca stessa e l'ordinamento.
     * @return list<string>
     */
    public static function filterParamsOf(string $target): array
    {
        $names = [];
        foreach (self::$slots as $entry) {
            $raw = $entry['data']['config'] ?? null;
            $config = is_array($raw) ? CollectionConfig::fromArray($raw) : null;
            if ($config === null) {
                continue;
            }
            $driven = false;
            $own = [$config->param('page')];
            foreach ($config->filters as $filter) {
                $name = $config->filterName($filter);
                if ($name === $target) {
                    $driven = $filter['type'] === 'search';
                    continue;
                }
                $own = $filter['ui'] === 'range'
                    ? [...$own, $config->param($filter['key'] . '_min'), $config->param($filter['key'] . '_max')]
                    : [...$own, $name, ...$filter['urlAliases']];
            }
            if ($driven) {
                $names = [...$names, ...$own];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Nc/collection con quell'id di nodo: quello del documento richiesto, altrimenti il primo; null se non c'è.
     * @return array{doc:int,data:array<string,mixed>}|null
     */
    public static function entry(int $doc, string $node): ?array
    {
        $entries = self::$nodes[$node] ?? [];
        foreach ($entries as $entry) {
            if ($entry['doc'] === $doc) {
                return $entry;
            }
        }

        return $entries[0] ?? null;
    }

    public static function reset(): void
    {
        self::$slots = [];
        self::$nodes = [];
    }
}
