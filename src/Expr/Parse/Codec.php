<?php

declare(strict_types=1);

namespace Nucleo\Expr\Parse;

defined('ABSPATH') || exit;

use InvalidArgumentException;
use Nucleo\Expr\Ast\Binary;
use Nucleo\Expr\Ast\Call;
use Nucleo\Expr\Ast\Filter;
use Nucleo\Expr\Ast\Index;
use Nucleo\Expr\Ast\Keyword;
use Nucleo\Expr\Ast\ListExpr;
use Nucleo\Expr\Ast\Literal;
use Nucleo\Expr\Ast\MapExpr;
use Nucleo\Expr\Ast\Member;
use Nucleo\Expr\Ast\Node;
use Nucleo\Expr\Ast\Root;
use Nucleo\Expr\Ast\Spread;
use Nucleo\Expr\Ast\Unary;
use Nucleo\Expr\Library;
use Nucleo\Expr\Limits;

/**
 * Forma compilata dell'albero: array JSON-safe. Ogni nodo ha 'k' (tipo), 's' ed 'e' (offset) e i campi del tipo.
 * Il round trip (toArray, fromArray, toJson, fromJson) è garantito per ogni albero prodotto dal Parser.
 * Vale per gli alberi i cui nomi sono in Library e la cui arità è corretta: gli altri vengono rifiutati.
 * fromArray valida ogni campo e conta profondità e nodi mentre decodifica: rifiuta ciò che il Parser non può produrre
 * (nomi riservati o fuori dalla Library, arità errata, argomenti di filtro non letterali o null, intervalli fuori dal
 * padre o oltre la lunghezza massima).
 */
final class Codec
{
    private const KEYWORDS = ['today', 'now'];

    /** Parole riservate del lexer: non possono essere nomi. */
    private const RESERVED = ['and', 'or', 'not', 'in', 'true', 'false', 'null', 'today', 'now'];

    private const BINARY_OPS = ['==', '!=', '<', '<=', '>', '>=', 'in', 'not in', 'and', 'or', '??'];

    /** Campi di ogni tipo di nodo, oltre a k, s ed e. */
    private const FIELDS = [
        'lit' => ['v'],
        'list' => ['items'],
        'map' => ['entries'],
        'root' => ['name'],
        'kw' => ['name'],
        'member' => ['o', 'name'],
        'index' => ['o', 'i'],
        'spread' => ['o'],
        'unary' => ['op', 'x'],
        'binary' => ['op', 'l', 'r'],
        'call' => ['name', 'args'],
        'filter' => ['x', 'name', 'args'],
    ];

    /** @return array<string,mixed> */
    public static function toArray(Node $node): array
    {
        return match (true) {
            $node instanceof Literal => self::node('lit', $node, ['v' => $node->value]),
            $node instanceof ListExpr => self::node('list', $node, ['items' => self::nodes($node->items)]),
            $node instanceof MapExpr => self::node('map', $node, ['entries' => self::pairs($node)]),
            $node instanceof Root => self::node('root', $node, ['name' => $node->name]),
            $node instanceof Keyword => self::node('kw', $node, ['name' => $node->name]),
            $node instanceof Member => self::node('member', $node, [
                'o' => self::toArray($node->object),
                'name' => $node->name,
            ]),
            $node instanceof Index => self::node('index', $node, [
                'o' => self::toArray($node->object),
                'i' => $node->index,
            ]),
            $node instanceof Spread => self::node('spread', $node, ['o' => self::toArray($node->object)]),
            $node instanceof Unary => self::node('unary', $node, [
                'op' => $node->op,
                'x' => self::toArray($node->operand),
            ]),
            $node instanceof Binary => self::node('binary', $node, [
                'op' => $node->op,
                'l' => self::toArray($node->left),
                'r' => self::toArray($node->right),
            ]),
            $node instanceof Call => self::node('call', $node, [
                'name' => $node->name,
                'args' => self::nodes($node->args),
            ]),
            $node instanceof Filter => self::node('filter', $node, [
                'x' => self::toArray($node->subject),
                'name' => $node->name,
                'args' => self::nodes($node->args),
            ]),
            default => self::fail('', 'unknown node class ' . $node::class),
        };
    }

    /**
     * @param array<mixed> $data
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $data): Node
    {
        $count = 0;

        return self::decode($data, '', 1, $count);
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function toJson(Node $node): string
    {
        $json = wp_json_encode(self::toArray($node), JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            self::fail('', 'the tree cannot be encoded as JSON');
        }

        return $json;
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function fromJson(string $json): Node
    {
        // Un livello dell'albero occupa al più tre livelli JSON (oggetto, lista, coppia di mappa).
        $data = json_decode($json, true, 3 * Limits::MAX_DEPTH);
        if (!is_array($data)) {
            self::fail('', 'invalid JSON: expected a node object');
        }

        return self::fromArray($data);
    }

    /**
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    private static function node(string $kind, Node $node, array $fields): array
    {
        return ['k' => $kind, 's' => $node->start, 'e' => $node->end] + $fields;
    }

    /**
     * @param list<Node> $nodes
     * @return list<array<string,mixed>>
     */
    private static function nodes(array $nodes): array
    {
        return array_values(array_map(self::toArray(...), $nodes));
    }

    /** @return list<array{0:string,1:array<string,mixed>}> */
    private static function pairs(MapExpr $node): array
    {
        $pairs = [];
        foreach ($node->entries as $key => $value) {
            // PHP converte la chiave '1' in intero: nella forma compilata resta stringa.
            $pairs[] = [(string) $key, self::toArray($value)];
        }

        return $pairs;
    }

    /**
     * @param array<mixed> $data
     * @param int $depth profondità del nodo, la radice vale 1
     * @param int $count nodi decodificati finora
     * @throws InvalidArgumentException
     */
    private static function decode(mixed $data, string $path, int $depth, int &$count): Node
    {
        if (!is_array($data)) {
            self::fail($path, 'expected a node array');
        }
        if ($depth > Limits::MAX_DEPTH) {
            self::fail($path, 'depth exceeds ' . Limits::MAX_DEPTH);
        }
        if (++$count > Limits::MAX_NODES) {
            self::fail($path, 'more than ' . Limits::MAX_NODES . ' nodes');
        }

        $kind = self::text(self::field($data, $path, 'k'), self::at($path, 'k'));
        if (!array_key_exists($kind, self::FIELDS)) {
            self::fail(self::at($path, 'k'), "unknown node kind '$kind'");
        }
        foreach (array_keys($data) as $key) {
            if ($key !== 'k' && $key !== 's' && $key !== 'e' && !in_array($key, self::FIELDS[$kind], true)) {
                self::fail(self::at($path, (string) $key), 'extra key');
            }
        }

        $start = self::integer(self::field($data, $path, 's'), self::at($path, 's'));
        $end = self::integer(self::field($data, $path, 'e'), self::at($path, 'e'));
        if ($start < 0) {
            self::fail(self::at($path, 's'), 'must be >= 0');
        }
        if ($end < $start) {
            self::fail(self::at($path, 'e'), 'must be >= s');
        }
        if ($end > Limits::MAX_LENGTH) {
            self::fail(self::at($path, 'e'), 'must be <= ' . Limits::MAX_LENGTH);
        }

        $node = match ($kind) {
            'lit' => new Literal(
                self::literal(self::field($data, $path, 'v'), self::at($path, 'v')),
                $start,
                $end,
            ),
            'list' => new ListExpr(
                self::children(self::field($data, $path, 'items'), self::at($path, 'items'), $depth, $count),
                $start,
                $end,
            ),
            'map' => new MapExpr(
                self::entries(self::field($data, $path, 'entries'), self::at($path, 'entries'), $depth, $count),
                $start,
                $end,
            ),
            'root' => new Root(
                self::known(self::field($data, $path, 'name'), self::at($path, 'name'), Library::ROOTS, 'root'),
                $start,
                $end,
            ),
            'kw' => new Keyword(
                self::oneOf(self::field($data, $path, 'name'), self::KEYWORDS, self::at($path, 'name'), 'keyword'),
                $start,
                $end,
            ),
            'member' => new Member(
                self::decode(self::field($data, $path, 'o'), self::at($path, 'o'), $depth + 1, $count),
                self::memberName(self::field($data, $path, 'name'), self::at($path, 'name')),
                $start,
                $end,
            ),
            'index' => new Index(
                self::decode(self::field($data, $path, 'o'), self::at($path, 'o'), $depth + 1, $count),
                self::index(self::field($data, $path, 'i'), self::at($path, 'i')),
                $start,
                $end,
            ),
            'spread' => new Spread(
                self::decode(self::field($data, $path, 'o'), self::at($path, 'o'), $depth + 1, $count),
                $start,
                $end,
            ),
            'unary' => new Unary(
                self::oneOf(self::field($data, $path, 'op'), ['not'], self::at($path, 'op'), 'unary op'),
                self::decode(self::field($data, $path, 'x'), self::at($path, 'x'), $depth + 1, $count),
                $start,
                $end,
            ),
            'binary' => new Binary(
                self::oneOf(self::field($data, $path, 'op'), self::BINARY_OPS, self::at($path, 'op'), 'binary op'),
                self::decode(self::field($data, $path, 'l'), self::at($path, 'l'), $depth + 1, $count),
                self::decode(self::field($data, $path, 'r'), self::at($path, 'r'), $depth + 1, $count),
                $start,
                $end,
            ),
            'call' => new Call(
                self::known(
                    self::field($data, $path, 'name'),
                    self::at($path, 'name'),
                    array_keys(Library::FUNCTIONS),
                    'function',
                ),
                self::children(self::field($data, $path, 'args'), self::at($path, 'args'), $depth, $count),
                $start,
                $end,
            ),
            'filter' => new Filter(
                self::decode(self::field($data, $path, 'x'), self::at($path, 'x'), $depth + 1, $count),
                self::known(
                    self::field($data, $path, 'name'),
                    self::at($path, 'name'),
                    array_keys(Library::FILTERS),
                    'filter',
                ),
                self::filterArgs(self::field($data, $path, 'args'), self::at($path, 'args'), $depth, $count),
                $start,
                $end,
            ),
        };

        foreach (self::childrenOf($node) as $child) {
            if ($child->start < $start || $child->end > $end) {
                self::fail($path, 'child outside the span of its parent');
            }
        }
        self::library($node, $path);

        return $node;
    }

    /** @return list<Node> */
    private static function childrenOf(Node $node): array
    {
        return match (true) {
            $node instanceof ListExpr => $node->items,
            $node instanceof MapExpr => array_values($node->entries),
            $node instanceof Member || $node instanceof Index || $node instanceof Spread => [$node->object],
            $node instanceof Unary => [$node->operand],
            $node instanceof Binary => [$node->left, $node->right],
            $node instanceof Call => $node->args,
            $node instanceof Filter => [$node->subject, ...$node->args],
            default => [],
        };
    }

    /**
     * Arità di chiamate e filtri dalle firme della Library, e argomenti letterali che il Parser richiede.
     * @throws InvalidArgumentException
     */
    private static function library(Node $node, string $path): void
    {
        if ($node instanceof Call) {
            self::arity('call', $node->name, Library::FUNCTIONS[$node->name]['args'], count($node->args), $path);
            if ($node->name === 'refs') {
                self::refs($node->args[0], self::at($path, 'args') . '[0]');
            }
            if ($node->name === 'param') {
                $arg = $node->args[0];
                if (!$arg instanceof Literal || !is_string($arg->value) || preg_match('/^[a-z0-9_-]{1,40}$/', $arg->value) !== 1) {
                    self::fail(self::at($path, 'args') . '[0]', "argument of 'param' must be a literal name: lowercase letters, digits, _ and -");
                }
            }
        } elseif ($node instanceof Filter) {
            // Il soggetto è il primo parametro della firma: gli argomenti del filtro sono i successivi.
            $params = array_slice(Library::FILTERS[$node->name]['args'], 1);
            self::arity('filter', $node->name, $params, count($node->args), $path);
            $where = self::at($path, 'args') . '[0]';
            if ($node->name === 'map' && !($node->args[0] instanceof MapExpr)) {
                self::fail($where, "argument of filter 'map' must be a map");
            }
            if ($node->name === 'truncate') {
                $arg = $node->args[0];
                if (!$arg instanceof Literal || !is_int($arg->value) || $arg->value < 1) {
                    self::fail($where, "argument of filter 'truncate' must be an int >= 1");
                }
            }
            if ($node->name === 'slice') {
                foreach ($node->args as $i => $arg) {
                    if (!$arg instanceof Literal || !is_int($arg->value)) {
                        self::fail(self::at($path, 'args') . "[$i]", "arguments of filter 'slice' must be integers");
                    }
                }
            }
        }
    }

    /**
     * @param list<string> $params firme dei parametri: '?' in fondo = facoltativo
     * @throws InvalidArgumentException
     */
    private static function arity(string $kind, string $name, array $params, int $given, string $path): void
    {
        $required = count(array_filter($params, static fn (string $param): bool => !str_ends_with($param, '?')));
        if ($given < $required || $given > count($params)) {
            self::fail($path, "wrong number of arguments for $kind '$name'");
        }
    }

    /**
     * Argomento di refs(): letterale di testo nella forma 'parte.parte', con due parti non vuote.
     * @throws InvalidArgumentException
     */
    private static function refs(Node $arg, string $where): void
    {
        if (!$arg instanceof Literal || !is_string($arg->value)) {
            self::fail($where, 'refs argument must be a string literal');
        }
        $parts = explode('.', $arg->value);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            self::fail($where, "refs argument must be 'part.part'");
        }
    }

    /** @return list<Node> */
    private static function children(mixed $value, string $where, int $depth, int &$count): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            self::fail($where, 'expected list');
        }

        $nodes = [];
        foreach ($value as $i => $item) {
            $nodes[] = self::decode($item, $where . "[$i]", $depth + 1, $count);
        }

        return $nodes;
    }

    /** @return list<Node> */
    private static function filterArgs(mixed $value, string $where, int $depth, int &$count): array
    {
        $args = self::children($value, $where, $depth, $count);
        foreach ($args as $i => $arg) {
            if ($arg instanceof Literal && $arg->value === null) {
                self::fail($where . "[$i]", 'filter arg cannot be null');
            }
            $literal = $arg instanceof Literal || ($arg instanceof MapExpr && self::isLiteralMap($arg));
            if (!$literal) {
                self::fail($where . "[$i]", 'filter arg must be a literal or a map of literals');
            }
        }

        return $args;
    }

    private static function isLiteralMap(MapExpr $map): bool
    {
        foreach ($map->entries as $entry) {
            if (!$entry instanceof Literal) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string,Node> */
    private static function entries(mixed $value, string $where, int $depth, int &$count): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            self::fail($where, 'expected list of [key, node] pairs');
        }

        $entries = [];
        $seen = [];
        foreach ($value as $i => $pair) {
            $pairWhere = $where . "[$i]";
            if (!is_array($pair) || !array_is_list($pair) || count($pair) !== 2) {
                self::fail($pairWhere, 'expected [key, node] pair');
            }
            // Una chiave numerica arriva come intero: nella forma compilata è sempre stringa.
            $key = self::text(is_int($pair[0]) ? (string) $pair[0] : $pair[0], $pairWhere . '[0]');
            if (strlen($key) > Limits::MAX_LENGTH) {
                self::fail($pairWhere . '[0]', 'key longer than ' . Limits::MAX_LENGTH . ' bytes');
            }
            if (isset($seen[$key])) {
                self::fail($pairWhere . '[0]', "duplicate key '$key'");
            }
            $seen[$key] = true;
            $entries[$key] = self::decode($pair[1], $pairWhere . '[1]', $depth + 1, $count);
        }

        return $entries;
    }

    private static function literal(mixed $value, string $where): string|int|float|bool|null
    {
        if (is_float($value) && !is_finite($value)) {
            self::fail($where, 'float must be finite');
        }
        if ($value !== null && !is_bool($value) && !is_int($value) && !is_float($value) && !is_string($value)) {
            self::fail($where, 'literal of another PHP type');
        }
        if (is_string($value) && strlen($value) > Limits::MAX_LENGTH) {
            self::fail($where, 'string longer than ' . Limits::MAX_LENGTH . ' bytes');
        }

        return $value;
    }

    /**
     * @param list<string> $allowed
     */
    private static function oneOf(mixed $value, array $allowed, string $where, string $label): string
    {
        $name = self::text($value, $where);
        if (!in_array($name, $allowed, true)) {
            self::fail($where, "unknown $label '$name'");
        }

        return $name;
    }

    /**
     * Nome di radice, chiamata o filtro presente nella Library.
     * @param list<string> $allowed
     */
    private static function known(mixed $value, string $where, array $allowed, string $label): string
    {
        return self::oneOf(self::name($value, $where), $allowed, $where, $label);
    }

    /** Nome di membro: IDENT [a-z][a-z0-9_]* non riservato, oppure un nome tra [ ] che rispetta le regole di Parser. */
    private static function memberName(mixed $value, string $where): string
    {
        $name = self::text($value, $where);
        if (preg_match('/^[a-z][a-z0-9_]*$/D', $name) === 1 && !in_array($name, self::RESERVED, true)) {
            return $name;
        }
        $error = Parser::bracketNameError($name);
        if ($error !== null) {
            self::fail($where, "member name $error");
        }

        return $name;
    }

    /** Nome di radice, chiamata, filtro o membro: IDENT [a-z][a-z0-9_]*, non riservato. */
    private static function name(mixed $value, string $where): string
    {
        $name = self::text($value, $where);
        if (preg_match('/^[a-z][a-z0-9_]*$/D', $name) !== 1) {
            self::fail($where, 'must match [a-z][a-z0-9_]*');
        }
        if (in_array($name, self::RESERVED, true)) {
            self::fail($where, "'$name' is a reserved word");
        }

        return $name;
    }

    private static function index(mixed $value, string $where): int
    {
        $index = self::integer($value, $where);
        if ($index < 0) {
            self::fail($where, 'must be >= 0');
        }

        return $index;
    }

    /** @param array<mixed> $data */
    private static function field(array $data, string $path, string $name): mixed
    {
        if (!array_key_exists($name, $data)) {
            self::fail(self::at($path, $name), 'missing field');
        }

        return $data[$name];
    }

    private static function text(mixed $value, string $where): string
    {
        if (!is_string($value)) {
            self::fail($where, 'expected string');
        }

        return $value;
    }

    private static function integer(mixed $value, string $where): int
    {
        if (!is_int($value)) {
            self::fail($where, 'expected int');
        }

        return $value;
    }

    private static function at(string $path, string $field): string
    {
        return $path === '' ? $field : "$path.$field";
    }

    /** @throws InvalidArgumentException */
    private static function fail(string $path, string $message): never
    {
        $text = $path === '' ? $message : "$path: $message";
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
        throw new InvalidArgumentException($text);
    }
}
