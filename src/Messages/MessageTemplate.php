<?php

declare(strict_types=1);

namespace Nucleo\Messages;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggi per JSON e WP_Error, escapati da chi li stampa in HTML.

use Nucleo\Expr\DataReader;
use Nucleo\Expr\Entity;
use Nucleo\Expr\ExprException;
use Nucleo\Expr\Library;
use Nucleo\Expr\Parse\Codec;
use Nucleo\Expr\Parse\Parser;
use Nucleo\Expr\Check\TypeChecker;
use Nucleo\Expr\Eval\Builtins;
use Nucleo\Expr\Eval\Evaluator;
use Nucleo\Expr\Eval\Stringify;
use Nucleo\Expr\Scope;
use Nucleo\Expr\Type;

defined('ABSPATH') || exit;

/**
 * Motore dei messaggi (docs/contracts/messages.md): testo con espressioni expr tra graffe, compilato in segmenti.
 * Segmento: stringa letterale; ['v' => nome, 'f' => [[filtro, arg...], ...]] segnaposto con filtri;
 * ['x' => albero Codec] espressione generale, solo lato server.
 */
final class MessageTemplate
{
    /** Funzioni di expr ammesse in un messaggio. */
    public const FUNCTIONS = ['count', 'sum', 'filled', 'empty', 'join', 'first', 'if'];
    /** Filtri ammessi nei messaggi live (grammatica ridotta, valutata anche dal JS). */
    public const LIVE_FILTERS = ['plural', 'default', 'upper', 'lower', 'capitalize', 'truncate', 'template'];
    /** Tipi dei segnaposto. */
    public const TYPES = ['number', 'text'];

    /**
     * @param array<string,string> $placeholders nome → number|text
     * @return list<string|array<string,mixed>>
     * @throws MessageException
     */
    public static function compile(string $text, array $placeholders, bool $live = false): array
    {
        $segments = [];
        $literal = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '\\' && $i + 1 < $length && str_contains('{}\\', $text[$i + 1])) {
                $literal .= $text[++$i];
                continue;
            }
            if ($char === '}') {
                throw new MessageException(
                    'message_syntax',
                    'Unmatched "}" in the message.',
                    'Write \\} for a literal brace.',
                );
            }
            if ($char !== '{') {
                $literal .= $char;
                continue;
            }

            $close = self::closing($text, $i);
            $inner = substr($text, $i + 1, $close - $i - 1);
            $i = $close;
            if (preg_match('/^\s*([a-z][A-Za-z0-9_]*)\s*$/', $inner, $m) === 1) {
                if (!isset($placeholders[$m[1]])) {
                    throw self::undeclared($m[1], $placeholders);
                }
                self::flush($segments, $literal);
                $segments[] = ['v' => $m[1]];
                continue;
            }

            $tree = self::tree($inner);
            self::validate($tree, $placeholders, $inner);
            $chain = self::chain($tree);
            if ($live && ($chain === null || !self::isLiveChain($chain['filters']))) {
                throw new MessageException(
                    'message_live',
                    'Expression beyond the reduced grammar of a live message.',
                    'In live messages: one placeholder with filters among ' . implode(', ', self::LIVE_FILTERS) . '.',
                    self::LIVE_FILTERS,
                );
            }
            self::flush($segments, $literal);
            $segments[] = $chain === null
                ? ['x' => $tree]
                : ($chain['filters'] === []
                    ? ['v' => $chain['name']]
                    : ['v' => $chain['name'], 'f' => $chain['filters']]);
        }
        self::flush($segments, $literal);

        return $segments;
    }

    /**
     * @param list<string|array<string,mixed>> $segments
     * @param array<string,string|int|float|bool|null> $values valori dei segnaposto; un segnaposto assente vale null
     */
    public static function render(array $segments, array $values = []): string
    {
        $reader = self::nullReader();
        $out = '';
        foreach ($segments as $segment) {
            if (is_string($segment)) {
                $out .= $segment;
                continue;
            }
            try {
                $out .= isset($segment['x'])
                    ? self::evaluate($segment['x'], $values, $reader)
                    : self::filtered($segment, $values, $reader);
            } catch (\Throwable) {
                // Un segmento che non si valuta resta vuoto: il resto del messaggio resta.
            }
        }

        return $out;
    }

    /**
     * Testo dei segmenti senza segnaposto, null se ne hanno.
     * @param list<string|array<string,mixed>> $segments
     */
    public static function constant(array $segments): ?string
    {
        $text = '';
        foreach ($segments as $segment) {
            if (!is_string($segment)) {
                return null;
            }
            $text .= $segment;
        }

        return $text;
    }

    /**
     * Valore di un'impostazione di testo di oggi (alias) nella sintassi nuova, con la stessa resa.
     * null se la forma vecchia non si esprime nella sintassi nuova.
     * @param array<string,string> $placeholders
     * @param string $legacy text o count
     */
    public static function fromLegacy(string $text, array $placeholders, string $legacy = 'text'): ?string
    {
        return $legacy === 'count' ? self::legacyCount($text) : self::legacyText($text, $placeholders);
    }

    /**
     * Compila e valuta $source; un testo che non compila torna com'è.
     * @param array<string,string> $placeholders
     * @param array<string,string|int|float|bool|null> $values
     */
    public static function format(string $source, array $placeholders, array $values = []): string
    {
        try {
            $segments = self::compile($source, $placeholders);
        } catch (MessageException) {
            return $source;
        }

        return self::render($segments, $values);
    }

    /**
     * Modello per lo script del blocco (data-template): la forma "{nome}" di oggi se i segmenti sono testo e segnaposto
     * senza filtri e il testo non ha graffe; altrimenti i segmenti in JSON (inizia con "[").
     * @param list<string|array<string,mixed>> $segments
     */
    public static function forScript(array $segments): string
    {
        $plain = '';
        foreach ($segments as $segment) {
            if (is_string($segment)) {
                if (strpbrk($segment, '{}') !== false) {
                    return self::json($segments);
                }
                $plain .= $segment;
            } elseif (isset($segment['v']) && !isset($segment['f'])) {
                $plain .= '{' . $segment['v'] . '}';
            } else {
                return self::json($segments);
            }
        }

        return $plain;
    }

    /** Posizione della graffa di chiusura che corrisponde a quella in $open; le stringhe tra apici non contano. */
    private static function closing(string $text, int $open): int
    {
        $depth = 0;
        $quote = '';
        $length = strlen($text);
        for ($j = $open; $j < $length; $j++) {
            $char = $text[$j];
            if ($quote !== '') {
                if ($char === '\\') {
                    $j++;
                } elseif ($char === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($char === "'" || $char === '"') {
                $quote = $char;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;
                if ($depth === 0) {
                    return $j;
                }
            }
        }

        throw new MessageException(
            'message_syntax',
            'Unmatched "{" in the message.',
            'Write \\{ for a literal brace, or close the expression with }.',
        );
    }

    /**
     * Albero Codec di un'espressione; un errore di sintassi di expr diventa message_syntax.
     * @return array<string,mixed>
     */
    private static function tree(string $inner): array
    {
        try {
            return Codec::toArray((new Parser())->parse($inner));
        } catch (ExprException $e) {
            throw new MessageException('message_syntax', $e->error->message, $e->error->fix ?? '');
        }
    }

    /**
     * Radici dichiarate, funzioni e filtri ammessi, poi i tipi: le radici diventano letterali del loro tipo.
     * @param array<string,mixed> $tree
     * @param array<string,string> $placeholders
     */
    private static function validate(array $tree, array $placeholders, string $source): void
    {
        foreach (self::nodes($tree) as $node) {
            if ($node['k'] === 'root' && !isset($placeholders[$node['name']])) {
                throw self::undeclared($node['name'], $placeholders);
            }
            if ($node['k'] === 'call' && !in_array($node['name'], self::FUNCTIONS, true)) {
                throw new MessageException(
                    'message_function',
                    sprintf('Function "%s" is not allowed in a message.', $node['name']),
                    'Allowed functions: ' . implode(', ', self::FUNCTIONS) . '.',
                    self::FUNCTIONS,
                );
            }
            if ($node['k'] === 'filter' && ($node['name'] === 'date' || !isset(Library::FILTERS[$node['name']]))) {
                throw new MessageException(
                    'message_function',
                    sprintf('Filter "%s" is not allowed in a message.', $node['name']),
                    'The date filter is not allowed in messages.',
                );
            }
        }

        $typed = self::mapRoots($tree, static fn (array $root): array => self::literal(
            $root,
            $placeholders[$root['name']] === 'number' ? 0 : '',
        ));
        $result = (new TypeChecker())->check(Codec::fromArray($typed), self::emptyScope(), $source);
        if (!$result->ok()) {
            $error = $result->errors[0];
            throw new MessageException($error->code, $error->message, $error->fix ?? '');
        }
    }

    /**
     * Catena di filtri su una sola radice con soli argomenti letterali: null se l'espressione è più generale.
     * @param array<string,mixed> $tree
     * @return array{name: string, filters: list<list<mixed>>}|null
     */
    private static function chain(array $tree): ?array
    {
        $filters = [];
        $node = $tree;
        while (($node['k'] ?? null) === 'filter') {
            $args = [];
            foreach ($node['args'] as $arg) {
                if (($arg['k'] ?? null) !== 'lit') {
                    return null;
                }
                $args[] = $arg['v'];
            }
            array_unshift($filters, [$node['name'], ...$args]);
            $node = $node['x'];
        }
        if (($node['k'] ?? null) !== 'root') {
            return null;
        }

        return ['name' => $node['name'], 'filters' => $filters];
    }

    /** @param list<list<mixed>> $filters */
    private static function isLiveChain(array $filters): bool
    {
        foreach ($filters as $filter) {
            if (!in_array($filter[0], self::LIVE_FILTERS, true)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string|array<string,mixed>> $segments */
    private static function json(array $segments): string
    {
        return wp_json_encode($segments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
    }

    /** @param list<string|array<string,mixed>> $segments */
    private static function flush(array &$segments, string &$literal): void
    {
        if ($literal !== '') {
            $segments[] = $literal;
            $literal = '';
        }
    }

    /** @param array<string,string> $placeholders */
    private static function undeclared(string $name, array $placeholders): MessageException
    {
        return new MessageException(
            'message_placeholder',
            sprintf('Placeholder "%s" is not declared.', $name),
            'Placeholders of the message: ' . implode(', ', array_keys($placeholders)) . '.',
            array_keys($placeholders),
        );
    }

    /**
     * Il segnaposto $root come letterale del suo tipo di prova.
     * @param array<string,mixed> $root
     * @return array<string,mixed>
     */
    private static function literal(array $root, mixed $value): array
    {
        return ['k' => 'lit', 's' => $root['s'], 'e' => $root['e'], 'v' => $value];
    }

    /**
     * Sostituisce ogni radice con il risultato di $replace.
     * @param array<string,mixed> $value
     * @return array<string,mixed>
     */
    private static function mapRoots(array $value, callable $replace): array
    {
        if (($value['k'] ?? null) === 'root') {
            return $replace($value);
        }
        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = self::mapRoots($child, $replace);
            }
        }

        return $value;
    }

    /**
     * Tutti i nodi dell'albero (quelli con la chiave 'k').
     * @param array<string,mixed> $value
     * @return list<array<string,mixed>>
     */
    private static function nodes(array $value): array
    {
        $found = isset($value['k']) ? [$value] : [];
        foreach ($value as $child) {
            if (is_array($child)) {
                $found = array_merge($found, self::nodes($child));
            }
        }

        return $found;
    }

    /**
     * @param array<string,mixed> $segment
     * @param array<string,mixed> $values
     */
    private static function filtered(array $segment, array $values, DataReader $reader): string
    {
        $value = $values[$segment['v']] ?? null;
        foreach ($segment['f'] ?? [] as $filter) {
            $name = (string) array_shift($filter);
            $args = array_values($filter);
            $value = Builtins::filter($name, $value, $args, $reader);
        }

        return Stringify::text($value, $reader);
    }

    /**
     * @param array<string,mixed> $tree
     * @param array<string,mixed> $values
     */
    private static function evaluate(array $tree, array $values, DataReader $reader): string
    {
        $bound = self::mapRoots($tree, static fn (array $root): array => self::literal($root, $values[$root['name']] ?? null));

        return Stringify::text(Evaluator::evaluate(Codec::fromArray($bound), $reader), $reader);
    }

    /** Lettore senza dati: i messaggi non leggono il database. */
    private static function nullReader(): DataReader
    {
        return new class implements DataReader {
            public function root(string $name): mixed
            {
                return null;
            }

            public function field(Entity $owner, string $name): mixed
            {
                return null;
            }

            public function referrers(Entity $target, string $postType, string $field): array
            {
                return [];
            }

            public function countReferrers(Entity $target, string $postType, string $field): int
            {
                return 0;
            }

            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable();
            }

            public function param(string $name): ?string
            {
                return null;
            }
        };
    }

    /** Nessuna radice disponibile: dopo la sostituzione non ne restano. */
    private static function emptyScope(): Scope
    {
        return new class implements Scope {
            public function roots(): array
            {
                return [];
            }

            public function root(string $name): ?Type
            {
                return null;
            }

            public function postType(string $postType): ?\Nucleo\Expr\EntitySchema
            {
                return null;
            }
        };
    }

    /**
     * Testo di oggi con {nome} dei segnaposto dichiarati; il resto diventa letterale.
     * @param array<string,string> $placeholders
     */
    private static function legacyText(string $text, array $placeholders): string
    {
        $out = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            if (
                $text[$i] === '{' && preg_match('/\{([a-z][A-Za-z0-9_]*)\}/A', $text, $m, 0, $i) === 1
                && isset($placeholders[$m[1]])
            ) {
                $out .= $m[0];
                $i += strlen($m[0]) - 1;
                continue;
            }
            $out .= in_array($text[$i], ['{', '}', '\\'], true) ? '\\' . $text[$i] : $text[$i];
        }

        return $out;
    }

    /**
     * Resa di CollectionView::fill(…, true, search, remaining) come {count | plural:…} quando le forme sono due.
     * null se una forma usa {search}, {remaining} o {value} letterale.
     */
    private static function legacyCount(string $text): ?string
    {
        $forms = preg_split('/(?<!\\\\)\|/', $text) ?: [$text];
        if (count($forms) !== 2) {
            return self::countPart($text, '{count}', true, false);
        }

        $one = trim($forms[0]);
        $other = trim($forms[1]);
        if (preg_match('/\{(search|remaining|value)\}/', $one . $other) === 1) {
            return null;
        }
        // Come fill: la forma singolare prende il numero davanti solo se la plurale non ha segnaposto.
        $oneText = self::countPart($one, '{value}', !self::hasPlaceholder($other), true);
        $otherText = self::countPart($other, '{value}', true, true);

        return "{count | plural:'" . self::quote($oneText) . "','" . self::quote($otherText) . "'}";
    }

    /**
     * Una forma di fill: {count} e %d diventano $number, %% un %, \| un |; senza segnaposto il numero va davanti.
     * $expr: la forma va in un argomento di expr (le graffe non si escapano, lo fa quote()).
     */
    private static function countPart(string $form, string $number, bool $prefix, bool $expr): string
    {
        $form = str_replace('\\|', '|', $form);
        if (!self::hasPlaceholder($form)) {
            $body = self::literalText(str_replace('%%', '%', $form), $expr);

            return $prefix ? trim($number . ' ' . $body) : $body;
        }

        $parts = preg_split('/(%%|%d|\{count\}|\{search\}|\{remaining\})/', $form, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$form];
        $out = '';
        foreach ($parts as $index => $part) {
            if ($index % 2 === 0) {
                $out .= self::literalText($part, $expr);
                continue;
            }
            $out .= match ($part) {
                '%%' => '%',
                '{search}', '{remaining}' => $part,
                default => $number,
            };
        }

        return $out;
    }

    /** Testo letterale nel modello: graffe e barre rovesciate escapate, salvo dentro un argomento di expr. */
    private static function literalText(string $text, bool $expr): string
    {
        return $expr ? $text : str_replace(['\\', '{', '}'], ['\\\\', '\\{', '\\}'], $text);
    }

    /** Argomento letterale di expr tra apici. */
    private static function quote(string $text): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $text);
    }

    /** Come CollectionView::hasPlaceholder: {count}, {search}, {remaining} o %d non preceduto da un altro %. */
    private static function hasPlaceholder(string $text): bool
    {
        return str_contains($text, '{count}') || str_contains($text, '{search}') || str_contains($text, '{remaining}')
            || preg_match('/(?<!%)(?:%%)*%d/', $text) === 1;
    }
}
