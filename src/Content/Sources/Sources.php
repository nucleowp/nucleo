<?php

declare(strict_types=1);

namespace Nucleo\Content\Sources;

defined('ABSPATH') || exit;

/**
 * Fonti remote (#346): dati scaricati a orari fissi da un URL https e scritti in campi del modello di contenuti
 * esistenti, abbinati per chiave. Costanti condivise da Source, SourceStore, SourceFetcher, SourceRunner e SourceSchedule.
 */
final class Sources
{
    /** Opzione con le definizioni: id → Source::toArray() (con owner). */
    public const OPTION = 'nucleo_sources';
    /** Opzione con l'esito dell'ultima esecuzione reale: id → {at, ok, counts, errors, error?}. */
    public const STATUS_OPTION = 'nucleo_sources_status';
    /** Opzione con l'ora (timestamp) dell'ultima chiamata HTTP: id → int. */
    public const CALLS_OPTION = 'nucleo_sources_calls';
    /** Evento wp-cron, con argomento [id]. */
    public const HOOK = 'nucleo_source_run';

    /** Id di una fonte: come il nome del file sources/<id>.json. */
    public const ID_PATTERN = '/\A[a-z0-9][a-z0-9-]{0,39}\z/';
    public const FORMATS = ['json', 'csv'];
    /** Pianificazioni di wp-cron ammesse. */
    public const SCHEDULES = ['hourly', 'twicedaily', 'daily'];
    /** Minuti minimi fra due chiamate HTTP della stessa fonte (anche a mano): default e limiti. */
    public const MIN_GAP_DEFAULT = 10;
    public const MIN_GAP_MIN = 1;
    public const MIN_GAP_MAX = 1440;
    public const MAX_SOURCES = 20;
    public const MAX_MAP = 20;
    public const MAX_HOSTS = 5;

    /** Limiti della risposta HTTP. */
    public const TIMEOUT = 15;
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_ROWS = 5000;
    /** Errori per riga conservati nello stato. */
    public const MAX_ERRORS = 20;
}
