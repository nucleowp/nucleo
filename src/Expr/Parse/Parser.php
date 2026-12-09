<?php

declare(strict_types=1);

namespace Nucleo\Expr\Parse;

defined('ABSPATH') || exit;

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
use Nucleo\Expr\ExprError;
use Nucleo\Expr\ExprException;
use Nucleo\Expr\Limits;

/** Parser ricorsivo discendente della grammatica di docs/contracts/expr.md, sezione Grammatica. */
final class Parser
{
    private string $source = '';
    /** @var list<Token> */
    private array $tokens = [];
    private int $pos = 0;
    private int $lastEnd = 0;
    private int $nodes = 0;
    private int $nesting = 0;

    /**
     * @throws ExprException
     */
    public function parse(string $source): Node
    {
        $length = strlen($source);
        if ($length > Limits::MAX_LENGTH) {
            self::fail(
                'expr_too_long',
                sprintf('The expression is longer than %d bytes: split it into smaller parts', Limits::MAX_LENGTH),
                Limits::MAX_LENGTH,
                $length,
            );
        }
        if (!mb_check_encoding($source, 'UTF-8')) {
            self::fail('expr_syntax', 'The expression is not valid UTF-8 text', 0, $length);
        }
        if (trim($source, " \t\n\r") === '') {
            self::fail('expr_syntax', 'Empty expression', 0, $length);
        }

        $this->source = $source;
        $this->tokens = Lexer::tokenize($source);
        $this->pos = 0;
        $this->lastEnd = 0;
        $this->nodes = 0;
        $this->nesting = 0;

        $node = $this->pipe();
        if ($this->peek()->kind !== 'eof') {
            $this->unexpected($this->peek(), 'expected an operator or the end of the expression');
        }

        return $node;
    }

    /** pipe := or ( '|' IDENT ( ':' farg ( ',' farg )* )? )* */
    private function pipe(): Node
    {
        return $this->pipeTail($this->orExpr());
    }

    /** Applica al nodo i filtri che seguono. */
    private function pipeTail(Node $node): Node
    {
        while ($this->isOp('|')) {
            $this->advance();
            $name = $this->peek();
            if ($name->kind !== 'ident') {
                $this->unexpected($name, 'expected a filter name after |');
            }
            $this->advance();
            $filter = (string) $name->value;
            $args = [];
            if ($this->isOp(':')) {
                $this->advance();
                $args[] = $this->farg($filter);
                while ($this->isOp(',')) {
                    $this->advance();
                    $args[] = $this->farg($filter);
                }
            }
            $node = $this->check(new Filter($node, $filter, $args, $node->start, $this->lastEnd));
        }

        return $node;
    }

    /**
     * Elemento di lista, valore di mappa, argomento di funzione: è un'or, non un'espressione.
     * Un filtro qui va tra parentesi: il messaggio indica il `fix` già tra parentesi.
     */
    private function operand(): Node
    {
        $node = $this->orExpr();
        if (!$this->isOp('|')) {
            return $node;
        }
        $pipe = $this->peek();
        $last = $this->filterEnd();
        $fix = '(' . substr($this->source, $node->start, $this->tokens[$last]->end - $node->start) . ')';

        self::fail(
            'expr_syntax',
            'A filter inside a list, a map or a function argument must be in parentheses',
            $pipe->start,
            $pipe->end,
            $fix,
        );
    }

    /** Indice dell'ultimo token del filtro che inizia alla posizione corrente (il '|'), fino a una virgola o a una chiusura. */
    private function filterEnd(): int
    {
        $depth = 0;
        $last = $this->pos;
        for ($i = $this->pos + 1; $this->tokens[$i]->kind !== 'eof'; $i++) {
            $token = $this->tokens[$i];
            if ($token->kind === 'op') {
                if (in_array($token->value, ['(', '[', '{'], true)) {
                    $depth++;
                } elseif (in_array($token->value, [')', ']', '}'], true)) {
                    if ($depth === 0) {
                        break;
                    }
                    $depth--;
                } elseif ($token->value === ',' && $depth === 0) {
                    break;
                }
            }
            $last = $i;
        }

        return $last;
    }

    /** or := and ( 'or' and )* */
    private function orExpr(): Node
    {
        $node = $this->andExpr();
        while ($this->isKeyword('or')) {
            $this->advance();
            $right = $this->andExpr();
            $node = $this->check(new Binary('or', $node, $right, $node->start, $right->end));
        }

        return $node;
    }

    /** and := not ( 'and' not )* */
    private function andExpr(): Node
    {
        $node = $this->notExpr();
        while ($this->isKeyword('and')) {
            $this->advance();
            $right = $this->notExpr();
            $node = $this->check(new Binary('and', $node, $right, $node->start, $right->end));
        }

        return $node;
    }

    /** not := 'not' not | cmp */
    private function notExpr(): Node
    {
        if (!$this->isKeyword('not')) {
            return $this->comparison();
        }
        $not = $this->advance();
        $this->enter($not);
        $operand = $this->notExpr();
        $this->nesting--;

        return $this->check(new Unary('not', $operand, $not->start, $operand->end));
    }

    /** cmp := coalesce ( CMPOP coalesce )?  — non associativo */
    private function comparison(): Node
    {
        $left = $this->coalesce();
        $op = $this->comparisonOperator();
        if ($op === null) {
            return $left;
        }
        $right = $this->coalesce();
        $second = $this->comparisonOperator();
        if ($second !== null) {
            $third = $this->coalesce();
            $a = $this->sliceOf($left);
            $b = $this->sliceOf($right);
            $c = $this->sliceOf($third);
            self::fail(
                'expr_syntax',
                'Comparisons cannot be chained: write the two comparisons joined by and',
                $left->start,
                $third->end,
                "$a $op $b and $b $second $c",
            );
        }

        return $this->check(new Binary($op, $left, $right, $left->start, $right->end));
    }

    private function comparisonOperator(): ?string
    {
        $token = $this->peek();
        if ($token->kind === 'op' && in_array($token->value, ['==', '!=', '<', '<=', '>', '>='], true)) {
            $this->advance();

            return (string) $token->value;
        }
        if ($token->kind === 'keyword' && $token->value === 'in') {
            $this->advance();

            return 'in';
        }
        if ($token->kind === 'keyword' && $token->value === 'not') {
            $next = $this->tokens[$this->pos + 1];
            if ($next->kind === 'keyword' && $next->value === 'in') {
                $this->advance();
                $this->advance();

                return 'not in';
            }
        }

        return null;
    }

    /** coalesce := postfix ( '??' postfix )* */
    private function coalesce(): Node
    {
        $node = $this->postfix();
        while ($this->isOp('??')) {
            $this->advance();
            $right = $this->postfix();
            $node = $this->check(new Binary('??', $node, $right, $node->start, $right->end));
        }

        return $node;
    }

    /**
     * Nome di campo scritto come testo tra [ ]: 1..100 caratteri, niente caratteri di controllo, niente segmento che inizia con '_'.
     * Null se il nome è valido, altrimenti il motivo. Lo usa anche Codec.
     */
    public static function bracketNameError(string $name): ?string
    {
        if (preg_match('/^.{1,100}$/su', $name) !== 1) {
            return 'it must be 1 to 100 characters';
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return 'it cannot contain control characters';
        }
        foreach (explode('.', $name) as $segment) {
            if (str_starts_with($segment, '_')) {
                return "no segment can start with '_'";
            }
        }

        return null;
    }

    /** postfix := primary ( '.' IDENT | '[' INT ']' | '[' '*' ']' | '[' STRING ']' )* */
    private function postfix(): Node
    {
        $node = $this->primary();
        while (true) {
            if ($this->isOp('.')) {
                $this->advance();
                $name = $this->peek();
                if ($name->kind === 'keyword') {
                    self::fail(
                        'expr_syntax',
                        "'{$name->value}' is a reserved word and cannot be a field name",
                        $name->start,
                        $name->end,
                    );
                }
                if ($name->kind !== 'ident') {
                    $this->unexpected($name, 'expected a field name after .');
                }
                $this->advance();
                $node = $this->check(new Member($node, (string) $name->value, $node->start, $name->end));
            } elseif ($this->isOp('[')) {
                $this->advance();
                if ($this->isOp('*')) {
                    $this->advance();
                    $close = $this->expectOp(']');
                    $node = $this->check(new Spread($node, $node->start, $close->end));
                    continue;
                }
                $token = $this->peek();
                if ($token->kind === 'string') {
                    $name = (string) $token->value;
                    $error = self::bracketNameError($name);
                    if ($error !== null) {
                        self::fail(
                            'expr_syntax',
                            "Field name '$name' is not allowed: $error",
                            $token->start,
                            $token->end,
                            "post['field.with.dots']",
                        );
                    }
                    $this->advance();
                    $close = $this->expectOp(']');
                    $node = $this->check(new Member($node, $name, $node->start, $close->end));
                    continue;
                }
                $index = $this->peek();
                if ($index->kind !== 'number') {
                    $this->unexpected($index, 'expected an index such as [0] or [*]');
                }
                $text = substr($this->source, $index->start, $index->end - $index->start);
                if (!is_int($index->value) || str_starts_with($text, '-')) {
                    self::fail(
                        'expr_syntax',
                        "Index must be a whole number of 0 or more, got '$text'",
                        $index->start,
                        $index->end,
                        '[0] or first(...)',
                    );
                }
                $this->advance();
                $close = $this->expectOp(']');
                $node = $this->check(new Index($node, $index->value, $node->start, $close->end));
            } else {
                break;
            }
        }

        return $node;
    }

    /** primary := literal | today | now | list | map | IDENT '(' args ')' | ROOT | '(' expr ')' */
    private function primary(): Node
    {
        $token = $this->peek();
        if (self::isLiteralToken($token, true)) {
            $this->advance();

            return $this->check(new Literal(self::literalValue($token), $token->start, $token->end));
        }
        if ($token->kind === 'keyword' && ($token->value === 'today' || $token->value === 'now')) {
            $this->advance();

            return $this->check(new Keyword((string) $token->value, $token->start, $token->end));
        }
        if ($this->isOp('[')) {
            return $this->listExpr();
        }
        if ($this->isOp('{')) {
            return $this->map(null);
        }
        if ($this->isOp('(')) {
            return $this->parenthesized();
        }
        if ($token->kind === 'ident') {
            $this->advance();
            if ($this->isOp('(')) {
                return $this->call($token);
            }

            return $this->check(new Root((string) $token->value, $token->start, $token->end));
        }

        $this->unexpected($token, 'expected a value');
    }

    private function listExpr(): Node
    {
        $open = $this->advance();
        $this->enter($open);
        $items = [];
        if (!$this->isOp(']')) {
            $items[] = $this->operand();
            while ($this->isOp(',')) {
                $this->advance();
                $items[] = $this->operand();
            }
        }
        $close = $this->expectOp(']');
        $this->nesting--;

        return $this->check(new ListExpr($items, $open->start, $close->end));
    }

    /** Il nodo tra parentesi ha lo span delle parentesi; non è un nodo nuovo, quindi non si ricontano i nodi. */
    private function parenthesized(): Node
    {
        $open = $this->advance();
        $this->enter($open);
        $node = $this->pipe();
        $close = $this->expectOp(')');
        $this->nesting--;

        return self::withSpan($node, $open->start, $close->end);
    }

    private function call(Token $name): Node
    {
        $open = $this->advance();
        $this->enter($open);
        $args = [];
        if (!$this->isOp(')')) {
            $args[] = $this->operand();
            while ($this->isOp(',')) {
                $this->advance();
                $args[] = $this->operand();
            }
        }
        $close = $this->expectOp(')');
        $this->nesting--;

        return $this->check(new Call((string) $name->value, $args, $name->start, $close->end));
    }

    /**
     * Mappa come valore (filter null: valori espressione) o come argomento di un filtro
     * (filter: nome del filtro, valori solo letterali).
     * map := '{' ( STRING ':' value ( ',' STRING ':' value )* )? '}'
     */
    private function map(?string $filter): Node
    {
        $open = $this->advance();
        $this->enter($open);
        $entries = [];
        if (!$this->isOp('}')) {
            while (true) {
                $key = $this->peek();
                if ($key->kind === 'ident') {
                    self::fail(
                        'expr_syntax',
                        "Map keys must be quoted strings: '{$key->value}' is not quoted",
                        $key->start,
                        $key->end,
                        "'{$key->value}'",
                    );
                }
                if ($key->kind !== 'string') {
                    $this->unexpected($key, 'expected a quoted key');
                }
                $this->advance();
                $name = (string) $key->value;
                if (array_key_exists($name, $entries)) {
                    self::fail('expr_syntax', "Duplicate key '$name' in the map", $key->start, $key->end);
                }
                $this->expectOp(':');
                $entries[$name] = $filter === null ? $this->operand() : $this->mapLiteral($filter);
                if (!$this->isOp(',')) {
                    break;
                }
                $this->advance();
            }
        }
        $close = $this->expectOp('}');
        $this->nesting--;

        return $this->check(new MapExpr($entries, $open->start, $close->end));
    }

    /** farg := STRING | NUMBER | 'true' | 'false' | map */
    private function farg(string $filter): Node
    {
        if ($this->isOp('{')) {
            return $this->map($filter);
        }
        $token = $this->peek();
        if (!self::isLiteralToken($token, false)) {
            $this->notLiteral($filter);
        }
        $this->advance();

        return $this->check(new Literal(self::literalValue($token), $token->start, $token->end));
    }

    /** Valore di una mappa argomento di filtro: letterale, anche null. */
    private function mapLiteral(string $filter): Node
    {
        $token = $this->peek();
        if (!self::isLiteralToken($token, true)) {
            $this->notLiteral($filter);
        }
        $this->advance();

        return $this->check(new Literal(self::literalValue($token), $token->start, $token->end));
    }

    /** Un argomento di filtro che non è un letterale: lo legge come espressione per indicarne lo span. */
    private function notLiteral(string $filter): never
    {
        $node = $this->orExpr();
        $text = $this->sliceOf($node);

        if ($node instanceof Literal) {
            // Solo null arriva qui: non è un argomento di filtro, il vuoto è ''.
            self::fail(
                'expr_syntax',
                'Filter arguments cannot be null: write the empty text',
                $node->start,
                $node->end,
                $filter === 'default' ? "''" : null,
            );
        }

        // Liste e mappe non hanno una sostituzione a un solo letterale.
        $fix = null;
        if (!$node instanceof ListExpr && !$node instanceof MapExpr && $filter === 'default') {
            $fix = "$text ?? 'text'";
        }

        self::fail(
            'expr_syntax',
            "Filter arguments must be literals: '$text' is not one",
            $node->start,
            $node->end,
            $fix,
        );
    }

    private function peek(): Token
    {
        return $this->tokens[$this->pos];
    }

    private function advance(): Token
    {
        $token = $this->tokens[$this->pos];
        if ($token->kind !== 'eof') {
            $this->pos++;
            $this->lastEnd = $token->end;
        }

        return $token;
    }

    /** @phpstan-impure legge la posizione corrente, che cambia con advance() */
    private function isOp(string $value): bool
    {
        $token = $this->peek();

        return $token->kind === 'op' && $token->value === $value;
    }

    /** @phpstan-impure legge la posizione corrente, che cambia con advance() */
    private function isKeyword(string $value): bool
    {
        $token = $this->peek();

        return $token->kind === 'keyword' && $token->value === $value;
    }

    private function expectOp(string $value): Token
    {
        if (!$this->isOp($value)) {
            $this->unexpected($this->peek(), "expected '$value'");
        }

        return $this->advance();
    }

    private function unexpected(Token $token, string $expected): never
    {
        if ($token->kind === 'eof') {
            $length = strlen($this->source);
            self::fail('expr_syntax', "Unexpected end of expression: $expected", $length, $length);
        }
        $text = substr($this->source, $token->start, $token->end - $token->start);
        self::fail('expr_syntax', "Unexpected '$text': $expected", $token->start, $token->end);
    }

    private function sliceOf(Node $node): string
    {
        return substr($this->source, $node->start, $node->end - $node->start);
    }

    private function enter(Token $token): void
    {
        $this->nesting++;
        if ($this->nesting > Limits::MAX_DEPTH) {
            self::fail(
                'expr_too_deep',
                sprintf('The expression is nested more than %d levels deep', Limits::MAX_DEPTH),
                $token->start,
                $token->end,
            );
        }
    }

    /** Conta il nodo e controlla i limiti di numero e di profondità. */
    private function check(Node $node): Node
    {
        $this->nodes++;
        if ($this->nodes > Limits::MAX_NODES) {
            self::fail(
                'expr_too_long',
                sprintf('Too many parts in the expression: the limit is %d', Limits::MAX_NODES),
                $node->start,
                $node->end,
            );
        }
        if (self::depth($node) > Limits::MAX_DEPTH) {
            self::fail(
                'expr_too_deep',
                sprintf('The expression is nested more than %d levels deep', Limits::MAX_DEPTH),
                $node->start,
                $node->end,
            );
        }

        return $node;
    }

    /** Stesso nodo con un altro span: i nodi sono readonly. */
    private static function withSpan(Node $node, int $start, int $end): Node
    {
        return match (true) {
            $node instanceof Literal => new Literal($node->value, $start, $end),
            $node instanceof Keyword => new Keyword($node->name, $start, $end),
            $node instanceof Root => new Root($node->name, $start, $end),
            $node instanceof Member => new Member($node->object, $node->name, $start, $end),
            $node instanceof Index => new Index($node->object, $node->index, $start, $end),
            $node instanceof Spread => new Spread($node->object, $start, $end),
            $node instanceof Unary => new Unary($node->op, $node->operand, $start, $end),
            $node instanceof Binary => new Binary($node->op, $node->left, $node->right, $start, $end),
            $node instanceof Call => new Call($node->name, $node->args, $start, $end),
            $node instanceof Filter => new Filter($node->subject, $node->name, $node->args, $start, $end),
            $node instanceof ListExpr => new ListExpr($node->items, $start, $end),
            $node instanceof MapExpr => new MapExpr($node->entries, $start, $end),
            default => $node,
        };
    }

    /** Profondità dell'albero: un letterale vale 1, ogni livello di figli +1. */
    private static function depth(Node $node): int
    {
        if ($node instanceof ListExpr) {
            return 1 + self::deepest($node->items);
        }
        if ($node instanceof MapExpr) {
            return 1 + self::deepest(array_values($node->entries));
        }
        if ($node instanceof Call) {
            return 1 + self::deepest($node->args);
        }
        if ($node instanceof Filter) {
            return 1 + self::deepest([$node->subject, ...$node->args]);
        }
        if ($node instanceof Binary) {
            return 1 + max(self::depth($node->left), self::depth($node->right));
        }
        if ($node instanceof Unary) {
            return 1 + self::depth($node->operand);
        }
        if ($node instanceof Member || $node instanceof Index || $node instanceof Spread) {
            return 1 + self::depth($node->object);
        }

        return 1;
    }

    /** @param list<Node> $nodes */
    private static function deepest(array $nodes): int
    {
        $max = 0;
        foreach ($nodes as $node) {
            $max = max($max, self::depth($node));
        }

        return $max;
    }

    private static function isLiteralToken(Token $token, bool $withNull): bool
    {
        if ($token->kind === 'string' || $token->kind === 'number') {
            return true;
        }
        if ($token->kind !== 'keyword') {
            return false;
        }

        return $token->value === 'true' || $token->value === 'false' || ($withNull && $token->value === 'null');
    }

    private static function literalValue(Token $token): string|int|float|bool|null
    {
        if ($token->kind === 'keyword') {
            return match ($token->value) {
                'true' => true,
                'false' => false,
                default => null,
            };
        }

        return $token->value;
    }

    private static function fail(string $code, string $message, int $start, int $end, ?string $fix = null): never
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
        throw new ExprException(new ExprError($code, $message, $start, $end, $fix));
    }
}
