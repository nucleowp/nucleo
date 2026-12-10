<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp;

defined('ABSPATH') || exit;

/**
 * Accesso unico al linguaggio per il plugin: Expr::service(). Il runtime non carica Services, gli slot chiamano questo.
 * Nei test Expr::use() mette un sostituto; Expr::use(null) torna all'istanza vera.
 */
final class Expr
{
    private static ?ExprService $service = null;

    /** true se l'istanza corrente l'ha creata service(), false se viene da use(). */
    private static bool $own = false;

    public static function service(): ExprService
    {
        if (self::$service === null) {
            self::$service = new WpExprService();
            self::$own = true;
        }

        return self::$service;
    }

    public static function use(?ExprService $service): void
    {
        self::$service = $service;
        self::$own = false;
    }

    /**
     * Nuova istanza vera: budget di letture a zero e schema dei modelli riletto.
     * Da chiamare all'inizio di ogni documento compilato: in un lotto (coda di rebuild, import) il budget
     * condiviso finiva a metà lotto e le espressioni delle ultime pagine uscivano vuote (#280).
     * Un sostituto messo con use() resta.
     */
    public static function renew(): void
    {
        if (self::$own) {
            self::$service = null;
            self::$own = false;
        }
    }
}
