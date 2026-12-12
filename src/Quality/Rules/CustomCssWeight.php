<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Css\CustomRules;
use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/** Byte di style.custom della pagina, sommati sui nodi: avviso sopra soglia, errore sopra il blocco. Un solo problema per pagina. */
final class CustomCssWeight implements Rule
{
    private const TOP = 5;

    private readonly int $warn;

    private readonly int $block;

    public function __construct(?int $warn = null, ?int $block = null)
    {
        $this->warn = $warn ?? \Nucleo\Policy\Policies::get('css.customWarn');
        $this->block = $block ?? \Nucleo\Policy\Policies::get('css.customBlock');
    }

    public function id(): string
    {
        return 'perf.css.custom';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function check(ComposedPage $page): array
    {
        $weights = [];
        $total = 0;
        foreach ($page->nodes as $entry) {
            $weight = CustomRules::weight($entry['node']['style']['custom'] ?? null);
            if ($weight === 0) {
                continue;
            }
            $total += $weight;
            $weights[] = ['node' => ['doc' => $entry['doc'], 'id' => $entry['id']], 'weight' => $weight];
        }

        if ($total <= $this->warn) {
            return [];
        }

        usort($weights, static fn (array $a, array $b): int => $b['weight'] <=> $a['weight']);
        $nodes = array_map(
            static fn (array $entry): array => $entry['node'],
            array_slice($weights, 0, self::TOP),
        );

        if ($total > $this->block) {
            return [new Issue(
                $this->id(),
                Severity::Error,
                sprintf(
                    /* translators: 1: total bytes of the custom CSS of the page, 2: blocking threshold. */
                    __('The custom CSS of the page weighs %1$d bytes, above the blocking threshold of %2$d. Move repeated rules into style.roles or shared classes, drop unused ones.', 'nucleo'),
                    $total,
                    $this->block,
                ),
                $nodes,
            )];
        }

        return [new Issue(
            $this->id(),
            $this->severity(),
            sprintf(
                /* translators: 1: total bytes of the custom CSS of the page, 2: warning threshold. */
                __('The custom CSS of the page weighs %1$d bytes, above the warning threshold of %2$d. Move repeated rules into style.roles or shared classes, drop unused ones.', 'nucleo'),
                $total,
                $this->warn,
            ),
            $nodes,
        )];
    }
}
