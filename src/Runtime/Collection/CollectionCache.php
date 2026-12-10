<?php

declare(strict_types=1);

namespace Nucleo\Runtime\Collection;

defined('ABSPATH') || exit;

use Nucleo\Extend\Components;
use Nucleo\Runtime\Viewer;

/** Cache delle pagine di risultati in transient, invalidata da ContentVersion. */
final class CollectionCache
{
    /** 12 ore. */
    private const TTL = 43200;
    /** Sorgente component senza ttl valido nello schema. */
    private const COMPONENT_TTL = 300;

    /** Pagine già calcolate in questa richiesta, per chiave: una collection letta due volte fa una sola query. */
    /** @var array<string,CollectionPage> */
    private static array $memo = [];

    /**
     * @param array<string,mixed> $template
     * @param array{taxonomy: string, term: int}|null $context termine dell'archivio (settings.archive), null senza
     */
    public static function page(int $doc, CollectionConfig $config, CollectionState $state, array $template, ?array $context = null): CollectionPage
    {
        // Clausole o preset di data: il risultato cambia con il giorno, e la voce scade a mezzanotte.
        $today = self::dependsOnToday($config);
        $key = 'nucleo_coll_' . md5((string) wp_json_encode([
            $doc,
            $config->toArray(),
            md5((string) wp_json_encode($template)),
            $state->key(),
            $context,
            // Giorno del sito: "today" nel where e i preset di data cambiano a mezzanotte.
            $today ? current_time('Y-m-d') : null,
            // Il where {expr} che legge "now" cambia ogni minuto: il minuto entra nella chiave.
            $config->whereExpr !== '' && ExprWhere::reads($config->whereExpr)['now'] === true ? current_time('Y-m-d H:i') : null,
            ContentVersion::get(),
            // L'HTML delle schede contiene date ed etichette nella lingua della richiesta.
            determine_locale(),
        ]) . (CollectionQuery::perUser($config) ? '|user:' . get_current_user_id() : ''));

        if (!isset(self::$memo[$key])) {
            self::$memo[$key] = self::load($key, $doc, $config, $state, $template, $context, $today);
        }

        return self::$memo[$key];
    }

    /** Solo per i test: svuota il memo della richiesta. */
    public static function resetMemo(): void
    {
        self::$memo = [];
    }

    /**
     * @param array<string,mixed> $template
     * @param array{taxonomy: string, term: int}|null $context
     */
    private static function load(string $key, int $doc, CollectionConfig $config, CollectionState $state, array $template, ?array $context, bool $today): CollectionPage
    {
        $ttl = self::ttl($config);
        // Ttl 0 o ricerca testuale attiva: nessuna lettura né scrittura della cache.
        if ($ttl === 0 || self::hasText($config, $state)) {
            return CollectionQuery::page($config, $state, $template, $context);
        }

        if ($today) {
            $ttl = min($ttl, self::secondsToMidnight());
        }

        // Anteprima con un punto di vista simulato: niente cache, la voce non deve arrivare ai visitatori veri.
        if (Viewer::simulated()) {
            return CollectionQuery::page($config, $state, $template, $context);
        }

        $cached = get_transient($key);
        if (is_array($cached)) {
            $page = CollectionPage::fromArray($cached);
            if ($page !== null) {
                return $page;
            }
        }

        $page = CollectionQuery::page($config, $state, $template, $context);
        // Solo stati con valori dichiarati: un visitatore non deve poter creare una voce per ogni valore inventato.
        if (self::isBounded($state, $page)) {
            set_transient($key, $page->toArray(), $ttl);
        }

        return $page;
    }

    /** Ogni valore di opzione è tra le opzioni della pagina e nessun estremo di range è impostato. */
    private static function isBounded(CollectionState $state, CollectionPage $page): bool
    {
        foreach ($state->values as $name => $value) {
            if (!array_is_list($value)) {
                return false;
            }
            $known = array_column($page->options[(string) $name] ?? [], 'value');
            if (array_diff($value, $known) !== []) {
                return false;
            }
        }

        return true;
    }

    /** Durata in secondi: schema()['ttl'] della sorgente component se intero >= 0, altrimenti 300; posts 12 ore. */
    private static function ttl(CollectionConfig $config): int
    {
        if ($config->source !== 'component') {
            return self::TTL;
        }
        $source = Components::instance()->dataSource($config->component);
        $ttl = $source?->schema()['ttl'] ?? null;

        return is_int($ttl) && $ttl >= 0 ? $ttl : self::COMPONENT_TTL;
    }

    /** Vero se è attivo un filtro search, o un param con ui text, con un valore. */
    private static function hasText(CollectionConfig $config, CollectionState $state): bool
    {
        foreach (array_keys($state->values) as $key) {
            $filter = $config->filter((string) $key);
            if ($filter !== null && ($filter['type'] === 'search' || $filter['ui'] === 'text')) {
                return true;
            }
        }

        return false;
    }

    /** Vero se il where usa "today" o se un filtro di data ha preset (upcoming, past, month, year). */
    private static function dependsOnToday(CollectionConfig $config): bool
    {
        if (Where::usesToday($config->where)) {
            return true;
        }
        if ($config->whereExpr !== '' && ExprWhere::reads($config->whereExpr)['today'] === true) {
            return true;
        }
        foreach ($config->filters as $filter) {
            if ($filter['type'] === 'date' && $filter['presets'] !== []) {
                return true;
            }
        }

        return false;
    }

    /** Secondi tra ora e la prossima mezzanotte del fuso del sito (almeno 1). */
    private static function secondsToMidnight(): int
    {
        $now = new \DateTimeImmutable('now', wp_timezone());
        $seconds = $now->modify('tomorrow')->getTimestamp() - $now->getTimestamp();

        return max(1, $seconds);
    }
}
