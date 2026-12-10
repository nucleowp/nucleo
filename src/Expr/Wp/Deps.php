<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp;

defined('ABSPATH') || exit;

use Nucleo\Expr\Plan\ReadPlan;

/** Chiavi di _nucleo_dep (bind:<sorgente>:<campo>) dai percorsi di un ReadPlan, come le scrive oggi CompileContext. */
final class Deps
{
    private const POST_FIELDS = ['id', 'title', 'date', 'modified', 'excerpt', 'content', 'url', 'slug', 'type', 'image', 'parent', 'menu_order'];

    private const ROOTS = ['author', 'site', 'term', 'user', 'acf', 'metabox', 'jetengine', 'woo', 'query', 'collection'];

    /** @return list<string> */
    public static function fromPlan(ReadPlan $plan): array
    {
        $deps = [];
        foreach ($plan->paths as $path) {
            $dep = self::key($path);
            if ($dep !== null && !in_array($dep, $deps, true)) {
                $deps[] = $dep;
            }
        }

        return $deps;
    }

    /** Chiave di un percorso del piano: "post.title", "post.field.x", "refs('t.f')", "count(refs('t.f'))", "item.x[*]". */
    private static function key(string $path): ?string
    {
        if (preg_match("/^(?:count\()?refs\('([^']+)'\)/", $path, $m) === 1) {
            return 'bind:nucleo:refs:' . $m[1];
        }

        $base = substr($path, 0, strcspn($path, '[('));
        $parts = explode('.', $base);
        $root = $parts[0];
        $seg = $parts[1] ?? null;
        $next = $parts[2] ?? null;
        if ($seg === null) {
            return null;
        }

        // Meta esposta: letta dalla tabella meta del contenuto o dell'utente, quindi legata alla sua sorgente.
        if (str_starts_with($seg, 'meta:')) {
            return match ($root) {
                'post', 'item' => 'bind:post:' . $seg,
                'author', 'user' => 'bind:user:' . $seg,
                default => null,
            };
        }

        if ($root === 'post') {
            if (in_array($seg, self::POST_FIELDS, true)) {
                return 'bind:post:' . $seg;
            }

            return match (true) {
                $seg === 'author' => 'bind:author:' . ($next ?? 'name'),
                $seg === 'tax' && $next !== null => 'bind:post:tax:' . $next,
                $seg === 'field' && $next !== null => 'bind:nucleo:' . $next,
                in_array($seg, ['acf', 'metabox', 'jetengine'], true) && $next !== null => 'bind:' . $seg . ':' . $next,
                default => 'bind:nucleo:' . $seg,
            };
        }

        // item, param, form, var e la radice nuda non dipendono da una sorgente salvata
        if (in_array($root, self::ROOTS, true)) {
            return 'bind:' . $root . ':' . $seg;
        }

        return null;
    }
}
