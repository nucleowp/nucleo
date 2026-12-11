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

    /** @param array<int,array{block:string,data:array<string,mixed>}> $slots */
    public static function add(int $doc, array $slots): void
    {
        foreach ($slots as $slot) {
            if ($slot['block'] !== 'nc/collection') {
                continue;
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

    public static function reset(): void
    {
        self::$slots = [];
    }
}
