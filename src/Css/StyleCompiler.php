<?php

declare(strict_types=1);

namespace Nucleo\Css;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;
use Nucleo\Schema\Sanitizer;
use Nucleo\Tokens\KeyframeSource;
use Nucleo\Tokens\TokenResolver;

/**
 * Compiles the responsive styles of a node tree into minified CSS and one class list per node.
 * Output: base rules, then one @media block per breakpoint, then one @container block per breakpoint
 * (for descendants of a responsiveMode "container" node), then the @keyframes of the motion presets used
 * and a prefers-reduced-motion rule for the nodes with motion. Nodes with the same normalized style share a class.
 */
final class StyleCompiler
{
    /** Limiti delle soglie di settings.containerBreakpoints, in px. */
    public const CONTAINER_MIN = 120;
    public const CONTAINER_MAX = 3000;

    /** Separa il selettore dalla dichiarazione per le chiavi con selettore (PropertyMap::selector). */
    private const SELECTOR_SEP = "\x1F";

    /** Nessun url( digitato in style.custom: le risorse entrano solo con media:<file>. */
    private const CUSTOM_URL = '/url\s*\(/i';

    public function __construct(
        private readonly TokenResolver $tokens,
        private readonly Breakpoints $breakpoints,
        /** @var array<string,array<string,string>> Registry::partSelectors() */
        private readonly array $parts = [],
        /** @var array<string,array<string,string>> Registry::roleSelectors() (tipo → ruolo → selettore) */
        private readonly array $roles = [],
        /** @var ?\Closure(string):?string file di media:<file> → URL; null senza risorse, il valore si scarta */
        private readonly ?\Closure $media = null,
    ) {
    }

    /** @param string $scope prefisso delle classi per nodo: vuoto per le pagine, diverso per ogni layout */
    public function compile(Node $root, string $scope = ''): CssResult
    {
        $entries = [];
        $this->collect($root, null, $entries);

        $counts = array_count_values(array_column($entries, 'sig'));

        $classes = [];
        $rules = [];
        foreach ($entries as $entry) {
            $name = $counts[$entry['sig']] >= 2
                ? 'nc-h' . substr(sha1($entry['sig']), 0, 6)
                : 'nc-' . $scope . self::idPart((string) $entry['id']);
            $classes[$entry['id']] = [$name];
            $rules[$name] ??= $entry;
        }

        $css = '';
        foreach ($rules as $name => $entry) {
            if ($entry['decls']['base'] !== []) {
                $css .= self::rule($name, $entry['decls']['base']);
            }
            // Le regole custom seguono le regole base del nodo; & diventa la classe del nodo.
            $css .= self::customCss($name, $entry['custom']['base'] ?? []);
        }
        $hidden = '';

        // Media query per breakpoint, poi container query raggruppate per larghezza crescente: ogni container può avere
        // soglie proprie (settings.containerBreakpoints), crescenti, quindi l'ordine resta mobile-first per ogni regola.
        foreach (array_slice(Breakpoints::KEYS, 1) as $key) {
            $inner = '';
            foreach ($rules as $name => $entry) {
                if ($entry['container'] === null) {
                    $inner .= $this->breakpointCss($name, $entry, $key);
                }
            }
            if ($inner !== '') {
                $css .= '@media (min-width:' . $this->minWidth($key) . 'px){' . $inner . '}';
            }
        }
        $byWidth = [];
        foreach (array_slice(Breakpoints::KEYS, 1) as $key) {
            foreach ($rules as $name => $entry) {
                if ($entry['container'] !== null) {
                    $width = $entry['container'][$key] ?? $this->minWidth($key);
                    $byWidth[$width] = ($byWidth[$width] ?? '') . $this->breakpointCss($name, $entry, $key);
                }
            }
        }
        ksort($byWidth, SORT_NUMERIC);
        foreach ($byWidth as $width => $inner) {
            if ($inner !== '') {
                $css .= '@container (min-width:' . $width . 'px){' . $inner . '}';
            }
        }

        // Visibilità per breakpoint: dopo gli stili responsive, così display:none vince sul display del nodo.
        foreach ($rules as $name => $entry) {
            foreach ($entry['hide'] as [$from, $to]) {
                $hidden .= $this->hideRule($name, $from, $to, $entry['container']);
            }
        }
        $css .= $hidden;

        // Motion: keyframes dei preset e dei @keyframes del sito usati, una volta ciascuno, poi la regola reduced-motion.
        $presets = [];
        $sites = [];
        $reduced = '';
        foreach ($rules as $name => $entry) {
            // Una regola reduced-motion per selettore con motion: la classe del nodo e ogni sua parte.
            $motionSelectors = [];
            foreach ($entry['decls'] as $list) {
                foreach ($list as $declaration) {
                    $body = self::body($declaration);
                    if (Motion::isDeclaration($body)) {
                        $motionSelectors[self::selectorOf($declaration)] = true;
                    }
                    $preset = Motion::presetOf($body);
                    if ($preset !== null) {
                        $presets[] = $preset;
                    }
                    $site = Motion::siteKeyframeOf($body);
                    if ($site !== null) {
                        $sites[$site] = true;
                    }
                }
            }
            foreach (array_keys($motionSelectors) as $selector) {
                $reduced .= self::rule($name, [
                    $selector . self::SELECTOR_SEP . 'animation:none',
                    $selector . self::SELECTOR_SEP . 'transition:none',
                ]);
            }
            // Le custom con $motion.<n>: il nome entra nei keyframes (di preset o del sito); la regola reduced vale per la regola custom.
            foreach ($entry['motion']['names'] as $motionName) {
                $presets[] = $motionName;
                $sites[$motionName] = true;
            }
            foreach ($entry['motion']['selectors'] as $key) {
                $reduced .= self::customRuleCss($name, $key, 'animation:none');
            }
        }
        if ($presets !== []) {
            $css .= Motion::keyframes($presets);
        }
        // I @keyframes del sito (TokenSet) dopo quelli dei preset, una volta ciascuno; i token dei passi si risolvono come le dichiarazioni.
        $siteKeyframes = $this->tokens instanceof KeyframeSource ? $this->tokens->siteKeyframes() : [];
        foreach (array_keys($sites) as $site) {
            if (isset($siteKeyframes[$site])) {
                $css .= SiteKeyframes::css($site, $siteKeyframes[$site], fn (string $value): ?string => $this->resolveParts($value));
            }
        }
        if ($reduced !== '') {
            $css .= '@media (prefers-reduced-motion:reduce){' . $reduced . '}';
        }

        return new CssResult($classes, $css);
    }

    /**
     * nc/container flex ha flex-wrap:wrap di base. In colonna il wrap non serve, e un contenitore a più righe
     * misura l'altezza dei figli a una larghezza ridotta: un figlio con aspectRatio risulta più basso e il nodo
     * successivo gli si sovrappone. Senza "wrap" esplicito, direction column dà nowrap e row riporta wrap,
     * anche per breakpoint.
     *
     * @param array<string,mixed> $style
     * @return array<string,mixed>
     */
    private static function columnNoWrap(array $style): array
    {
        if (!isset($style['direction']) || array_key_exists('wrap', $style)) {
            return $style;
        }
        $wrap = static fn (mixed $direction): ?string => is_string($direction)
            ? (str_starts_with($direction, 'column') ? 'nowrap' : 'wrap')
            : null;
        if (!is_array($style['direction'])) {
            if ($wrap($style['direction']) === 'nowrap') {
                $style['wrap'] = 'nowrap';
            }

            return $style;
        }
        $byBreakpoint = array_filter(array_map($wrap, $style['direction']), static fn (?string $v): bool => $v !== null);
        if (in_array('nowrap', $byBreakpoint, true)) {
            $style['wrap'] = $byBreakpoint;
        }

        return $style;
    }

    /**
     * Depth-first, document order. Appends an entry for each node that has declarations.
     *
     * @param list<array{id:string,sig:string,container:?array<string,int>,decls:array<string,list<string>>,hide:list<array{0:string,1:?string}>,custom:array<string,array<string,list<string>>>,motion:array{selectors:list<string>,names:list<string>}}> $entries
     * @param ?array<string,int> $inContainer soglie del container più vicino, null fuori da un container
     */
    private function collect(Node $node, ?array $inContainer, array &$entries): void
    {
        $decls = array_fill_keys(Breakpoints::KEYS, []);
        $style = $node->style;
        unset($style['parts'], $style['custom'], $style['roles']);
        if ($node->type === 'nc/container') {
            $style = self::columnNoWrap($style);
        }
        $this->addDeclarations($style, null, $decls);

        // Le parti: solo quelle dichiarate per il tipo di blocco (anche con chiave, vedi KeyedParts); il selettore della parte entra nelle dichiarazioni.
        $partSelectors = $this->parts[$node->type] ?? [];
        $partStyles = $node->style['parts'] ?? [];
        if (is_array($partStyles)) {
            foreach ($partStyles as $part => $partStyle) {
                $partSelector = KeyedParts::resolve($partSelectors, (string) $part);
                if (is_array($partStyle) && $partSelector !== null) {
                    $this->addDeclarations($partStyle, $partSelector, $decls);
                }
            }
        }

        // style.roles: le dichiarazioni dei ruoli entrano dopo quelle delle parti, con lo stesso formato.
        if (isset($node->style['roles'])) {
            $roleDecls = RoleStyles::declarations($node->style['roles'], $this->roles[$node->type] ?? [], $this->customValue(...));
            foreach ($roleDecls as $bp => $list) {
                foreach ($list as [$selector, $declaration]) {
                    $decls[$bp][] = $selector . self::SELECTOR_SEP . $declaration;
                }
            }
        }

        $isContainer = ($node->settings['responsiveMode'] ?? null) === 'container';
        $ownContainer = $isContainer ? $this->containerWidths($node->settings['containerBreakpoints'] ?? null) : null;
        if ($isContainer) {
            $decls['base'][] = 'container-type:inline-size';
        }

        // Le dichiarazioni motion restano in fondo a ogni blocco, anche dopo container-type.
        foreach ($decls as $key => $list) {
            $decls[$key] = array_merge(
                array_values(array_filter($list, static fn (string $d): bool => !Motion::isDeclaration(self::body($d)))),
                array_values(array_filter($list, static fn (string $d): bool => Motion::isDeclaration(self::body($d)))),
            );
        }

        $motion = ['selectors' => [], 'names' => []];
        $custom = $this->customRules($node->style['custom'] ?? null, $motion);
        $hide = self::hiddenRanges($node->visibility['breakpoints'] ?? null);
        if (array_filter($decls) !== [] || $hide !== [] || $custom !== []) {
            $entries[] = [
                'id' => $node->id,
                'sig' => self::signature($decls, $inContainer)
                    . ($hide === [] ? '' : '|hide' . wp_json_encode($hide))
                    . ($custom === [] ? '' : '|custom' . wp_json_encode($custom))
                    . ($motion['selectors'] === [] ? '' : '|motion' . wp_json_encode($motion)),
                'container' => $inContainer,
                'decls' => $decls,
                'hide' => $hide,
                'custom' => $custom,
                'motion' => $motion,
            ];
        }

        foreach ($node->children as $child) {
            // I discendenti misurano il container più vicino: le sue soglie prendono il posto di quelle esterne.
            $this->collect($child, $ownContainer ?? $inContainer, $entries);
        }
    }

    /**
     * Dichiarazioni di uno stile nei breakpoint: quello del nodo (partSelector null) o quello di una parte.
     * Nelle parti contano solo i gruppi di PART_GROUPS; le altre chiavi si ignorano.
     *
     * @param array<array-key,mixed> $style
     * @param array<string,list<string>> $decls
     */
    private function addDeclarations(array $style, ?string $partSelector, array &$decls): void
    {
        uksort($style, fn (int|string $a, int|string $b): int => self::motionOrder((string) $a) <=> self::motionOrder((string) $b));
        foreach ($style as $prop => $raw) {
            $prop = (string) $prop;
            if ($partSelector !== null && !in_array(PropertyMap::group($prop), PropertyMap::PART_GROUPS, true)) {
                continue;
            }
            if (is_array($raw)) {
                foreach (Breakpoints::KEYS as $key) {
                    if (array_key_exists($key, $raw)) {
                        $decls[$key] = array_merge($decls[$key], $this->declare($prop, $raw[$key], $partSelector));
                    }
                }
            } else {
                $decls['base'] = array_merge($decls['base'], $this->declare($prop, $raw, $partSelector));
            }
        }
    }

    /**
     * style.custom validato: ogni regola diventa un selettore costruito da CustomRules, con & al posto della classe del nodo.
     * Una lista non valida si scarta intera; una dichiarazione con valore non valido si scarta da sola.
     *
     * Un valore può essere un oggetto per breakpoint, come nelle altre chiavi di stile: ogni breakpoint va nella sua media query.
     *
     * @param array{selectors:list<string>,names:list<string>} $motion
     * @param-out array{selectors:list<string>,names:list<string>} $motion
     * @return array<string,array<string,list<string>>> breakpoint → selettore (con &) → dichiarazioni "proprietà:valore"
     */
    private function customRules(mixed $custom, array &$motion): array
    {
        if (!is_array($custom) || $custom === [] || CustomRules::errors($custom, '') !== []) {
            return [];
        }

        $rules = [];
        foreach ($custom as $rule) {
            // Con media (hover, reduced-motion, print) la chiave è media e selettore, separati da SELECTOR_SEP.
            $selector = CustomRules::selector($rule, '&');
            $media = CustomRules::mediaQuery($rule);
            $key = $media === null ? $selector : $media . self::SELECTOR_SEP . $selector;
            foreach ($rule['css'] as $prop => $raw) {
                $byBreakpoint = is_array($raw) ? $raw : ['base' => $raw];
                foreach (Breakpoints::KEYS as $breakpoint) {
                    if (!array_key_exists($breakpoint, $byBreakpoint)) {
                        continue;
                    }
                    $value = $this->customValue((string) $prop, $byBreakpoint[$breakpoint]);
                    if ($value === null) {
                        continue;
                    }
                    $rules[$breakpoint][$key][] = $prop . ':' . $value;
                    $raw = $byBreakpoint[$breakpoint];
                    if (is_string($raw) && str_contains($raw, '$motion.')) {
                        if (!in_array($key, $motion['selectors'], true)) {
                            $motion['selectors'][] = $key;
                        }
                        preg_match_all('/\$motion\.([a-z][a-z0-9-]*)/', $raw, $names);
                        foreach ($names[1] as $name) {
                            if (!in_array($name, $motion['names'], true)) {
                                $motion['names'][] = $name;
                            }
                        }
                    }
                }
            }
        }

        return $rules;
    }

    /** @param array<string,list<string>> $rules chiave (selettore con &, eventualmente con media) → dichiarazioni */
    private static function customCss(string $name, array $rules): string
    {
        $css = '';
        foreach ($rules as $key => $decls) {
            $css .= self::customRuleCss($name, (string) $key, implode(';', $decls));
        }

        return $css;
    }

    /** Una regola custom per la classe del nodo; con media la regola va nel suo @media. */
    private static function customRuleCss(string $name, string $key, string $body): string
    {
        $parts = explode(self::SELECTOR_SEP, $key, 2);
        [$media, $selector] = count($parts) === 2 ? $parts : [null, $parts[0]];
        $css = str_replace('&', '.' . $name, $selector) . '{' . $body . '}';

        return $media === null ? $css : '@media ' . $media . '{' . $css . '}';
    }

    /**
     * Valore di style.custom: il numero com'è; la stringa con i token risolti, senza url( digitato,
     * e poi controllata e con le risorse media:<file> sostituite da CustomRules::compileValue.
     */
    private function customValue(string $property, mixed $raw): ?string
    {
        if (is_int($raw) || is_float($raw)) {
            return is_finite((float) $raw) ? (string) $raw : null;
        }
        if (!is_string($raw)) {
            return null;
        }

        $resolved = $this->resolveParts($raw);
        if ($resolved === null || preg_match(self::CUSTOM_URL, $resolved) === 1) {
            return null;
        }

        return CustomRules::compileValue($property, $resolved, $this->media);
    }

    /**
     * Intervalli di breakpoint in cui il nodo è nascosto: [primo breakpoint, breakpoint da cui torna visibile o null].
     * Un breakpoint senza valore eredita dal precedente; base è visibile se non indicato.
     *
     * @return list<array{0:string,1:?string}>
     */
    private static function hiddenRanges(mixed $breakpoints): array
    {
        if (!is_array($breakpoints)) {
            return [];
        }
        $ranges = [];
        $visible = true;
        $start = null;
        foreach (Breakpoints::KEYS as $key) {
            $value = $breakpoints[$key] ?? null;
            if (is_bool($value)) {
                $visible = $value;
            }
            if (!$visible && $start === null) {
                $start = $key;
            } elseif ($visible && $start !== null) {
                $ranges[] = [$start, $key];
                $start = null;
            }
        }
        if ($start !== null) {
            $ranges[] = [$start, null];
        }

        return $ranges;
    }

    /**
     * display:none per la classe tra due breakpoint; senza limiti è una regola semplice.
     * @param ?array<string,int> $inContainer
     */
    private function hideRule(string $name, string $from, ?string $to, ?array $inContainer): string
    {
        $width = fn (string $key): int => $inContainer[$key] ?? $this->minWidth($key);
        $conditions = [];
        if ($from !== 'base') {
            $conditions[] = '(min-width:' . $width($from) . 'px)';
        }
        if ($to !== null) {
            $conditions[] = '(max-width:' . ($width($to) - 0.02) . 'px)';
        }
        $rule = self::rule($name, ['display:none!important']);
        if ($conditions === []) {
            return $rule;
        }

        return ($inContainer !== null ? '@container ' : '@media ') . implode(' and ', $conditions) . '{' . $rule . '}';
    }

    /**
     * Regole di un breakpoint per una classe: dichiarazioni del nodo, poi le sue regole custom.
     * @param array{decls:array<string,list<string>>,custom:array<string,array<string,list<string>>>} $entry
     */
    private function breakpointCss(string $name, array $entry, string $key): string
    {
        $css = $entry['decls'][$key] !== [] ? self::rule($name, $entry['decls'][$key]) : '';

        return $css . self::customCss($name, $entry['custom'][$key] ?? []);
    }

    /**
     * Soglie di un container: quelle del sito, sostituite dalle chiavi md, lg, xl di settings.containerBreakpoints
     * (interi da CONTAINER_MIN a CONTAINER_MAX). Se il risultato non cresce da md a xl valgono quelle del sito.
     *
     * @return array<string,int> breakpoint → larghezza minima del container in px
     */
    private function containerWidths(mixed $custom): array
    {
        $widths = array_slice($this->breakpoints->minWidths, 1, null, true);
        if (!is_array($custom)) {
            return $widths;
        }
        $merged = $widths;
        foreach (array_keys($widths) as $key) {
            $value = $custom[$key] ?? null;
            if (is_int($value) && $value >= self::CONTAINER_MIN && $value <= self::CONTAINER_MAX) {
                $merged[$key] = $value;
            }
        }
        $values = array_values($merged);
        $sorted = $values;
        sort($sorted, SORT_NUMERIC);

        return $values === $sorted && count(array_unique($values)) === count($values) ? $merged : $widths;
    }

    private function minWidth(string $key): int
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
        return $this->breakpoints->minWidths[$key] ?? throw new \InvalidArgumentException("Missing min-width for breakpoint: $key");
    }

    /**
     * Gli id senza cifre (menu, hero) potrebbero coincidere con la classe di un blocco (.nc-menu): prendono il prefisso n-.
     * Le classi dei blocchi non contengono cifre né iniziano con n-.
     */
    private static function idPart(string $id): string
    {
        return preg_match('/\d/', $id) === 1 ? $id : 'n-' . $id;
    }

    /** @return list<string> */
    private function declare(string $prop, mixed $raw, ?string $partSelector = null): array
    {
        if (is_string($raw)) {
            $resolved = $this->resolveParts($raw);
            // Stesso controllo della validazione anche in compilazione: un documento salvato prima di una regola nuova
            // (per esempio "calc(1px") non porta il valore nel CSS.
            if ($resolved === null || !Sanitizer::cssValue($resolved)) {
                return [];
            }
            $raw = $resolved;
        } elseif (!is_int($raw) && !is_float($raw)) {
            return [];
        }

        $selector = $partSelector === null ? PropertyMap::selector($prop) : self::partSelector($partSelector, $prop);
        $declarations = PropertyMap::declarations($prop, $raw);

        // Le chiavi con selettore portano il selettore nella dichiarazione: rule() le separa.
        return $selector === '' ? $declarations : array_map(static fn (string $d): string => $selector . self::SELECTOR_SEP . $d, $declarations);
    }

    /**
     * Selettore di una chiave dentro una parte. Uno stato va prima del pseudo-elemento della parte:
     * " legend::before" + Hover → " legend:is(:hover,:focus-within)::before".
     */
    private static function partSelector(string $part, string $prop): string
    {
        $own = PropertyMap::selector($prop);
        if (PropertyMap::baseKey($prop) === $prop) {
            return $part . $own;
        }

        $at = strpos($part, '::');

        return $at === false ? $part . $own : substr($part, 0, $at) . $own . substr($part, $at);
    }

    /**
     * Risolve i token anche nei valori composti ("$space.12 0", "1px solid $color.border", "0 1px $color.text, $shadow.md").
     * Null se un token è sconosciuto: la dichiarazione si scarta.
     */
    private function resolveParts(string $raw): ?string
    {
        if (!str_contains($raw, '$')) {
            return $raw;
        }
        $unknown = false;
        $resolved = preg_replace_callback(
            '/\$[a-z]+\.[a-z0-9-]+/',
            function (array $m) use (&$unknown): string {
                $value = $this->tokens->resolve($m[0]);
                $unknown = $unknown || $value === null;

                return $value ?? '';
            },
            trim($raw),
        );

        return $unknown || $resolved === null ? null : (string) preg_replace('/\s+/', ' ', $resolved);
    }

    /**
     * @param array<string,list<string>> $decls
     * @param ?array<string,int> $inContainer
     */
    private static function signature(array $decls, ?array $inContainer): string
    {
        $parts = [];
        foreach (Breakpoints::KEYS as $key) {
            $sorted = $decls[$key];
            sort($sorted, SORT_STRING);
            $context = $key !== 'base' && $inContainer !== null ? 'c' . ($inContainer[$key] ?? '') : 'm';
            $parts[] = $key . $context . '[' . implode(';', $sorted) . ']';
        }

        return implode('|', $parts);
    }

    /** Posizione di una chiave motion nell'ordine di scrittura; 0 per le altre. */
    private static function motionOrder(string $prop): int
    {
        $index = array_search($prop, Motion::ORDER, true);

        return $index === false ? 0 : 1 + $index;
    }

    /** Dichiarazione senza il selettore della parte davanti (vedi SELECTOR_SEP). */
    private static function body(string $declaration): string
    {
        $parts = explode(self::SELECTOR_SEP, $declaration, 2);

        return $parts[count($parts) - 1];
    }

    /** Selettore della parte davanti alla dichiarazione; vuoto per lo stile del nodo. */
    private static function selectorOf(string $declaration): string
    {
        $parts = explode(self::SELECTOR_SEP, $declaration, 2);

        return count($parts) === 2 ? $parts[0] : '';
    }

    /**
     * Regola della classe; le dichiarazioni con selettore diventano regole sui discendenti, nell'ordine di comparsa.
     * @param list<string> $decls
     */
    private static function rule(string $name, array $decls): string
    {
        $groups = [];
        foreach ($decls as $declaration) {
            $parts = explode(self::SELECTOR_SEP, $declaration, 2);
            [$selector, $body] = count($parts) === 2 ? $parts : ['', $parts[0]];
            $groups[$selector][] = $body;
        }
        $css = '';
        foreach ($groups as $selector => $bodies) {
            $css .= '.' . $name . $selector . '{' . implode(';', $bodies) . '}';
        }

        return $css;
    }
}
