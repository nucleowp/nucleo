<?php

declare(strict_types=1);

namespace Nucleo\Expr\Check;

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
use Nucleo\Expr\Library;
use Nucleo\Expr\Limits;
use Nucleo\Expr\Scope;
use Nucleo\Expr\Type;
use Nucleo\Expr\TypeKind;

defined('ABSPATH') || exit;

/**
 * Controllo dei tipi di un'espressione. Non lancia: restituisce tipo ed errori. Vedi docs/contracts/expr.md, sezioni Radici, Funzioni e filtri, Errori.
 */
final class TypeChecker
{
    /** Tipi con campi, letti con il punto. */
    private const ENTITY_KINDS = [TypeKind::Ref, TypeKind::Term, TypeKind::User, TypeKind::Image, TypeKind::File, TypeKind::Row];

    private Scope $scope;

    /** @var list<ExprError> */
    private array $errors = [];

    /** @var array<int,int> Salti fatti per arrivare a ogni nodo, per spl_object_id: il valore porta con sé i salti. */
    private array $hops = [];

    /** Sorgente testuale dell'espressione, per trovare il nome di un filtro; vuoto se non disponibile. */
    private string $source = '';

    public function check(Node $node, Scope $scope, string $source = ''): CheckResult
    {
        $this->scope = $scope;
        $this->source = $source;
        $this->errors = [];
        $this->hops = [];

        $type = $this->infer($node);
        $errors = $this->errors;
        $this->errors = [];
        usort($errors, static fn (ExprError $a, ExprError $b): int => $a->start <=> $b->start);

        return new CheckResult($type, $errors);
    }

    /** Tipo del nodo usato come valore; registra gli errori e i salti del nodo. */
    private function infer(Node $node): Type
    {
        if ($node instanceof Literal) {
            return Type::of($this->literalKind($node->value));
        }
        if ($node instanceof Keyword) {
            return Type::of($node->name === 'today' ? TypeKind::Date : TypeKind::DateTime);
        }
        if ($node instanceof MapExpr) {
            $hops = 0;
            foreach ($node->entries as $entry) {
                $this->infer($entry);
                $hops = max($hops, $this->hopsOf($entry));
            }
            $this->setHops($node, $hops);

            return Type::of(TypeKind::Map);
        }
        if ($node instanceof ListExpr) {
            return $this->listOf($node);
        }
        if ($node instanceof Root) {
            return $this->root($node);
        }
        if ($node instanceof Member || $node instanceof Index || $node instanceof Spread) {
            return $this->path($node);
        }
        if ($node instanceof Unary) {
            $this->boolean($node->operand);

            return Type::of(TypeKind::Boolean);
        }
        if ($node instanceof Binary) {
            return $this->binary($node);
        }
        if ($node instanceof Call) {
            return $this->call($node);
        }
        if ($node instanceof Filter) {
            return $this->filter($node);
        }

        return Type::of(TypeKind::Any);
    }

    private function setHops(Node $node, int $hops): void
    {
        $this->hops[spl_object_id($node)] = $hops;
    }

    private function hopsOf(Node $node): int
    {
        return $this->hops[spl_object_id($node)] ?? 0;
    }

    private function literalKind(string|int|float|bool|null $value): TypeKind
    {
        return match (true) {
            is_string($value) => TypeKind::Text,
            is_int($value), is_float($value) => TypeKind::Number,
            is_bool($value) => TypeKind::Boolean,
            default => TypeKind::Null,
        };
    }

    /**
     * Lista letterale: tipo comune degli elementi non nulli; elementi di tipi diversi o nessuno → list<any>.
     * Entità di schemi diversi: lo schema dell'elemento è CommonSchema, con i soli campi comuni.
     */
    private function listOf(ListExpr $node): Type
    {
        $items = [];
        $hops = 0;
        foreach ($node->items as $element) {
            $type = $this->infer($element);
            $hops = max($hops, $this->hopsOf($element));
            if ($type->kind !== TypeKind::Null) {
                $items[] = $type;
            }
        }
        $this->setHops($node, $hops);

        if ($items === []) {
            return Type::list(Type::of(TypeKind::Any));
        }

        if ($this->mixesEntity($node, $items)) {
            return Type::list(Type::of(TypeKind::Any));
        }

        $kind = $items[0]->kind;
        foreach ($items as $type) {
            if ($type->kind !== $kind) {
                return Type::list(Type::of(TypeKind::Any));
            }
        }

        if (!in_array($kind, self::ENTITY_KINDS, true)) {
            return Type::list($items[0]);
        }

        return Type::list($this->sharedEntity($kind, $items));
    }

    /**
     * Un'entità mescolata con un tipo diverso nella stessa lista è un errore sulla lista. Anche un Any conta come tipo diverso: un valore di tipo ignoto non è un'entità.
     *
     * @param list<Type> $items
     */
    private function mixesEntity(ListExpr $node, array $items): bool
    {
        $known = $items;

        $entity = null;
        foreach ($known as $type) {
            if (in_array($type->kind, self::ENTITY_KINDS, true)) {
                $entity = $type;
                break;
            }
        }
        if ($entity === null) {
            return false;
        }

        foreach ($known as $type) {
            if ($type->kind !== $entity->kind) {
                $this->errors[] = new ExprError(
                    'expr_type',
                    sprintf('a list cannot mix %s and %s', $entity->name(), $type->name()),
                    $node->start,
                    $node->end,
                    'use a list of one kind, e.g. [post.author]',
                );

                return true;
            }
        }

        return false;
    }

    /** @param list<Type> $items */
    private function sharedEntity(TypeKind $kind, array $items): Type
    {
        $schemas = [];
        foreach ($items as $type) {
            if ($type->schema === null) {
                return Type::of($kind);
            }
            $schemas[] = $type->schema;
        }

        $first = $schemas[0];
        foreach ($schemas as $schema) {
            if ($schema !== $first) {
                return Type::of($kind, new CommonSchema($schemas));
            }
        }

        return Type::of($kind, $first);
    }

    private function root(Root $node): Type
    {
        $name = $node->name;
        if (!in_array($name, Library::ROOTS, true)) {
            $this->errors[] = new ExprError(
                'expr_unknown_root',
                sprintf("Unknown root '%s'", $name),
                $node->start,
                $node->end,
                Suggest::closest($name, Library::ROOTS),
            );

            return Type::of(TypeKind::Any);
        }

        $available = $this->scope->roots();
        $type = in_array($name, $available, true) ? $this->scope->root($name) : null;
        if ($type !== null) {
            return $type;
        }

        $this->errors[] = new ExprError(
            'expr_root_unavailable',
            self::unavailableMessage($name),
            $node->start,
            $node->end,
            $available === [] ? null : implode(', ', $available),
        );

        return Type::of(TypeKind::Any);
    }

    private static function unavailableMessage(string $name): string
    {
        return match ($name) {
            'item' => 'item is only available inside nc/query, nc/collection or a repeater',
            'param' => 'param is only available inside a section',
            'form' => 'form is only available in nc/native-form field conditions',
            default => sprintf('%s is not available here', $name),
        };
    }

    /** Valore di un percorso (radice, membri, indici, [*]). Il post.field e il post.tax nudi non sono valori. */
    private function path(Node $node): Type
    {
        $state = $this->walk($node);

        if (
            $node instanceof Member
            && ($node->name === 'field' || $node->name === 'tax')
            && $node->object instanceof Root
            && $node->object->name === 'post'
            && $state['type']->kind === TypeKind::Row
        ) {
            $container = $node->name === 'tax' ? 'taxonomies' : 'model fields';
            $this->errors[] = new ExprError(
                'expr_type',
                sprintf('post.%s is the container of the %s: read one of them as post.%s.<name>', $node->name, $container, $node->name),
                $node->start,
                $node->end,
                sprintf('post.%s.<name>', $node->name),
            );

            return Type::of(TypeKind::Any);
        }

        return $state['type'];
    }

    /**
     * Stato di un percorso: tipo del valore e, dopo un [*], il tipo di ciascun elemento.
     * I passi che seguono un [*] si applicano a ogni elemento. I salti del percorso restano sul nodo, letti con hopsOf.
     *
     * @return array{type: Type, element: ?Type}
     */
    private function walk(Node $node): array
    {
        if ($node instanceof Member) {
            return $this->member($node, $this->walk($node->object));
        }
        if ($node instanceof Index) {
            return $this->index($node, $this->walk($node->object));
        }
        if ($node instanceof Spread) {
            return $this->spread($node, $this->walk($node->object));
        }

        return [
            'type' => $this->infer($node),
            'element' => null,
        ];
    }

    /**
     * @param array{type: Type, element: ?Type} $base
     * @return array{type: Type, element: ?Type}
     */
    private function member(Member $node, array $base): array
    {
        $object = $base['element'] ?? $base['type'];
        $objectPath = $this->pathOf($node->object);

        if ($object->isList()) {
            $this->errors[] = new ExprError(
                'expr_type',
                sprintf('%s is a list: read its items with %s[0].%s or %s[*].%s', $objectPath, $objectPath, $node->name, $objectPath, $node->name),
                $node->start,
                $node->end,
                sprintf('%s[0].%s or %s[*].%s', $objectPath, $node->name, $objectPath, $node->name),
            );

            return $this->failed();
        }

        $field = $this->field($node, $object, $objectPath, $this->hopsOf($node->object));
        if ($field === null) {
            return $this->failed();
        }

        $this->setHops($node, $field['hops']);

        return $this->after($base, $field['type']);
    }

    /**
     * Stato dopo un passo. Dentro un [*] il valore è calcolato per elemento e poi appiattito di un livello:
     * list<V> resta list<V>, altrimenti diventa list<U>.
     *
     * @param array{type: Type, element: ?Type} $base
     * @return array{type: Type, element: ?Type}
     */
    private function after(array $base, Type $value): array
    {
        if ($base['element'] === null) {
            return ['type' => $value, 'element' => null];
        }

        return ['type' => $value->isList() ? $value : Type::list($value), 'element' => $value];
    }

    /**
     * Campo di un valore non lista; null se c'è un errore, già registrato.
     *
     * @return array{type: Type, hops: int}|null
     */
    private function field(Member $node, Type $object, string $objectPath, int $hops): ?array
    {
        if ($object->kind === TypeKind::Any) {
            return ['type' => Type::of(TypeKind::Any), 'hops' => $hops];
        }

        if (!in_array($object->kind, self::ENTITY_KINDS, true)) {
            $this->errors[] = new ExprError(
                'expr_type',
                sprintf('%s is %s, which has no fields', $objectPath, $object->name()),
                $node->start,
                $node->end,
            );

            return null;
        }

        $name = $node->name;
        $schema = $object->schema;
        if ($schema === null) {
            $this->errors[] = new ExprError(
                'expr_unknown_field',
                sprintf('fields of %s are not known', $objectPath),
                $node->end - strlen($name),
                $node->end,
            );

            return null;
        }

        $info = $schema->field($name);
        if ($info === null) {
            $names = $schema->fieldNames();
            $closest = Suggest::closest($name, $names);
            $message = sprintf("%s has no field '%s'", $objectPath, $name);
            if ($closest === null && $names !== []) {
                $message .= '. Fields: ' . implode(', ', array_slice($names, 0, 10));
            }

            $this->errors[] = new ExprError(
                'expr_unknown_field',
                $message,
                $node->end - strlen($name),
                $node->end,
                $closest !== null ? $objectPath . '.' . $closest : null,
            );

            return null;
        }

        if ($info->hop) {
            $hops++;
            if ($hops > Limits::MAX_HOPS) {
                $this->errors[] = new ExprError(
                    'expr_hops',
                    sprintf('%s.%s is relation number %d: an expression can follow at most %d', $objectPath, $name, $hops, Limits::MAX_HOPS),
                    $node->start,
                    $node->end,
                );

                return null;
            }
        }

        return ['type' => $info->type, 'hops' => $hops];
    }

    /**
     * @param array{type: Type, element: ?Type} $base
     * @return array{type: Type, element: ?Type}
     */
    private function index(Index $node, array $base): array
    {
        $object = $base['element'] ?? $base['type'];
        $objectPath = $this->pathOf($node->object);

        $this->setHops($node, $this->hopsOf($node->object));

        if ($object->kind === TypeKind::Any) {
            return $this->after($base, Type::of(TypeKind::Any));
        }

        if (!$object->isList()) {
            $this->errors[] = new ExprError(
                'expr_type',
                sprintf('%s is %s, which cannot be indexed', $objectPath, $object->name()),
                $node->start,
                $node->end,
            );

            return $this->failed();
        }

        return $this->after($base, $object->item ?? Type::of(TypeKind::Any));
    }

    /**
     * @param array{type: Type, element: ?Type} $base
     * @return array{type: Type, element: ?Type}
     */
    private function spread(Spread $node, array $base): array
    {
        $object = $base['element'] ?? $base['type'];
        $objectPath = $this->pathOf($node->object);

        if ($object->kind !== TypeKind::Any && !$object->isList()) {
            $this->errors[] = new ExprError(
                'expr_type',
                sprintf('%s is %s, and [*] needs a list', $objectPath, $object->name()),
                $node->start,
                $node->end,
            );

            return $this->failed();
        }

        $this->setHops($node, $this->hopsOf($node->object));

        // Gli elementi sono gli item della lista; il valore è la lista di questi elementi.
        $item = $object->isList() ? ($object->item ?? Type::of(TypeKind::Any)) : Type::of(TypeKind::Any);

        return ['type' => $item->isList() ? $item : Type::list($item), 'element' => $item];
    }

    /**
     * Stato dopo un errore: tipo Any, così un solo errore non ne produce altri a valle.
     *
     * @return array{type: Type, element: ?Type}
     */
    private function failed(): array
    {
        return ['type' => Type::of(TypeKind::Any), 'element' => null];
    }

    /** Percorso come testo, per i messaggi e le correzioni. */
    private function pathOf(Node $node): string
    {
        return match (true) {
            $node instanceof Root => $node->name,
            $node instanceof Member => $this->pathOf($node->object) . '.' . $node->name,
            $node instanceof Index => $this->pathOf($node->object) . '[' . $node->index . ']',
            $node instanceof Spread => $this->pathOf($node->object) . '[*]',
            $node instanceof Call => $node->name . '(...)',
            default => '(expression)',
        };
    }

    /** Correzione per un operando booleano che è un percorso. */
    private function filledFix(Node $operand): ?string
    {
        if ($operand instanceof Member || $operand instanceof Index || $operand instanceof Spread || $operand instanceof Root) {
            return 'filled(' . $this->pathOf($operand) . ')';
        }

        return null;
    }

    private function boolean(Node $operand): void
    {
        $type = $this->infer($operand);
        if (Types::assignable($type, Type::of(TypeKind::Boolean))) {
            return;
        }

        $this->errors[] = new ExprError(
            'expr_type',
            sprintf('expected a boolean, got %s', $type->name()),
            $operand->start,
            $operand->end,
            $this->filledFix($operand),
        );
    }

    private function binary(Binary $node): Type
    {
        if ($node->op === 'and' || $node->op === 'or') {
            $this->boolean($node->left);
            $this->boolean($node->right);

            return Type::of(TypeKind::Boolean);
        }

        $left = $this->infer($node->left);
        $right = $this->infer($node->right);

        if ($node->op === '??') {
            $this->setHops($node, max($this->hopsOf($node->left), $this->hopsOf($node->right)));

            return $this->coalesce($node, $left, $right);
        }
        if ($node->op === 'in' || $node->op === 'not in') {
            return $this->membership($node, $left, $right);
        }
        if (($node->op === '==' || $node->op === '!=') && self::listAgainstScalar($left, $right)) {
            $this->errors[] = $this->listEqualityError($node, $left, $right);

            return Type::of(TypeKind::Any);
        }

        $ordered = in_array($node->op, ['<', '<=', '>', '>='], true);
        $ok = $ordered ? Types::ordered($left, $right) : Types::comparable($left, $right);
        if (!$ok) {
            $this->errors[] = $this->compareError($node, $left, $right, $node->left, $node->right);

            return Type::of(TypeKind::Any);
        }

        return Type::of(TypeKind::Boolean);
    }

    private function coalesce(Binary $node, Type $left, Type $right): Type
    {
        if ($left->kind === TypeKind::Null) {
            return $right;
        }
        // Un'entità con un Any non diventa Any: il lato entità resta, con il suo schema.
        if (in_array($left->kind, self::ENTITY_KINDS, true) && $right->kind === TypeKind::Any) {
            return $left;
        }
        if (in_array($right->kind, self::ENTITY_KINDS, true) && $left->kind === TypeKind::Any) {
            return $right;
        }
        if (Types::assignable($right, $left)) {
            return $left;
        }
        if (Types::assignable($left, $right)) {
            return $right;
        }

        $this->errors[] = new ExprError(
            'expr_type',
            sprintf("'??' cannot join %s and %s", $left->name(), $right->name()),
            $node->start,
            $node->end,
        );

        return Type::of(TypeKind::Any);
    }

    private function membership(Binary $node, Type $left, Type $right): Type
    {
        if ($right->kind !== TypeKind::Any && !$right->isList()) {
            $this->errors[] = new ExprError(
                'expr_type',
                sprintf("'%s' needs a list on the right, got %s", $node->op, $right->name()),
                $node->right->start,
                $node->right->end,
                '[...]',
            );

            return Type::of(TypeKind::Any);
        }

        $item = $right->item;
        if ($item !== null && !Types::comparable($left, $item)) {
            $this->errors[] = $this->compareError($node, $left, $item);

            return Type::of(TypeKind::Any);
        }

        return Type::of(TypeKind::Boolean);
    }

    /** Vero se un lato è una lista e l'altro un valore non lista; Any e Null non contano. */
    private static function listAgainstScalar(Type $left, Type $right): bool
    {
        if (self::isWildcard($left) || self::isWildcard($right)) {
            return false;
        }

        return $left->isList() !== $right->isList();
    }

    private static function isWildcard(Type $type): bool
    {
        return $type->kind === TypeKind::Any || $type->kind === TypeKind::Null;
    }

    /** Lista contro valore con == o !=: la correzione è il valore con `in` davanti alla lista, dai testi del sorgente. */
    private function listEqualityError(Binary $node, Type $left, Type $right): ExprError
    {
        $message = sprintf('cannot compare %s with %s', $left->name(), $right->name());
        $listNode = $left->isList() ? $node->left : $node->right;
        $scalarNode = $left->isList() ? $node->right : $node->left;
        $fix = $this->source === '' ? null : sprintf('%s in %s', $this->sourceOf($scalarNode), $this->sourceOf($listNode));

        return new ExprError('expr_type', $message, $node->start, $node->end, $fix);
    }

    private function sourceOf(Node $node): string
    {
        return substr($this->source, $node->start, $node->end - $node->start);
    }

    /** Errore di confronto; con un numero contro un letterale testo numerico, la correzione è il numero senza apici. */
    private function compareError(Binary $node, Type $left, Type $right, ?Node $leftNode = null, ?Node $rightNode = null): ExprError
    {
        $message = sprintf('cannot compare %s with %s', $left->name(), $right->name());

        if ($left->kind === TypeKind::Number && $rightNode instanceof Literal && is_string($rightNode->value) && is_numeric($rightNode->value)) {
            return new ExprError('expr_type', $message, $rightNode->start, $rightNode->end, $rightNode->value);
        }
        if ($right->kind === TypeKind::Number && $leftNode instanceof Literal && is_string($leftNode->value) && is_numeric($leftNode->value)) {
            return new ExprError('expr_type', $message, $leftNode->start, $leftNode->end, $leftNode->value);
        }

        return new ExprError('expr_type', $message, $node->start, $node->end);
    }

    private function call(Call $node): Type
    {
        $types = [];
        foreach ($node->args as $arg) {
            $types[] = $this->infer($arg);
        }

        if (!array_key_exists($node->name, Library::FUNCTIONS)) {
            $this->errors[] = new ExprError(
                'expr_unknown_function',
                sprintf("Unknown function '%s'", $node->name),
                $node->start,
                $node->start + strlen($node->name),
                Suggest::closest($node->name, array_keys(Library::FUNCTIONS)),
            );

            return Type::of(TypeKind::Any);
        }

        [$type, $errors] = Signatures::check($node->name, Library::FUNCTIONS[$node->name], $node, $node->args, $types, 'function', $node->start);
        if ($errors !== []) {
            array_push($this->errors, ...$errors);

            return Type::of(TypeKind::Any);
        }

        if ($node->name === 'meta') {
            return $this->meta($node, $types[0]);
        }
        if ($node->name === 'refs') {
            return $this->refs($node, $types);
        }
        if ($node->name === 'first') {
            $this->setHops($node, $this->hopsOf($node->args[0]));
        }
        if ($node->name === 'if') {
            return self::branchType($types[1], $types[2] ?? Type::of(TypeKind::Null));
        }

        return $type;
    }

    /** if(c, a, b): il tipo dei due rami; null o un ramo assente lasciano l'altro, rami diversi danno Any. */
    private static function branchType(Type $then, Type $else): Type
    {
        if ($else->kind === TypeKind::Null) {
            return $then;
        }
        if ($then->kind === TypeKind::Null || $then->name() === $else->name()) {
            return $else;
        }

        return Type::of(TypeKind::Any);
    }

    /**
     * refs('<tipo>.<campo>'): il campo deve essere una relazione verso un Ref. Il risultato porta un salto.
     *
     * @param list<Type> $types
     */
    private function refs(Call $node, array $types): Type
    {
        $arg = $node->args[0];
        if (!$arg instanceof Literal || !is_string($arg->value)) {
            $this->errors[] = new ExprError(
                'expr_filter_arg',
                'refs expects a string literal \'<type>.<field>\'',
                $arg->start,
                $arg->end,
                "'<type>.<field>'",
            );

            return Type::of(TypeKind::Any);
        }

        $parts = explode('.', $arg->value);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            $this->errors[] = new ExprError(
                'expr_filter_arg',
                sprintf("refs expects a string '<type>.<field>', got '%s'", $arg->value),
                $arg->start,
                $arg->end,
                "'<type>.<field>'",
            );

            return Type::of(TypeKind::Any);
        }

        [$postType, $fieldName] = $parts;
        $schema = $this->scope->postType($postType);
        if ($schema === null) {
            $this->errors[] = new ExprError(
                'expr_unknown_field',
                sprintf("post type '%s' does not exist", $postType),
                $arg->start,
                $arg->end,
            );

            return Type::of(TypeKind::Any);
        }

        $info = $schema->field($fieldName);
        if ($info === null) {
            $names = $schema->fieldNames();
            $closest = Suggest::closest($fieldName, $names);
            $message = sprintf("post type '%s' has no field '%s'", $postType, $fieldName);
            if ($closest === null && $names !== []) {
                $message .= '. Fields: ' . implode(', ', array_slice($names, 0, 10));
            }

            $this->errors[] = new ExprError(
                'expr_unknown_field',
                $message,
                $arg->start,
                $arg->end,
                $closest !== null ? sprintf("'%s.%s'", $postType, $closest) : null,
            );

            return Type::of(TypeKind::Any);
        }

        $target = $info->type;
        $isRelation = $target->kind === TypeKind::Ref || ($target->isList() && $target->item?->kind === TypeKind::Ref);
        if (!$isRelation) {
            $this->errors[] = new ExprError(
                'expr_type',
                sprintf("refs needs a relation field, '%s.%s' is %s", $postType, $fieldName, $target->name()),
                $arg->start,
                $arg->end,
            );

            return Type::of(TypeKind::Any);
        }

        // Il secondo argomento, se c'è, è il contenuto di cui contare i riferimenti: deve essere un Ref e porta i suoi salti.
        $hops = 1;
        if (isset($node->args[1])) {
            if ($types[1]->kind !== TypeKind::Ref) {
                $this->errors[] = new ExprError(
                    'expr_type',
                    sprintf('refs second argument must be a Ref, got %s', $types[1]->name()),
                    $node->args[1]->start,
                    $node->args[1]->end,
                );

                return Type::of(TypeKind::Any);
            }
            $hops += $this->hopsOf($node->args[1]);
        }
        $this->setHops($node, $hops);

        return Type::list(Type::of(TypeKind::Ref, $schema));
    }

    /** meta(<proprietario>, '<chiave>'): il proprietario è Ref o User, la chiave un letterale registrato nello schema come meta:<chiave>. Tipo Any. */
    private function meta(Call $node, Type $owner): Type
    {
        $ownerNode = $node->args[0];
        if ($owner->kind !== TypeKind::Ref && $owner->kind !== TypeKind::User) {
            $this->errors[] = new ExprError(
                'expr_type',
                sprintf('meta needs a Ref or a User as owner, got %s', $owner->name()),
                $ownerNode->start,
                $ownerNode->end,
            );

            return Type::of(TypeKind::Any);
        }

        $key = $node->args[1];
        if (!$key instanceof Literal || !is_string($key->value)) {
            $this->errors[] = new ExprError(
                'expr_filter_arg',
                'meta expects a string literal as key',
                $key->start,
                $key->end,
                "'<key>'",
            );

            return Type::of(TypeKind::Any);
        }

        if ($owner->schema?->field('meta:' . $key->value) === null) {
            $this->errors[] = new ExprError(
                'expr_unknown_field',
                sprintf("meta key '%s' is not registered or not readable", $key->value),
                $key->start,
                $key->end,
            );

            return Type::of(TypeKind::Any);
        }

        $this->setHops($node, $this->hopsOf($ownerNode));

        return Type::of(TypeKind::Any);
    }

    /** Offset del nome del filtro: dopo il soggetto, saltati spazi e '|'. Senza sorgente, l'inizio del nodo. */
    private function filterNameStart(Filter $node): int
    {
        if ($this->source === '') {
            return $node->start;
        }

        $pos = $node->subject->end;
        while ($pos < strlen($this->source) && in_array($this->source[$pos], [' ', '|'], true)) {
            $pos++;
        }

        return $pos;
    }

    private function filter(Filter $node): Type
    {
        $types = [$this->infer($node->subject)];
        $this->setHops($node, $this->hopsOf($node->subject));
        foreach ($node->args as $arg) {
            $types[] = $this->infer($arg);
        }

        $nameStart = $this->filterNameStart($node);
        if (!array_key_exists($node->name, Library::FILTERS)) {
            if ($this->source !== '') {
                [$start, $end] = [$nameStart, $nameStart + strlen($node->name)];
            } elseif ($node->args === []) {
                // Senza il sorgente il nome si trova solo se il filtro non ha argomenti: allora è l'ultimo token del nodo.
                [$start, $end] = [$node->end - strlen($node->name), $node->end];
            } else {
                [$start, $end] = [$node->start, $node->end];
            }

            $this->errors[] = new ExprError(
                'expr_unknown_filter',
                sprintf("Unknown filter '%s'", $node->name),
                $start,
                $end,
                Suggest::closest($node->name, array_keys(Library::FILTERS)),
            );

            return Type::of(TypeKind::Any);
        }

        [$type, $errors] = Signatures::check($node->name, Library::FILTERS[$node->name], $node, [$node->subject, ...$node->args], $types, 'filter', $nameStart);
        if ($errors !== []) {
            array_push($this->errors, ...$errors);

            return Type::of(TypeKind::Any);
        }

        return $type;
    }
}
