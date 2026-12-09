<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Expr\ExprException;
use Nucleo\Expr\Limits;
use Nucleo\Expr\Wp\Destination;
use Nucleo\Expr\Wp\ExprService;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/** Somma del costo di lettura delle espressioni della pagina sopra soglia. Un avviso per pagina. */
final class ExprCost implements Rule
{
    private const TOP = 5;

    private readonly ?ExprService $service;

    private readonly int $warn;

    public function __construct(?ExprService $service = null, ?int $warn = null)
    {
        // null: Expr::service() al momento del controllo, così i test possono sostituirlo con Expr::use().
        $this->service = $service;
        $this->warn = $warn ?? Limits::PAGE_COST_WARN;
    }

    public function id(): string
    {
        return 'perf.expr.cost';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function check(ComposedPage $page): array
    {
        $service = $this->service ?? Expr::service();
        $costs = [];
        $total = 0;
        foreach ($page->exprs as $expr) {
            try {
                $compiled = $service->compile(
                    $expr['source'],
                    $expr['scope'],
                    Destination::for($expr['key']),
                );
            } catch (ExprException) {
                continue;
            }
            $total += $compiled->cost;
            $costs[] = ['node' => ['doc' => $expr['doc'], 'id' => $expr['id']], 'cost' => $compiled->cost];
        }

        if ($total <= $this->warn) {
            return [];
        }

        usort($costs, static fn (array $a, array $b): int => $b['cost'] <=> $a['cost']);
        $nodes = [];
        foreach (array_slice($costs, 0, self::TOP) as $entry) {
            if (!in_array($entry['node'], $nodes, true)) {
                $nodes[] = $entry['node'];
            }
        }

        return [new Issue(
            $this->id(),
            $this->severity(),
            sprintf(
                /* translators: 1: total read cost of the page expressions, 2: warning threshold. */
                __('The expressions of the page cost %1$d reads, above the warning threshold of %2$d. Read fewer relations, use [0] instead of [*].', 'nucleo'),
                $total,
                $this->warn,
            ),
            $nodes,
        )];
    }
}
