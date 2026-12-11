<?php

declare(strict_types=1);

namespace Nucleo\Expr\Plan;

use Nucleo\Expr\Ast;
use Nucleo\Expr\Limits;
use Nucleo\Expr\Scope;
use Nucleo\Expr\Type;
use Nucleo\Expr\TypeKind;

defined('ABSPATH') || exit;

/**
 * Pianifica le letture di un nodo senza leggere dati e senza lanciare eccezioni.
 * Un passo non risolto (radice, campo o schema ignoti) costa 1, non fa hop e fa perdere il tipo.
 * Un campo lista letto senza [*] è null a runtime: il passo non costa e il percorso si ferma lì.
 * Ogni fine di percorso di tipo Ref, Term, User, Image o File aggiunge le sue letture di testo.
 * Il costo somma ogni lettura di ogni percorso: un percorso ripetuto costa di nuovo.
 *
 * @phpstan-type Segment array{kind: string, name: string, spread: bool}
 * @phpstan-type End array{hops: int, text: string, type: ?Type, multiplier: int}
 */
final class ReadPlanner
{
    /** @var list<list<Segment>> */
    private array $recorded = [];

    private bool $constant = true;

    private bool $keywords = false;

    private function __construct(private readonly Scope $scope)
    {
    }

    public static function plan(Ast\Node $node, Scope $scope): ReadPlan
    {
        $planner = new self($scope);
        $planner->record($planner->paths($node));

        return $planner->build();
    }

    /**
     * Percorsi aperti del nodo: il padre può ancora allungarli. Nei nodi che non sono catena
     * (figli di chiamate, filtri diversi da default, liste, mappe, operandi) i percorsi dei figli finiscono qui.
     *
     * @return list<list<Segment>>
     */
    private function paths(Ast\Node $node): array
    {
        if ($node instanceof Ast\Root) {
            $this->constant = false;

            return [[['kind' => 'root', 'name' => $node->name, 'spread' => false]]];
        }
        if ($node instanceof Ast\Keyword) {
            $this->constant = false;
            $this->keywords = true;

            return [];
        }
        if ($node instanceof Ast\Member) {
            if ($node->object instanceof Ast\MapExpr) {
                return $this->mapMember($node->object, $node->name);
            }

            return $this->extend($this->paths($node->object), 'field', $node->name, false);
        }
        if ($node instanceof Ast\Index) {
            return $this->extend($this->paths($node->object), 'item', '', false);
        }
        if ($node instanceof Ast\Spread) {
            return $this->extend($this->paths($node->object), 'item', '', true);
        }
        if ($node instanceof Ast\Binary && $node->op === '??') {
            return array_merge($this->paths($node->left), $this->paths($node->right));
        }
        if ($node instanceof Ast\ListExpr) {
            $paths = [];
            foreach ($node->items as $item) {
                $paths = array_merge($paths, $this->paths($item));
            }

            return $this->extend($paths, 'wrap', '', false);
        }
        if ($node instanceof Ast\Filter) {
            if ($node->name === 'date') {
                $this->constant = false;
            }
            if ($node->name === 'default') {
                // default passa agli ends del soggetto: il padre può ancora allungarli
                foreach ($node->args as $arg) {
                    $this->record($this->paths($arg));
                }

                return $this->paths($node->subject);
            }
            $this->record($this->paths($node->subject));
            foreach ($node->args as $arg) {
                $this->record($this->paths($arg));
            }

            return [];
        }
        if ($node instanceof Ast\Call) {
            if ($node->name === 'refs') {
                $this->constant = false;
                $name = self::refsName($node);
                if ($name !== null) {
                    $this->recordRefsTarget($node);

                    return [[['kind' => 'refs', 'name' => $name, 'spread' => false]]];
                }
            }
            if ($node->name === 'count' && count($node->args) === 1) {
                $name = self::refsName($node->args[0]);
                if ($name !== null && $node->args[0] instanceof Ast\Call) {
                    $this->constant = false;
                    $this->recordRefsTarget($node->args[0]);

                    return [[['kind' => 'countrefs', 'name' => $name, 'spread' => false]]];
                }
            }
            if ($node->name === 'meta' && count($node->args) === 2) {
                $key = $node->args[1];
                if ($key instanceof Ast\Literal && is_string($key->value)) {
                    // meta(proprietario, 'k') è il campo 'meta:k' del proprietario
                    return $this->extend($this->paths($node->args[0]), 'field', 'meta:' . $key->value, false);
                }
            }
            if ($node->name === 'first' && count($node->args) === 1) {
                return $this->extend($this->paths($node->args[0]), 'item', '', false);
            }
            if ($node->name === 'matching' && count($node->args) === 2) {
                $this->record($this->paths($node->args[1]));

                return $this->extend($this->paths($node->args[0]), 'item', '', false);
            }
        }

        foreach (self::children($node) as $child) {
            $this->record($this->paths($child));
        }

        return [];
    }

    /**
     * Il nome di refs('t.f', ...) quando il primo argomento è un letterale con esattamente due parti non vuote, altrimenti null.
     */
    private static function refsName(Ast\Node $node): ?string
    {
        if (!$node instanceof Ast\Call || $node->name !== 'refs' || count($node->args) < 1 || count($node->args) > 2) {
            return null;
        }
        $arg = $node->args[0];
        if (!$arg instanceof Ast\Literal || !is_string($arg->value)) {
            return null;
        }
        $parts = explode('.', $arg->value);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        return $arg->value;
    }

    /**
     * Lettura del contenuto di refs(): senza secondo argomento la radice post; con un secondo argomento il suo percorso,
     * letto come riferimento, senza letture di testo implicite.
     */
    private function recordRefsTarget(Ast\Call $refs): void
    {
        $target = $refs->args[1] ?? null;
        if ($target === null) {
            $this->record([[['kind' => 'readroot', 'name' => 'post', 'spread' => false]]]);

            return;
        }
        $this->record($this->extend($this->paths($target), 'pass', '', false));
    }

    /**
     * Su una mappa letterale il membro seleziona la voce con quella chiave: le sue fini restano aperte,
     * le altre voci vengono lette e registrate come fini.
     *
     * @return list<list<Segment>>
     */
    private function mapMember(Ast\MapExpr $map, string $key): array
    {
        $selected = [];
        foreach ($map->entries as $entryKey => $entry) {
            if ((string) $entryKey === $key) {
                $selected = $this->paths($entry);
            } else {
                $this->record($this->paths($entry));
            }
        }

        return $selected;
    }

    /** @return list<Ast\Node> */
    private static function children(Ast\Node $node): array
    {
        return match (true) {
            $node instanceof Ast\Binary => [$node->left, $node->right],
            $node instanceof Ast\Unary => [$node->operand],
            $node instanceof Ast\Call => $node->args,
            $node instanceof Ast\MapExpr => array_values($node->entries),
            default => [],
        };
    }

    /**
     * @param list<list<Segment>> $paths
     * @return list<list<Segment>>
     */
    private function extend(array $paths, string $kind, string $name, bool $spread): array
    {
        return array_map(
            static fn (array $path): array => [...$path, ['kind' => $kind, 'name' => $name, 'spread' => $spread]],
            $paths,
        );
    }

    /** @param list<list<Segment>> $paths */
    private function record(array $paths): void
    {
        foreach ($paths as $path) {
            $this->recorded[] = $path;
        }
    }

    private function build(): ReadPlan
    {
        $paths = [];
        $cost = 0;
        $hops = 0;
        foreach ($this->recorded as $segments) {
            // ogni percorso viene risolto: ogni sua lettura si conta, anche se un altro percorso ha lo stesso testo
            $end = $this->resolve($segments, $cost);
            $hops = max($hops, $end['hops']);
            self::addPath($paths, $end['text']);
            foreach ($this->implicitReads($end) as $text => $readCost) {
                self::bill($cost, $readCost);
                self::addPath($paths, $text);
            }
        }

        return new ReadPlan($paths, $hops, $cost, $this->constant, $this->keywords);
    }

    /**
     * Risolve i tipi lungo un percorso, somma al costo il costo di ogni suo passo
     * e restituisce la fine del percorso: il testo dei passi letti, il tipo e il moltiplicatore di [*].
     *
     * @param list<Segment> $segments
     * @return End
     */
    private function resolve(array $segments, int &$cost): array
    {
        $type = null;
        $multiplier = 1;
        $hops = 0;
        $consumed = 0;
        $count = count($segments);
        for ($i = 0; $i < $count; $i++) {
            $seg = $segments[$i];
            if ($seg['kind'] === 'root') {
                $type = $this->scope->root($seg['name']);
                self::bill($cost, $type === null ? 1 : 0);
                $consumed = $i + 1;
            } elseif ($seg['kind'] === 'readroot') {
                // lettura della radice per refs(): il valore letto non è una fine del percorso
                $type = null;
                self::bill($cost, $this->scope->root($seg['name']) === null ? 1 : 0);
                $consumed = $i + 1;
            } elseif ($seg['kind'] === 'refs') {
                [$postType, $field] = explode('.', $seg['name'], 2);
                $schema = $this->scope->postType($postType);
                $info = $schema?->field($field);
                $hops++;
                self::bill($cost, $info === null ? 1 : $info->cost);
                $type = Type::list(Type::of(TypeKind::Ref, $schema));
                $consumed = $i + 1;
            } elseif ($seg['kind'] === 'countrefs') {
                // count(refs()) è una sola lettura di conteggio: nessun passo sugli elementi
                $hops++;
                self::bill($cost, 1);
                $type = null;
                $consumed = $i + 1;
            } elseif ($seg['kind'] === 'field') {
                // un campo lista senza [*] è null a runtime: il passo non costa e il percorso finisce prima
                if ($type?->isList()) {
                    $type = null;
                    break;
                }
                $name = $seg['name'];
                $schema = $type?->schema;
                // field.x e tax.x sono un solo passo: il campo ha un nome con il punto
                if (in_array($name, ['field', 'tax'], true) && $schema !== null && ($segments[$i + 1]['kind'] ?? '') === 'field') {
                    $i++;
                    $name .= '.' . $segments[$i]['name'];
                }
                $consumed = $i + 1;
                $info = $schema?->field($name);
                if ($info === null) {
                    // campo ignoto: costa 1 per ogni elemento letto sotto [*]
                    self::bill($cost, $multiplier);
                    $type = null;
                } else {
                    $hops += $info->hop ? 1 : 0;
                    self::bill($cost, self::mul($info->cost, $multiplier));
                    $type = $info->type;
                }
            } elseif ($seg['kind'] === 'pass') {
                // contenuto di refs() letto come riferimento: il tipo si perde, nessuna lettura di testo implicita
                $type = null;
                $consumed = $i + 1;
            } elseif ($seg['kind'] === 'wrap') {
                // lista letterale: l'oggetto diventa l'elemento unico di una lista
                $type = $type === null ? null : Type::list($type);
                $consumed = $i + 1;
            } else {
                if ($seg['spread']) {
                    $multiplier = self::mul($multiplier, Limits::MAX_SPREAD);
                }
                $type = $type?->isList() ? $type->item : null;
                $consumed = $i + 1;
            }
        }

        return [
            'hops' => $hops,
            'text' => self::text(array_slice($segments, 0, $consumed)),
            'type' => $type,
            'multiplier' => $multiplier,
        ];
    }

    /**
     * Letture di testo implicite di una fine: per Ref titolo e slug, per Term e User nome e slug,
     * per Image e File url. Su una lista il percorso è <fine>.<campo> e ogni elemento vale MAX_SPREAD.
     *
     * @param End $end
     * @return array<string,int> costo per percorso
     */
    private function implicitReads(array $end): array
    {
        $type = $end['type'];
        if ($type === null) {
            return [];
        }
        $isList = $type->isList();
        $elem = $isList ? $type->item : $type;
        if ($elem === null) {
            return [];
        }
        $fields = match ($elem->kind) {
            TypeKind::Ref => ['title', 'slug'],
            TypeKind::Term, TypeKind::User => ['name', 'slug'],
            TypeKind::Image, TypeKind::File => ['url'],
            default => [],
        };
        $mult = $isList ? self::mul($end['multiplier'], Limits::MAX_SPREAD) : $end['multiplier'];

        $reads = [];
        foreach ($fields as $field) {
            $info = $elem->schema?->field($field);
            $reads[$end['text'] . '.' . $field] = self::mul($info === null ? 1 : $info->cost, $mult);
        }

        return $reads;
    }

    /** Aggiunge il costo di una lettura al totale. */
    private static function bill(int &$total, int $cost): void
    {
        $total = self::add($total, $cost);
    }

    /** @param list<string> $paths */
    private static function addPath(array &$paths, string $text): void
    {
        if (!in_array($text, $paths, true)) {
            $paths[] = $text;
        }
    }

    /** @param list<Segment> $segments */
    private static function text(array $segments): string
    {
        $text = '';
        foreach ($segments as $seg) {
            $text .= match ($seg['kind']) {
                'root', 'readroot' => $seg['name'],
                'refs' => "refs('" . $seg['name'] . "')",
                'countrefs' => "count(refs('" . $seg['name'] . "'))",
                'field' => '.' . $seg['name'],
                'wrap', 'pass' => '',
                default => '[*]',
            };
        }

        return $text;
    }

    /** Moltiplicazione che si ferma a PHP_INT_MAX invece di passare a float. */
    private static function mul(int $a, int $b): int
    {
        if ($a !== 0 && $b > intdiv(PHP_INT_MAX, $a)) {
            return PHP_INT_MAX;
        }

        return $a * $b;
    }

    /** Somma che si ferma a PHP_INT_MAX invece di passare a float. */
    private static function add(int $a, int $b): int
    {
        return $b > PHP_INT_MAX - $a ? PHP_INT_MAX : $a + $b;
    }
}
