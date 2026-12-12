<?php

declare(strict_types=1);

namespace Nucleo\Quality;

defined('ABSPATH') || exit;

/** Budget di performance delle regole perf: valore del sito (policy budget.css, budget.js, budget.dom) e filtro. */
final class Budgets
{
    /** @return array{css:int,js:int,dom:int} */
    public static function all(): array
    {
        return ['css' => self::get('css'), 'js' => self::get('js'), 'dom' => self::get('dom')];
    }

    /** @param 'css'|'js'|'dom' $name */
    public static function get(string $name): int
    {
        $default = \Nucleo\Policy\Policies::get('budget.' . $name);

        return function_exists('apply_filters') ? (int) apply_filters('nucleo/quality/' . $name . '_budget', $default) : $default;
    }
}
