<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Css\Sheet\Limits;
use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;
use Nucleo\Site\SiteCss;

/**
 * Classe in settings.className che il foglio del sito non definisce: la classe non fa nulla. Un avviso per nome e per nodo.
 */
final class StyleClassUndefined implements Rule
{
    /** @var \Closure(): list<string> */
    private readonly \Closure $classes;

    /** @param (\Closure(): list<string>)|null $classes classi del foglio pubblicato, con il prefisso u-; null legge SiteCss */
    public function __construct(?\Closure $classes = null)
    {
        $this->classes = $classes ?? static fn (): array => function_exists('wp_upload_dir') ? SiteCss::classes() : [];
    }

    public function id(): string
    {
        return 'style.class.undefined';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function check(ComposedPage $page): array
    {
        $defined = array_flip(($this->classes)());
        $issues = [];
        foreach ($page->nodes as $entry) {
            $settings = $entry['node']['settings'] ?? null;
            if (!is_array($settings) || !is_string($settings['className'] ?? null)) {
                continue;
            }

            $names = preg_split('/\s+/', trim($settings['className']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($names as $name) {
                if (isset($defined[Limits::CLASS_PREFIX . $name])) {
                    continue;
                }

                $issues[] = new Issue(
                    $this->id(),
                    $this->severity(),
                    sprintf(
                        /* translators: 1: class name from settings.className, 2: class prefix in the HTML. */
                        __('The class "%1$s" is not defined in the site stylesheet, so it does nothing. Define .%2$s%1$s in styles/*.css and save it with nucleo/site-css-set.', 'nucleo'),
                        $name,
                        Limits::CLASS_PREFIX,
                    ),
                    [['doc' => $entry['doc'], 'id' => $entry['id']]],
                );
            }
        }

        return $issues;
    }
}
