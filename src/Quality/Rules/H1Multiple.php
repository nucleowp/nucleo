<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/** Più di un h1 nella pagina composta. Il fix tiene il primo h1 di un documento "page:" e porta gli altri a h2. */
final class H1Multiple implements Rule
{
    public function id(): string
    {
        return 'seo.h1.multiple';
    }

    public function severity(): Severity
    {
        return Severity::Error;
    }

    public function check(ComposedPage $page): array
    {
        $h1 = array_values(array_filter(
            $page->headings,
            static fn (array $h): bool => $h['level'] === 1,
        ));
        $count = count($h1);
        if ($count < 2) {
            return [];
        }

        $keep = 0;
        foreach ($h1 as $i => $heading) {
            if (str_starts_with($heading['doc'], 'page:')) {
                $keep = $i;
                break;
            }
        }

        // Due h1 non coesistono se uno è solo per ospiti e l'altro è solo per utenti collegati (logged_in o role:*),
        // o se uno richiede un ruolo (role:x) e l'altro esclude lo stesso ruolo (not_role:x).
        // Greedy: l'h1 tenuto resta; un h1 in conflitto con uno già tenuto va a h2, altrimenti resta.
        $kept = [$keep];
        $demoted = [];
        $involved = [];
        foreach ($h1 as $i => $heading) {
            if ($i === $keep) {
                continue;
            }
            $clash = [];
            foreach ($kept as $j) {
                if (!self::exclusive($h1[$j]['when'] ?? [], $heading['when'] ?? [])) {
                    $clash[] = $j;
                }
            }
            if ($clash !== []) {
                $demoted[] = $i;
                $involved[$i] = true;
                foreach ($clash as $j) {
                    $involved[$j] = true;
                }
            } else {
                $kept[] = $i;
            }
        }
        if ($demoted === []) {
            return [];
        }

        // Solo gli h1 coinvolti nel conflitto: quelli demoted e i tenuti che collidono con loro.
        $count = count($involved);
        $nodes = [];
        $fix = [];
        $where = [];
        foreach ($h1 as $i => $heading) {
            if (!isset($involved[$i])) {
                continue;
            }
            $nodes[] = ['doc' => $heading['doc'], 'id' => $heading['id']];
            $where[] = $heading['id'] . ' in ' . $heading['doc'];
            if (in_array($i, $demoted, true)) {
                $fix[] = [
                    'op' => 'set',
                    'doc' => $heading['doc'],
                    'id' => $heading['id'],
                    'path' => 'settings.level',
                    'value' => 2,
                ];
            }
        }

        return [new Issue(
            $this->id(),
            $this->severity(),
            sprintf(/* translators: 1: number of h1 headings, 2: list of the h1 references */ __('The composed page contains %1$d h1: %2$s.', 'nucleo'), $count, implode(', ', $where)),
            $nodes,
            $fix,
        )];
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function exclusive(array $a, array $b): bool
    {
        return (in_array('logged_out', $a, true) && self::loggedIn($b))
            || (in_array('logged_out', $b, true) && self::loggedIn($a))
            || self::negatesRole($a, $b)
            || self::negatesRole($b, $a);
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function negatesRole(array $a, array $b): bool
    {
        foreach ($a as $condition) {
            if (str_starts_with($condition, 'role:') && in_array('not_' . $condition, $b, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $when */
    private static function loggedIn(array $when): bool
    {
        foreach ($when as $condition) {
            if ($condition === 'logged_in' || str_starts_with($condition, 'role:')) {
                return true;
            }
        }

        return false;
    }
}
