<?php

declare(strict_types=1);

namespace Nucleo\Seo;

defined('ABSPATH') || exit;

use DateTimeInterface;
use Nucleo\Compiler\ExprScopes;
use Nucleo\Expr\Eval\Stringify;
use Nucleo\Expr\ExprException;
use Nucleo\Expr\Wp\Destination;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Expr\Wp\RuntimeContext;

/**
 * meta.seo del documento e del layout: title, description, image e schema, fissi o {expr} valutate a ogni richiesta.
 * Il documento ha la precedenza sul layout; l'espressione della description viene accorciata a 170 caratteri.
 */
final class SeoMeta
{
    private const DESCRIPTION_MAX = 170;

    /** Destinazione dell'espressione di un campo di meta.seo, per la validazione del linguaggio. */
    public static function destination(string $field): Destination
    {
        return $field === 'image'
            ? Destination::for('meta.seo.image.url')
            : Destination::for('meta.seo.' . $field);
    }

    /**
     * meta.seo del documento con le espressioni compilate; le espressioni non valide si tolgono.
     *
     * @param array<string,mixed> $document
     * @return array<string,mixed>
     */
    public static function compile(array $document): array
    {
        $seo = is_array($document['meta']['seo'] ?? null) ? $document['meta']['seo'] : [];

        foreach (['title', 'description', 'image'] as $field) {
            if (!is_array($seo[$field] ?? null) || !is_string($seo[$field]['expr'] ?? null)) {
                continue;
            }
            $compiled = self::compileExpr($seo[$field]['expr'], $document, self::destination($field));
            if ($compiled === null) {
                unset($seo[$field]);
            } else {
                $seo[$field] = $compiled;
            }
        }

        if (is_array($seo['schema'] ?? null)) {
            $seo['schema'] = self::compileTree($seo['schema'], $document);
        }

        return $seo;
    }

    /**
     * Solo title, description e image con espressione, e in schema i nodi che contengono un'espressione.
     *
     * @return array<string,mixed>
     */
    public static function fromLayout(mixed $seo): array
    {
        if (!is_array($seo)) {
            return [];
        }

        $out = [];
        foreach (['title', 'description', 'image'] as $field) {
            if (is_array($seo[$field] ?? null) && is_array($seo[$field]['expr'] ?? null)) {
                $out[$field] = ['expr' => $seo[$field]['expr']];
            }
        }

        if (is_array($seo['schema'] ?? null)) {
            $schema = self::exprNodes($seo['schema']);
            if ($schema !== []) {
                $out['schema'] = $schema;
            }
        }

        return $out;
    }

    /**
     * Valori risolti: quelli del documento, altrimenti quelli del layout. Entrambi gli input sono già compilati.
     *
     * @param array<string,mixed> $document
     * @param array<string,mixed> $layout
     * @return array{title:string,description:string,image:string,schema:list<array<string,mixed>>}
     */
    public static function resolve(array $document, array $layout, RuntimeContext $ctx): array
    {
        $schema = self::resolveSchema($document['schema'] ?? null, $ctx);
        if ($schema === []) {
            $schema = self::resolveSchema($layout['schema'] ?? null, $ctx);
        }

        return [
            'title' => self::firstText($document, $layout, 'title', $ctx),
            'description' => self::firstText($document, $layout, 'description', $ctx),
            'image' => self::firstText($document, $layout, 'image', $ctx),
            'schema' => $schema,
        ];
    }

    /**
     * @param array<string,mixed> $document
     * @return array<string,mixed>|null null se l'espressione non è valida
     */
    private static function compileExpr(string $source, array $document, Destination $dest): ?array
    {
        try {
            $compiled = Expr::service()->compile($source, ExprScopes::root($document), $dest);
        } catch (ExprException) {
            return null;
        }

        return ['expr' => $compiled->ast];
    }

    /**
     * @param array<string,mixed> $node
     * @param array<string,mixed> $document
     * @return array<string,mixed>
     */
    private static function compileTree(array $node, array $document): array
    {
        $out = [];
        foreach ($node as $key => $value) {
            if (is_array($value) && is_string($value['expr'] ?? null)) {
                $compiled = self::compileExpr($value['expr'], $document, self::destination('schema'));
                if ($compiled !== null) {
                    $out[$key] = $compiled;
                }
            } elseif (is_array($value)) {
                $out[$key] = self::compileTree($value, $document);
            } else {
                $out[$key] = $value;
            }
        }

        return array_is_list($node) ? array_values($out) : $out;
    }

    /**
     * Nodi di una lista che contengono un'espressione; un oggetto con espressioni resta intero.
     *
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    private static function exprNodes(array $node): array
    {
        if (!array_is_list($node)) {
            return self::hasExpr($node) ? $node : [];
        }

        return array_values(array_filter($node, static fn (mixed $child): bool => self::hasExpr($child)));
    }

    private static function hasExpr(mixed $node): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (is_array($node['expr'] ?? null)) {
            return true;
        }
        foreach ($node as $child) {
            if (self::hasExpr($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $document
     * @param array<string,mixed> $layout
     */
    private static function firstText(array $document, array $layout, string $field, RuntimeContext $ctx): string
    {
        foreach ([$document[$field] ?? null, $layout[$field] ?? null] as $value) {
            $text = self::text($value, $field, $ctx);
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    private static function text(mixed $value, string $field, RuntimeContext $ctx): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (!is_array($value) || !is_array($value['expr'] ?? null)) {
            return '';
        }

        $text = Expr::service()->text($value['expr'], $ctx);
        if ($field === 'image') {
            return trim($text);
        }

        $text = self::clean($text);
        if ($field === 'description') {
            return self::cut($text);
        }

        return $text;
    }

    /** Testo semplice con gli spazi consecutivi ridotti a uno. */
    private static function clean(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', Stringify::plain($text)) ?? '');
    }

    /** Oltre 170 caratteri: taglio all'ultima parola intera e '…'; senza spazi, taglio secco. */
    private static function cut(string $text): string
    {
        if (mb_strlen($text) <= self::DESCRIPTION_MAX) {
            return $text;
        }

        $head = mb_substr($text, 0, self::DESCRIPTION_MAX - 1);
        $space = mb_strrpos($head, ' ');
        if ($space === false || $space === 0) {
            return mb_substr($text, 0, self::DESCRIPTION_MAX);
        }

        return mb_substr($head, 0, $space) . '…';
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function resolveSchema(mixed $schema, RuntimeContext $ctx): array
    {
        if (!is_array($schema)) {
            return [];
        }

        return array_values(array_filter(self::resolveTree($schema, $ctx), 'is_array'));
    }

    /**
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    private static function resolveTree(array $node, RuntimeContext $ctx): array
    {
        $out = [];
        foreach ($node as $key => $value) {
            if (is_array($value) && is_array($value['expr'] ?? null)) {
                $resolved = self::value($value['expr'], $ctx);
                if ($resolved !== null) {
                    $out[$key] = $resolved;
                }
                continue;
            }
            if (!is_array($value) || !self::hasExpr($value)) {
                $out[$key] = $value;
                continue;
            }
            $child = self::resolveTree($value, $ctx);
            if (!self::onlyAt($child)) {
                $out[$key] = $child;
            }
        }

        return array_is_list($node) ? array_values($out) : $out;
    }

    /**
     * Valore di un {expr} nello schema; null se vuoto.
     *
     * @param array<string,mixed> $ast
     */
    private static function value(array $ast, RuntimeContext $ctx): mixed
    {
        $value = Expr::service()->evaluate($ast, $ctx);
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        if (is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }

        $text = self::clean(Expr::service()->text($ast, $ctx));

        return $text === '' ? null : $text;
    }

    /**
     * Vero se il nodo è vuoto o ha solo chiavi che iniziano con '@', senza '@id' (riferimento da tenere).
     *
     * @param array<mixed> $node
     */
    private static function onlyAt(array $node): bool
    {
        if (array_is_list($node)) {
            return $node === [];
        }
        if (array_key_exists('@id', $node)) {
            return false;
        }
        foreach (array_keys($node) as $key) {
            if (!is_string($key) || !str_starts_with($key, '@')) {
                return false;
            }
        }

        return true;
    }
}
