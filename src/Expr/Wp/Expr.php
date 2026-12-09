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

    public static function service(): ExprService
    {
        return self::$service ??= new WpExprService();
    }

    public static function use(?ExprService $service): void
    {
        self::$service = $service;
    }
}
