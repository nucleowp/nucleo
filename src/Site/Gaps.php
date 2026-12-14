<?php

declare(strict_types=1);

namespace Nucleo\Site;

defined('ABSPATH') || exit;

use WP_Error;

/**
 * Lacune segnalate dagli agenti (cosa il design chiede e Nucleo non sa fare), nell'opzione nucleo_gaps.
 * Tipi: limit, bug e pattern. Un pattern è un ripiego riuscito: si conta sul sito e non parte mai verso il team.
 */
final class Gaps
{
    private const OPTION = 'nucleo_gaps';

    private const MAX_GAPS = 200;

    private const MAX_NEED = 2000;

    private const MAX_WORKAROUND = 1000;

    private const MAX_PAGE = 200;

    /** Tentativi di invio prima di rinunciare, e attesa del primo nuovo tentativo, poi raddoppiata fino al massimo. */
    private const MAX_ATTEMPTS = 8;

    private const RETRY_BASE = 3600;

    private const RETRY_MAX = 86400;

    /** Nome di un blocco (nc/section-ref) o area senza blocco (cli, tokens): lettere minuscole, cifre e trattini. */
    private const BLOCK_PATTERN = '/^[a-z][a-z0-9-]*(\/[a-z0-9-]+)?$/D';

    /**
     * Registra una lacuna. Stesso blocco e stesso bisogno (confronto senza maiuscole, spazi ai bordi tolti) aggiungono
     * un'occorrenza e aggiornano ultima data, workaround e tipo. Le più vecchie oltre MAX_GAPS si scartano.
     * @return array{count:int}|WP_Error il numero di occorrenze di questa lacuna
     */
    public static function report(string $need, string $block, string $workaround, string $page, string $kind = 'limit'): array|WP_Error
    {
        $need = trim($need);
        $block = trim($block);
        $workaround = trim($workaround);
        $page = trim($page);
        $kind = self::kind($kind);

        $needLength = mb_strlen($need);
        if ($needLength < 1 || $needLength > self::MAX_NEED) {
            /* translators: 1: maximum length of the need, 2: current length. */
            return new WP_Error('invalid_input', sprintf(__('"need" must be 1 to %1$d characters; it has %2$d.', 'nucleo'), self::MAX_NEED, $needLength));
        }
        if ($block !== '' && preg_match(self::BLOCK_PATTERN, $block) !== 1) {
            return new WP_Error('invalid_input', __('"block" must be a Nucleo block name such as nc/section-ref, or a lowercase area word such as cli.', 'nucleo'));
        }
        if (mb_strlen($workaround) > self::MAX_WORKAROUND) {
            /* translators: %d: maximum length of the workaround. */
            return new WP_Error('invalid_input', sprintf(__('"workaround" must be at most %d characters.', 'nucleo'), self::MAX_WORKAROUND));
        }
        if (mb_strlen($page) > self::MAX_PAGE) {
            /* translators: %d: maximum length of the page. */
            return new WP_Error('invalid_input', sprintf(__('"page" must be at most %d characters.', 'nucleo'), self::MAX_PAGE));
        }

        $today = gmdate('Y-m-d');
        $gaps = self::stored();
        $key = mb_strtolower($need);

        $gap = null;
        foreach ($gaps as $index => $existing) {
            if ($existing['block'] === $block && mb_strtolower($existing['need']) === $key) {
                $gap = $existing;
                unset($gaps[$index]);
                break;
            }
        }

        if ($gap !== null) {
            $gap['count']++;
            $gap['last'] = $today;
            $gap['workaround'] = $workaround;
            $gap['kind'] = $kind;
            // Segnalata di nuovo: il problema c'è ancora con la versione installata.
            $gap['version'] = self::version();
        } else {
            $gap = [
                'need' => $need,
                'block' => $block,
                'workaround' => $workaround,
                'page' => $page,
                'count' => 1,
                'first' => $today,
                'last' => $today,
                'kind' => $kind,
                'sent' => null,
                'issue' => null,
                'attempts' => 0,
                'next' => 0,
                'version' => self::version(),
            ];
        }

        // Ordine per ultimo aggiornamento: in testa la più vecchia, in coda la più recente.
        $gaps[] = $gap;
        $gaps = array_values($gaps);
        if (count($gaps) > self::MAX_GAPS) {
            $gaps = array_slice($gaps, count($gaps) - self::MAX_GAPS);
        }

        update_option(self::OPTION, $gaps, false);

        return ['count' => $gap['count']];
    }

    /**
     * Esito dell'ultimo invio di una lacuna. Su failed conta un tentativo e rimanda il successivo (un'ora, raddoppiando,
     * al massimo un giorno). Su rate_limited rimanda di un'ora senza contare un tentativo: è il limite del server, non un
     * guasto. Su created, merged o duplicate salva l'issue e azzera i tentativi.
     * @param array{status:string,issue:?string,message:string} $sent
     */
    public static function markSent(string $need, string $block, array $sent): void
    {
        $block = trim($block);
        $key = mb_strtolower(trim($need));
        $gaps = self::stored();

        foreach ($gaps as $index => $gap) {
            if ($gap['block'] !== $block || mb_strtolower($gap['need']) !== $key) {
                continue;
            }

            $gap['sent'] = $sent['status'];
            if (in_array($sent['status'], ['failed', 'not_activated'], true)) {
                // L'esponente si ferma a 5: oltre, il ritardo è comunque al massimo e così non si va in overflow.
                $gap['attempts']++;
                $gap['next'] = time() + min(self::RETRY_BASE * 2 ** min($gap['attempts'] - 1, 5), self::RETRY_MAX);
            } elseif ($sent['status'] === 'rate_limited') {
                $gap['next'] = time() + self::RETRY_BASE;
            } elseif (in_array($sent['status'], ['created', 'merged', 'duplicate'], true)) {
                $gap['issue'] = $sent['issue'];
                $gap['attempts'] = 0;
                $gap['next'] = 0;
            }

            $gaps[$index] = $gap;
            update_option(self::OPTION, $gaps, false);

            return;
        }
    }

    /**
     * Lacune da inviare adesso: mai inviate o con invio fallito, senza issue, con meno di MAX_ATTEMPTS tentativi, con
     * il prossimo tentativo passato e segnalate con la versione installata. Le più vecchie prima. Una lacuna di una
     * versione precedente non parte più: può essere già risolta, e l'agente la segnala di nuovo se c'è ancora.
     * @return list<array{need:string,block:string,workaround:string,page:string,count:int,first:string,last:string,kind:string,sent:?string,issue:?string,attempts:int,next:int,version:string}>
     */
    public static function due(int $now, int $limit): array
    {
        $due = [];
        foreach (self::stored() as $gap) {
            if (
                $gap['kind'] !== 'pattern'
                && in_array($gap['sent'], [null, 'failed', 'rate_limited', 'not_activated'], true)
                && $gap['issue'] === null
                && $gap['attempts'] < self::MAX_ATTEMPTS
                && $gap['next'] <= $now
                && $gap['version'] === self::version()
            ) {
                $due[] = $gap;
            }
        }

        return array_slice($due, 0, $limit);
    }

    /**
     * Chiave stabile di una lacuna: blocco e bisogno senza maiuscole, come il confronto di report(). 10 caratteri esadecimali.
     * @param array{need:string,block:string} $gap
     */
    public static function key(array $gap): string
    {
        return substr(md5($gap['block'] . "\n" . mb_strtolower(trim($gap['need']))), 0, 10);
    }

    /**
     * True se la lacuna non è arrivata al team ed è stata segnalata con una versione precedente: non parte più da sola,
     * perché può essere già risolta. Si conferma con confirm() o si scarta con discard(). Un pattern non è mai stale: non parte mai.
     * @param array{kind:string,sent:?string,issue:?string,version:string} $gap
     */
    public static function isStale(array $gap): bool
    {
        return $gap['kind'] !== 'pattern' && $gap['issue'] === null && $gap['version'] !== self::version();
    }

    /**
     * Toglie le lacune con queste chiavi. Restituisce le chiavi tolte.
     * @param list<string> $keys
     * @return list<string>
     */
    public static function discard(array $keys): array
    {
        $kept = [];
        $removed = [];
        foreach (self::stored() as $gap) {
            $key = self::key($gap);
            if (in_array($key, $keys, true)) {
                $removed[] = $key;
            } else {
                $kept[] = $gap;
            }
        }
        if ($removed !== []) {
            update_option(self::OPTION, $kept, false);
        }

        return $removed;
    }

    /**
     * Conferma che le lacune con queste chiavi valgono ancora sulla versione installata: registra la versione e azzera i
     * tentativi, così partono subito. Quelle che hanno già un'issue e i pattern restano come sono. Restituisce le lacune confermate.
     * @param list<string> $keys
     * @return list<array{need:string,block:string,workaround:string,page:string,count:int,first:string,last:string,kind:string,sent:?string,issue:?string,attempts:int,next:int,version:string}>
     */
    public static function confirm(array $keys): array
    {
        $gaps = self::stored();
        $confirmed = [];
        foreach ($gaps as $index => $gap) {
            if ($gap['issue'] !== null || $gap['kind'] === 'pattern' || !in_array(self::key($gap), $keys, true)) {
                continue;
            }
            $gap['version'] = self::version();
            $gap['attempts'] = 0;
            $gap['next'] = 0;
            $gaps[$index] = $gap;
            $confirmed[] = $gap;
        }
        if ($confirmed !== []) {
            update_option(self::OPTION, $gaps, false);
        }

        return $confirmed;
    }

    /**
     * Lacune salvate, dalla più recente.
     * @return list<array{need:string,block:string,workaround:string,page:string,count:int,first:string,last:string,kind:string,sent:?string,issue:?string,attempts:int,next:int,version:string}>
     */
    public static function all(): array
    {
        return array_reverse(self::stored());
    }

    /**
     * Lacune dall'opzione, scartando le voci malformate. Le voci salvate prima dei campi di invio valgono come mai inviate.
     * @return list<array{need:string,block:string,workaround:string,page:string,count:int,first:string,last:string,kind:string,sent:?string,issue:?string,attempts:int,next:int,version:string}>
     */
    private static function stored(): array
    {
        $stored = get_option(self::OPTION, []);
        if (!is_array($stored)) {
            return [];
        }

        $gaps = [];
        foreach ($stored as $gap) {
            if (
                is_array($gap)
                && is_string($gap['need'] ?? null)
                && is_string($gap['block'] ?? null)
                && is_string($gap['workaround'] ?? null)
                && is_string($gap['page'] ?? null)
                && is_int($gap['count'] ?? null)
                && is_string($gap['first'] ?? null)
                && is_string($gap['last'] ?? null)
            ) {
                $gaps[] = [
                    'need' => $gap['need'],
                    'block' => $gap['block'],
                    'workaround' => $gap['workaround'],
                    'page' => $gap['page'],
                    'count' => $gap['count'],
                    'first' => $gap['first'],
                    'last' => $gap['last'],
                    'kind' => self::kind(is_string($gap['kind'] ?? null) ? $gap['kind'] : 'limit'),
                    'sent' => is_string($gap['sent'] ?? null) ? $gap['sent'] : null,
                    'issue' => is_string($gap['issue'] ?? null) ? $gap['issue'] : null,
                    'attempts' => is_int($gap['attempts'] ?? null) ? $gap['attempts'] : 0,
                    'next' => is_int($gap['next'] ?? null) ? $gap['next'] : 0,
                    // Le voci salvate prima di questo campo non hanno versione: valgono come versione precedente.
                    'version' => is_string($gap['version'] ?? null) ? $gap['version'] : '',
                ];
            }
        }

        return $gaps;
    }

    /** Tipo ammesso: bug e pattern restano, ogni altro valore vale limit. */
    private static function kind(string $kind): string
    {
        return in_array($kind, ['bug', 'pattern'], true) ? $kind : 'limit';
    }

    /** Versione di Nucleo installata, registrata sulla lacuna. */
    private static function version(): string
    {
        return defined('NUCLEO_VERSION') ? (string) NUCLEO_VERSION : '';
    }
}
