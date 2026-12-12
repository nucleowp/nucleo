<?php

declare(strict_types=1);

namespace Nucleo\Css\Sheet;

defined('ABSPATH') || exit;

/**
 * Analisi di sicurezza del foglio di stile scritto da un agente e servito ai visitatori. Lavora sui token di Tokenizer:
 * prima costruisce un albero di gruppi ( [ { e function, poi una discesa ricorsiva su regole, at-rule, dichiarazioni e
 * valori. Nessuna regex sul testo intero. Il foglio in output nasce solo se non ci sono errori.
 *
 * I nodi sono array { i: indice del token, kids: figli o null se foglia }. Il tipo ricorsivo non è risolvibile per
 * PHPStan, quindi i figli sono dichiarati come list<array<mixed>> e letti con i controlli di is().
 *
 * @phpstan-type Node array{i: int, kids: list<array<mixed>>|null}
 */
final class Analyzer
{
    private const MAX_ERRORS = 50;

    /** Contesti del parser: che cosa può contenere il blocco in analisi. */
    private const ROOT = 'root';
    private const STYLE = 'style';
    private const KEYFRAMES = 'keyframes';
    private const KEYFRAME = 'keyframe';
    private const FONT = 'font';

    private const ALLOWED_AT = ['media', 'container', 'supports', 'keyframes', 'layer', 'font-face'];
    private const FORBIDDEN_AT = ['import', 'charset', 'namespace'];
    private const FORBIDDEN_FUNCTIONS = ['expression', 'javascript', 'vbscript', 'element', '-moz-element', 'paint'];
    private const FORBIDDEN_PROPERTIES = ['behavior', '-moz-binding'];
    /** Funzioni che possono contenere stringhe nude nei valori; le altre le rifiutano. */
    private const STRING_FUNCTIONS = ['url', 'src', 'format', 'tech', 'counter', 'counters', 'attr', 'var', 'env', 'local'];
    /** Funzioni in cui var() ed env() non possono stare come figli diretti: possono costruire url da stringhe. */
    private const RESTRICTED_PARTS = ['image', 'fade', 'canvas', 'element', 'paint'];
    private const RESTRICTED_PREFIXES = ['-webkit-', '-moz-', '-o-', '-ms-'];
    private const FONT_FUNCTIONS = ['format', 'tech'];
    private const FONT_EXTENSIONS = ['woff2', 'woff', 'ttf', 'otf'];
    private const FONT_DESCRIPTORS = [
        'font-family', 'src', 'font-style', 'font-weight', 'font-stretch', 'font-display', 'unicode-range',
        'font-feature-settings', 'font-variation-settings', 'ascent-override', 'descent-override',
        'line-gap-override', 'size-adjust',
    ];
    /** Token che aprono un gruppo, con il tipo del token che lo chiude. */
    private const OPENERS = [
        Token::FUNCTION => Token::RPAREN,
        Token::LPAREN => Token::RPAREN,
        Token::LBRACKET => Token::RBRACKET,
        Token::LBRACE => Token::RBRACE,
    ];
    private const CLOSERS = [Token::RPAREN, Token::RBRACKET, Token::RBRACE];
    /** Token che la struttura ignora: chiusure spurie (già segnalate) e delimitatori HTML (già segnalati). */
    private const IGNORED = [Token::RPAREN, Token::RBRACKET, Token::RBRACE, Token::CDO, Token::CDC];
    /** Token che, se seguono un ident senza spazi, formerebbero un nome o una funzione spezzati da un commento. */
    private const NAME_CONTINUATION = [Token::IDENT, Token::FUNCTION, Token::LPAREN, Token::URL, Token::AT_KEYWORD, Token::HASH];

    /** @var (callable(string, bool): ?string)|null */
    private $resolve;
    /** @var list<Token> */
    private array $tokens = [];
    /** @var list<SheetError> */
    private array $errors = [];
    /** @var array<string,string> */
    private array $classes = [];
    /** @var array<string,string> */
    private array $media = [];
    /** Sostituzioni per indice di token: url(media:<file>) diventa l'url risolto. */
    /** @var array<int,string> */
    private array $replace = [];

    /** @param (callable(string, bool): ?string)|null $resolve file, font: url in output, o null se il file non esiste */
    public function __construct(?callable $resolve = null)
    {
        $this->resolve = $resolve;
    }

    public function analyze(string $css): SheetResult
    {
        $this->tokens = [];
        $this->errors = [];
        $this->classes = [];
        $this->media = [];
        $this->replace = [];
        if (preg_match('//u', $css) !== 1) {
            $this->errorAt(1, 1, 'invalid_utf8', __('The stylesheet is not valid UTF-8', 'nucleo'));
            return $this->result('');
        }
        $nul = strpos($css, "\0");
        if ($nul !== false) {
            [$line, $column] = self::positionOf($css, $nul);
            $this->errorAt($line, $column, 'null_byte', __('The stylesheet contains a null character', 'nucleo'));
            return $this->result('');
        }
        $this->tokens = Tokenizer::tokenize($css);
        $this->lexicalChecks();
        $this->list($this->tree(), self::ROOT, 0);
        $out = $this->errors === [] ? $this->output() : '';
        if ($out !== '' && $this->unsafeOutput($out)) {
            $this->errorAt(1, 1, 'unsafe_output', __('The generated stylesheet failed the final check', 'nucleo'));
            $out = '';
        }
        if (stripos($out, '</style') !== false) {
            $this->errorAt(1, 1, 'style_tag', __('The stylesheet cannot close the style element', 'nucleo'));
            $out = '';
        }
        return $this->result($out);
    }

    private function result(string $css): SheetResult
    {
        usort(
            $this->errors,
            static fn (SheetError $a, SheetError $b): int => [$a->line, $a->column] <=> [$b->line, $b->column]
        );
        $classes = array_values($this->classes);
        sort($classes, SORT_STRING);
        return new SheetResult(
            $css,
            array_slice($this->errors, 0, self::MAX_ERRORS),
            $classes,
            array_values($this->media)
        );
    }

    /** Controlli sui singoli token: "</style" in qualunque raw, HTML, commenti non chiusi, stringhe e url malformati. */
    private function lexicalChecks(): void
    {
        foreach ($this->tokens as $index => $token) {
            if (stripos($token->raw, '</style') !== false) {
                $this->error($index, 'style_tag', __('The stylesheet cannot contain "</style"', 'nucleo'));
            }
            $unterminated = $token->type === Token::COMMENT && $token->unterminated;
            if (in_array($token->type, [Token::CDO, Token::CDC], true)) {
                $this->error($index, 'html_comment', __('HTML comment delimiters are not allowed', 'nucleo'));
            } elseif ($unterminated || in_array($token->type, [Token::BAD_STRING, Token::BAD_URL], true)) {
                $this->error($index, 'syntax', __('Unterminated comment, or malformed string or url', 'nucleo'));
            }
            if ($token->type === Token::COMMENT && $this->splitsName($index)) {
                $this->error($index, 'syntax', __('A comment cannot split a name or a function call', 'nucleo'));
            }
        }
    }

    /** Un commento tra un ident e un token che continua il nome: senza commento i due token si fonderebbero. */
    private function splitsName(int $index): bool
    {
        $before = $this->tokens[$index - 1] ?? null;
        $after = $this->tokens[$index + 1] ?? null;

        return $before !== null
            && $after !== null
            && $before->type === Token::IDENT
            && in_array($after->type, self::NAME_CONTINUATION, true);
    }

    /**
     * Raggruppa i token per ( [ { e function; le chiusure senza apertura restano foglie e vengono segnalate.
     * Tre pile parallele: indice di apertura, tipo di chiusura attesa, figli di ogni gruppo aperto.
     *
     * @return list<Node>
     */
    private function tree(): array
    {
        // La radice ha indice -1: non viene mai chiusa, quindi il suo indice non è letto.
        $openIdx = [-1];
        $closer = [null];
        $kids = [[]];
        foreach ($this->tokens as $index => $token) {
            if (isset(self::OPENERS[$token->type])) {
                $openIdx[] = $index;
                $closer[] = self::OPENERS[$token->type];
                $kids[] = [];
                continue;
            }
            if (!in_array($token->type, self::CLOSERS, true)) {
                $kids[count($kids) - 1][] = ['i' => $index, 'kids' => null];
                continue;
            }
            $level = count($kids) - 1;
            while ($level > 0 && $closer[$level] !== $token->type) {
                $level--;
            }
            if ($level === 0) {
                /* translators: %s: the unexpected closing token, e.g. ")" */
                $this->error($index, 'syntax', sprintf(__('Unexpected "%s"', 'nucleo'), $token->raw));
                $kids[count($kids) - 1][] = ['i' => $index, 'kids' => null];
                continue;
            }
            while (count($kids) - 1 > $level) {
                $this->unclosed($openIdx);
                $this->closeFrame($openIdx, $closer, $kids);
            }
            $this->closeFrame($openIdx, $closer, $kids);
        }
        while (count($kids) > 1) {
            $this->unclosed($openIdx);
            $this->closeFrame($openIdx, $closer, $kids);
        }
        return $kids[0];
    }

    /** @param list<int> $openIdx */
    private function unclosed(array $openIdx): void
    {
        $at = $openIdx[count($openIdx) - 1] ?? null;
        if ($at === null) {
            return;
        }
        /* translators: %s: the opening token that is never closed, e.g. "(" */
        $this->error($at, 'syntax', sprintf(__('"%s" is never closed', 'nucleo'), $this->tokens[$at]->raw));
    }

    /**
     * Chiude il gruppo in cima alle pile e ne appende il nodo al gruppo sottostante.
     *
     * @param list<int> $openIdx
     * @param list<string|null> $closer
     * @param list<list<Node>> $kids
     * @param-out list<int> $openIdx
     * @param-out list<string|null> $closer
     * @param-out list<list<Node>> $kids
     */
    private function closeFrame(array &$openIdx, array &$closer, array &$kids): void
    {
        // La radice (indice 0 delle pile) non si chiude mai: i chiamanti lo garantiscono.
        $index = array_pop($openIdx);
        $group = array_pop($kids);
        array_pop($closer);
        if ($index === null || $group === null || $kids === []) {
            return;
        }
        $kids[count($kids) - 1][] = ['i' => $index, 'kids' => $group];
    }

    /**
     * Scorre una lista di nodi e la divide in istruzioni: terminate da ';', oppure da un blocco '{'.
     *
     * @param list<array<mixed>> $nodes
     */
    private function list(array $nodes, string $ctx, int $depth): void
    {
        $pre = [];
        foreach ($nodes as $node) {
            $type = $this->typeOf($node);
            if (in_array($type, self::IGNORED, true)) {
                continue;
            }
            if ($this->is($node, Token::SEMICOLON)) {
                $this->statement($pre, null, $ctx, $depth);
                $pre = [];
                continue;
            }
            if ($type === Token::LBRACE) {
                $this->statement($pre, $node, $ctx, $depth);
                $pre = [];
                continue;
            }
            $pre[] = $node;
        }
        $this->statement($pre, null, $ctx, $depth);
    }

    /**
     * Un'istruzione: prelude, poi ';' (block null) oppure un blocco. $depth è quello della lista che la contiene.
     *
     * @param list<array<mixed>> $pre
     * @param array<mixed>|null $block
     */
    private function statement(array $pre, ?array $block, string $ctx, int $depth): void
    {
        $sig = $this->significant($pre);
        if ($sig === [] && $block === null) {
            return;
        }
        if ($sig !== [] && $this->is($sig[0], Token::AT_KEYWORD)) {
            $this->atRule($sig, $block, $ctx, $depth);
            return;
        }
        if ($block === null) {
            if (in_array($ctx, [self::STYLE, self::KEYFRAME, self::FONT], true)) {
                $this->declaration($sig, $ctx);
                return;
            }
            $this->error($sig[0]['i'], 'syntax', __('A declaration is not allowed here', 'nucleo'));
            return;
        }
        if ($ctx === self::ROOT || $ctx === self::STYLE) {
            $this->styleRule($pre, $block, $depth);
            return;
        }
        if ($ctx === self::KEYFRAMES) {
            $this->keyframeRule($sig, $block, $depth);
            return;
        }
        $this->error($block['i'], 'syntax', __('A rule is not allowed here', 'nucleo'));
    }

    /**
     * @param list<array<mixed>> $pre
     * @param array<mixed> $block
     */
    private function styleRule(array $pre, array $block, int $depth): void
    {
        $sig = $this->significant($pre);
        if ($sig === []) {
            $this->error($block['i'], 'syntax', __('Empty selector', 'nucleo'));
        }
        $this->values($sig, false);
        $this->selectorClasses($pre);
        $this->block($block, self::STYLE, $depth + 1);
    }

    /**
     * Blocco di @keyframes: il prelude è una lista di from, to o percentuali.
     *
     * @param list<array<mixed>> $sig
     * @param array<mixed> $block
     */
    private function keyframeRule(array $sig, array $block, int $depth): void
    {
        $parts = [[]];
        foreach ($sig as $node) {
            if ($this->is($node, Token::COMMA)) {
                $parts[] = [];
            } else {
                $parts[count($parts) - 1][] = $node;
            }
        }
        foreach ($parts as $part) {
            $single = count($part) === 1;
            $percent = $single && $this->is($part[0], Token::PERCENTAGE);
            $word = $single && $this->is($part[0], Token::IDENT)
                && in_array(strtolower($this->valueOf($part[0])), ['from', 'to'], true);
            if (!$percent && !$word) {
                $this->error($part[0]['i'] ?? $block['i'], 'syntax', __('Invalid keyframe selector', 'nucleo'));
            }
        }
        $this->block($block, self::KEYFRAME, $depth + 1);
    }

    /**
     * @param non-empty-list<array<mixed>> $sig
     * @param array<mixed>|null $block
     */
    private function atRule(array $sig, ?array $block, string $ctx, int $depth): void
    {
        $first = $sig[0];
        $name = strtolower($this->valueOf($first));
        $prelude = array_slice($sig, 1);
        if (in_array($name, self::FORBIDDEN_AT, true)) {
            /* translators: %s: the name of the at-rule, e.g. "import" */
            $this->error($first['i'], 'forbidden_at_rule', sprintf(__('@%s is not allowed', 'nucleo'), $name));
        } elseif (!in_array($name, self::ALLOWED_AT, true)) {
            /* translators: %s: the name of the at-rule, e.g. "foo" */
            $this->error($first['i'], 'unknown_at_rule', sprintf(__('Unknown at-rule @%s', 'nucleo'), $name));
        }
        $this->values($prelude, false);
        if ($name === 'layer') {
            foreach ($prelude as $node) {
                if ($this->is($node, Token::IDENT) && str_starts_with(strtolower($this->valueOf($node)), 'nc-')) {
                    /* translators: %s: the reserved layer name, e.g. "nc-base" */
                    $message = sprintf(__('Layer name %s is reserved', 'nucleo'), $this->valueOf($node));
                    $this->error($node['i'], 'reserved_layer', $message);
                }
            }
        }
        if ($name === 'font-face' && $prelude !== []) {
            $this->error($prelude[0]['i'], 'syntax', __('@font-face takes no prelude', 'nucleo'));
        }
        if ($block === null && in_array($name, ['font-face', 'keyframes', 'media', 'container', 'supports'], true)) {
            /* translators: %s: the name of the at-rule, e.g. "media" */
            $this->error($first['i'], 'syntax', sprintf(__('@%s needs a block', 'nucleo'), $name));
            return;
        }
        if ($block === null) {
            return;
        }
        $inner = match ($name) {
            'font-face' => self::FONT,
            'keyframes' => self::KEYFRAMES,
            default => $ctx === self::STYLE ? self::STYLE : self::ROOT,
        };
        $this->block($block, $inner, $depth + 1);
    }

    /** @param array<mixed> $node */
    private function block(array $node, string $ctx, int $depth): void
    {
        if ($depth > Limits::MAX_DEPTH) {
            /* translators: %d: the maximum nesting depth allowed */
            $message = sprintf(__('Blocks nested more than %d levels', 'nucleo'), Limits::MAX_DEPTH);
            $this->error($node['i'], 'too_deep', $message);
            return;
        }
        $this->list($node['kids'], $ctx, $depth);
    }

    /**
     * Dichiarazione: nome ident, ':' e valore. In @font-face ogni descrittore è controllato.
     *
     * @param non-empty-list<array<mixed>> $sig
     */
    private function declaration(array $sig, string $ctx): void
    {
        $first = $sig[0];
        if (!$this->is($first, Token::IDENT) || !isset($sig[1]) || !$this->is($sig[1], Token::COLON)) {
            $this->error($first['i'], 'syntax', __('Invalid declaration, expected "name: value"', 'nucleo'));
            return;
        }
        $name = strtolower($this->valueOf($first));
        if (in_array($name, self::FORBIDDEN_PROPERTIES, true)) {
            /* translators: %s: the property name, e.g. "behavior" */
            $this->error($first['i'], 'forbidden_property', sprintf(__('Property %s is not allowed', 'nucleo'), $name));
        }
        $value = array_slice($sig, 2);
        if ($ctx !== self::FONT) {
            $this->values($value, true);
            return;
        }
        if (!in_array($name, self::FONT_DESCRIPTORS, true)) {
            /* translators: %s: the descriptor name, e.g. "color" */
            $message = sprintf(__('Descriptor %s is not allowed in @font-face', 'nucleo'), $name);
            $this->error($first['i'], 'font_descriptor', $message);
        }
        if ($name === 'src') {
            $this->fontSrc($value);
            return;
        }
        $this->values($value, true);
    }

    /**
     * Valori: funzioni vietate, url, stringhe nude nelle funzioni, var/env in funzioni immagine, attr().
     * $strings è false per selettori e preludi di at-rule, dove le stringhe non sono controllate.
     *
     * @param list<array<mixed>> $nodes
     */
    private function values(array $nodes, bool $strings): void
    {
        foreach ($nodes as $node) {
            $index = $node['i'];
            if ($node['kids'] === null) {
                if ($this->typeOf($node) === Token::URL) {
                    $url = $this->url($index, $this->valueOf($node));
                    if ($url !== null) {
                        $this->replace[$index] = 'url("' . $url . '")';
                    }
                }
                continue;
            }
            if ($this->typeOf($node) === Token::FUNCTION) {
                $name = strtolower($this->valueOf($node));
                if (in_array($name, self::FORBIDDEN_FUNCTIONS, true)) {
                    /* translators: %s: the function name, e.g. "expression" */
                    $message = sprintf(__('Function %s() is not allowed', 'nucleo'), $name);
                    $this->error($index, 'forbidden_function', $message);
                }
                if ($name === 'url' || $name === 'src') {
                    $this->urlFunction($node);
                    continue;
                }
                if ($this->restrictedContext($name)) {
                    $this->dynamicFunctions($node['kids'], $name);
                }
                if ($name === 'attr') {
                    $this->attrArguments($node['kids']);
                }
                if ($strings) {
                    foreach ($node['kids'] as $kid) {
                        if ($this->is($kid, Token::STRING) && !in_array($name, self::STRING_FUNCTIONS, true)) {
                            /* translators: %s: the function name, e.g. "linear-gradient" */
                            $message = sprintf(__('A string is not allowed inside %s(), use url(media:<file>)', 'nucleo'), $name);
                            $this->error($kid['i'], 'external_url', $message);
                        }
                    }
                }
            }
            $this->values($node['kids'], $strings);
        }
    }

    /**
     * var(), env() e attr() a qualunque profondità dentro una funzione ristretta: possono costruire un url.
     *
     * @param list<array<mixed>> $nodes
     */
    private function dynamicFunctions(array $nodes, string $outer): void
    {
        foreach ($nodes as $node) {
            if ($node['kids'] === null) {
                continue;
            }
            if ($this->typeOf($node) === Token::FUNCTION) {
                $inner = strtolower($this->valueOf($node));
                if (in_array($inner, ['var', 'env', 'attr'], true)) {
                    /* translators: 1: the inner function name, 2: the outer function name */
                    $message = sprintf(__('%1$s() is not allowed inside %2$s()', 'nucleo'), $inner, $outer);
                    $this->error($node['i'], 'forbidden_function', $message);
                }
            }
            $this->dynamicFunctions($node['kids'], $outer);
        }
    }

    /** Funzioni che possono costruire url da stringhe: immagini, gradienti/fade, canvas, element, paint e prefissi vendor. */
    private function restrictedContext(string $name): bool
    {
        foreach (self::RESTRICTED_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }
        foreach (self::RESTRICTED_PARTS as $part) {
            if (str_contains($name, $part)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Argomenti di attr(): nessuna funzione type() e nessun ident url, anche annidati.
     *
     * @param list<array<mixed>> $nodes
     */
    private function attrArguments(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($this->typeOf($node) === Token::FUNCTION && strtolower($this->valueOf($node)) === 'type') {
                $this->error($node['i'], 'forbidden_function', __('type() is not allowed inside attr()', 'nucleo'));
            }
            if ($this->is($node, Token::IDENT) && strtolower($this->valueOf($node)) === 'url') {
                $this->error($node['i'], 'forbidden_function', __('url is not allowed inside attr()', 'nucleo'));
            }
            if ($node['kids'] !== null) {
                $this->attrArguments($node['kids']);
            }
        }
    }

    /**
     * url("...") e src("..."): un solo apice dentro; il contenuto è un url come quelli in forma di token.
     *
     * @param array<mixed> $node
     */
    private function urlFunction(array $node): void
    {
        $inside = $this->significant($node['kids']);
        if (count($inside) === 1 && $this->is($inside[0], Token::STRING)) {
            $index = $inside[0]['i'];
            $url = $this->url($index, $this->valueOf($inside[0]));
            if ($url !== null) {
                $this->replace[$index] = '"' . $url . '"';
            }
            return;
        }
        /* translators: %s: the function name, either "url" or "src" */
        $message = sprintf(__('%s() must hold one quoted URL', 'nucleo'), strtolower($this->valueOf($node)));
        $this->error($node['i'], 'syntax', $message);
    }

    /**
     * src di @font-face: solo url(media:<file>) con estensione di font, format() e tech().
     *
     * @param list<array<mixed>> $nodes
     */
    private function fontSrc(array $nodes): void
    {
        foreach ($this->significant($nodes) as $node) {
            $index = $node['i'];
            if ($this->is($node, Token::COMMA)) {
                continue;
            }
            if ($this->is($node, Token::URL)) {
                $url = $this->fontUrl($index, $this->valueOf($node));
                if ($url !== null) {
                    $this->replace[$index] = 'url("' . $url . '")';
                }
                continue;
            }
            $name = $node['kids'] !== null && $this->typeOf($node) === Token::FUNCTION
                ? strtolower($this->valueOf($node))
                : '';
            if ($name === 'url') {
                $inside = $this->significant($node['kids']);
                if (count($inside) === 1 && $this->is($inside[0], Token::STRING)) {
                    $url = $this->fontUrl($inside[0]['i'], $this->valueOf($inside[0]));
                    if ($url !== null) {
                        $this->replace[$inside[0]['i']] = '"' . $url . '"';
                    }
                } else {
                    /* translators: %s: the raw source token, e.g. url(...) */
                    $message = sprintf(__('Font source %s must hold one quoted URL', 'nucleo'), $this->tokens[$index]->raw);
                    $this->error($index, 'font_source', $message);
                }
                continue;
            }
            if (in_array($name, self::FONT_FUNCTIONS, true)) {
                foreach ($node['kids'] as $kid) {
                    $allowed = $this->is($kid, Token::STRING) || $this->is($kid, Token::IDENT)
                        || $this->is($kid, Token::COMMA) || $this->is($kid, Token::WHITESPACE);
                    if (!$allowed) {
                        /* translators: %s: the raw source token, e.g. local(...) */
                        $message = sprintf(__('Font source %s is not allowed', 'nucleo'), $this->tokens[$kid['i']]->raw);
                        $this->error($kid['i'], 'font_source', $message);
                    }
                }
                continue;
            }
            /* translators: %s: the raw source token, e.g. local(...) */
            $message = sprintf(__('Font source %s is not allowed', 'nucleo'), $this->tokens[$index]->raw);
            $this->error($index, 'font_source', $message);
        }
    }

    /**
     * Selettori di stile: classi dopo un punto, anche dentro :is() e :not(). Ricorsivo sui gruppi.
     *
     * @param list<array<mixed>> $pre
     */
    private function selectorClasses(array $pre): void
    {
        $nodes = $this->noComments($pre);
        foreach ($nodes as $i => $node) {
            if ($node['kids'] !== null) {
                $this->selectorClasses($node['kids']);
                continue;
            }
            $next = $nodes[$i + 1] ?? null;
            $dot = $this->is($node, Token::DELIM) && $this->valueOf($node) === '.';
            if ($dot && $next !== null && $this->is($next, Token::IDENT)) {
                $name = $this->valueOf($next);
                $this->classes[$name] = $name;
            }
        }
    }

    /** Url generico: solo media:<file>. Restituisce l'url in output escapato, o null (errore già registrato). */
    private function url(int $index, string $value): ?string
    {
        $file = $this->mediaFile($value);
        if ($file === null) {
            /* translators: %s: the rejected URL, e.g. https://example.com/a.png */
            $message = sprintf(__('URL %s is not allowed, use url(media:<file>)', 'nucleo'), $value);
            $this->error($index, 'external_url', $message);
            return null;
        }
        return $this->resolved($index, $file, false);
    }

    /** Url di un font: media:<file> con estensione woff2, woff, ttf o otf. */
    private function fontUrl(int $index, string $value): ?string
    {
        $file = $this->mediaFile($value);
        if ($file === null || !in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::FONT_EXTENSIONS, true)) {
            /* translators: %s: the rejected font URL, e.g. media:font.exe */
            $message = sprintf(__('Font source %s must be media:<file> with woff2, woff, ttf or otf', 'nucleo'), $value);
            $this->error($index, 'font_source', $message);
            return null;
        }
        return $this->resolved($index, $file, true);
    }

    /** Registra il file citato e lo risolve in output. Senza resolver resta media:<file>. */
    private function resolved(int $index, string $file, bool $font): ?string
    {
        $this->media[$file] = $file;
        $url = $this->resolve === null ? 'media:' . $file : ($this->resolve)($file, $font);
        if ($url === null) {
            /* translators: %s: the media file name, e.g. logo.png */
            $message = sprintf(__('Media file %s was not found', 'nucleo'), $file);
            $this->error($index, 'media_not_found', $message);
            return null;
        }
        return self::escape($url);
    }

    /** Restituisce il nome del file se il valore è media:<file>, altrimenti null. */
    private function mediaFile(string $value): ?string
    {
        if (preg_match('/\Amedia:([A-Za-z0-9][A-Za-z0-9._-]{0,200})\z/', $value, $m) !== 1) {
            return null;
        }
        return $m[1];
    }

    /** Dentro una stringa CSS con virgolette doppie: \ e " e a capo diventano escape CSS. */
    private static function escape(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\a ', "\r" => '\\d ', "\f" => '\\c ']);
    }

    /**
     * Il foglio da servire: token senza commenti, spazi ridotti a uno, url sostituiti.
     * Un commento lascia un separatore, così non fonde i token vicini.
     */
    private function output(): string
    {
        $out = '';
        $pending = false;
        foreach ($this->tokens as $index => $token) {
            if ($token->type === Token::COMMENT) {
                $pending = $out !== '';
                continue;
            }
            if ($token->type === Token::WHITESPACE) {
                $pending = $out !== '';
                continue;
            }
            if ($pending) {
                $out .= ' ';
                $pending = false;
            }
            $out .= $this->replace[$index] ?? $token->raw;
        }
        return $out;
    }

    /** Ritokenizza il foglio in output: url, CDO/CDC, stringhe o url malformati, funzioni e at-rule vietati. */
    private function unsafeOutput(string $css): bool
    {
        foreach (Tokenizer::tokenize($css) as $token) {
            if (in_array($token->type, [Token::URL, Token::CDO, Token::CDC, Token::BAD_STRING, Token::BAD_URL], true)) {
                return true;
            }
            if ($token->type === Token::FUNCTION && in_array(strtolower($token->value), self::FORBIDDEN_FUNCTIONS, true)) {
                return true;
            }
            if ($token->type === Token::AT_KEYWORD && !in_array(strtolower($token->value), self::ALLOWED_AT, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Riga e colonna (da 1) del byte in posizione offset, con le stesse regole di Tokenizer.
     *
     * @return array{int, int}
     */
    private static function positionOf(string $css, int $offset): array
    {
        $line = 1;
        $column = 1;
        for ($i = 0; $i < $offset; $i++) {
            $c = $css[$i];
            if ($c === "\n" || $c === "\f" || ($c === "\r" && ($css[$i + 1] ?? '') !== "\n")) {
                $line++;
                $column = 1;
            } elseif ($c !== "\r" && (ord($c) & 0xC0) !== 0x80) {
                $column++;
            }
        }
        return [$line, $column];
    }

    private function error(int $index, string $code, string $message): void
    {
        $token = $this->tokens[$index];
        $this->errors[] = new SheetError($token->line, $token->column, $code, $message);
    }

    private function errorAt(int $line, int $column, string $code, string $message): void
    {
        $this->errors[] = new SheetError($line, $column, $code, $message);
    }

    /**
     * Foglie senza spazi né commenti, nell'ordine di comparsa.
     *
     * @param list<array<mixed>> $nodes
     * @return list<array<mixed>>
     */
    private function significant(array $nodes): array
    {
        $result = [];
        foreach ($nodes as $node) {
            if (!$this->isBlank($node)) {
                $result[] = $node;
            }
        }
        return $result;
    }

    /**
     * @param list<array<mixed>> $nodes
     * @return list<array<mixed>>
     */
    private function noComments(array $nodes): array
    {
        $result = [];
        foreach ($nodes as $node) {
            if ($node['kids'] !== null || $this->typeOf($node) !== Token::COMMENT) {
                $result[] = $node;
            }
        }
        return $result;
    }

    /** @param array<mixed> $node */
    private function isBlank(array $node): bool
    {
        return $node['kids'] === null && in_array($this->typeOf($node), [Token::WHITESPACE, Token::COMMENT], true);
    }

    /** @param array<mixed> $node */
    private function is(array $node, string $type): bool
    {
        return $node['kids'] === null && $this->typeOf($node) === $type;
    }

    /** @param array<mixed> $node */
    private function typeOf(array $node): string
    {
        return $this->tokens[$node['i']]->type;
    }

    /** @param array<mixed> $node */
    private function valueOf(array $node): string
    {
        return $this->tokens[$node['i']]->value;
    }
}
