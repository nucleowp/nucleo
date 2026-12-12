<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;
use Nucleo\Site\SiteCss;

/** Byte del foglio del sito pubblicato sopra il budget (filtro nucleo/quality/site_css_budget). Un avviso per pagina. */
final class SiteCssBudget implements Rule
{
    /** @var \Closure(): int */
    private readonly \Closure $bytes;

    /** @param (\Closure(): int)|null $bytes byte del foglio pubblicato; null legge SiteCss */
    public function __construct(private readonly ?int $budget = null, ?\Closure $bytes = null)
    {
        $this->bytes = $bytes ?? static fn (): int => function_exists('wp_upload_dir') ? SiteCss::bytes() : 0;
    }

    public function id(): string
    {
        return 'perf.site-css.budget';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function check(ComposedPage $page): array
    {
        $bytes = ($this->bytes)();
        $budget = $this->budget();
        if ($bytes <= $budget) {
            return [];
        }

        return [new Issue(
            $this->id(),
            $this->severity(),
            sprintf(
                /* translators: 1: site stylesheet size in KB, 2: budget in KB. */
                __('The site stylesheet is %1$.1f KB, above the budget of %2$.1f KB.', 'nucleo'),
                $bytes / 1024,
                $budget / 1024,
            ),
        )];
    }

    private function budget(): int
    {
        if ($this->budget !== null) {
            return $this->budget;
        }

        return function_exists('apply_filters') ? (int) apply_filters('nucleo/quality/site_css_budget', \Nucleo\Policy\Policies::get('css.siteBudget')) : \Nucleo\Policy\Policies::get('css.siteBudget');
    }
}
