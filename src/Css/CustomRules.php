<?php

declare(strict_types=1);

namespace Nucleo\Css;

defined('ABSPATH') || exit;

use Nucleo\Schema\Sanitizer;
use Nucleo\Schema\ValidationError;

/**
 * Regole di style.custom in forma strutturata: {when, target, within, child, nth, state, attr, next, siblings, pseudo, media, css}.
 * Il selettore si compone solo da liste chiuse; i valori delle dichiarazioni si controllano con valueError() e compileValue().
 */
final class CustomRules
{
    public const MAX_RULES = 200;
    public const MAX_TARGETS = 6;
    public const MAX_STATES = 3;
    public const MAX_ATTRS = 3;
    public const MAX_MEDIA_REFS = 4;

    /** Stato → suffisso CSS. "when" va sul nodo, "state" sul target. */
    public const STATES = [
        'hover' => ':hover',
        'focus' => ':focus',
        'focus-visible' => ':focus-visible',
        'focus-within' => ':focus-within',
        'active' => ':active',
        'visited' => ':visited',
        'checked' => ':checked',
        'disabled' => ':disabled',
        'open' => '[open]',
        // Bottoni che aprono un pannello (nc/menu, nc/offcanvas): aria-expanded è vero quando il pannello è aperto.
        'expanded' => '[aria-expanded="true"]',
        // Contenitore aperto dallo script del blocco: nav del menu mobile, voce di sottomenu, nc/offcanvas.
        'opened' => '.is-open',
        'empty' => ':empty',
        'current' => '.is-current',
        'selected' => '[aria-selected="true"]',
        'pressed' => '[aria-pressed="true"]',
        // Contenitore che sta caricando (nc/collection durante una richiesta): aria-busy vero.
        'busy' => '[aria-busy="true"]',
        'invalid' => ':is(:user-invalid,[aria-invalid="true"])',
        'required' => ':required',
        'placeholder-shown' => ':placeholder-shown',
        'target' => ':target',
    ];

    /** Media ammessi nella regola: nome → media query. */
    public const MEDIA = [
        'hover' => '(hover:hover)',
        'reduced-motion' => '(prefers-reduced-motion:reduce)',
        'print' => 'print',
    ];

    /** Proprietà che accettano un riferimento media:<file>, reso come url("..."). */
    public const URL_PROPERTIES = [
        'background', 'background-image', 'mask', 'mask-image', 'list-style', 'list-style-image',
    ];

    public const PSEUDOS = [
        'before',
        'after',
        'marker',
        'placeholder',
        'first-letter',
        'first-line',
        'selection',
        'backdrop',
    ];

    /** Tag HTML ammessi come target. */
    public const ELEMENTS = [
        'a', 'li', 'ul', 'ol', 'p', 'span', 'img', 'svg', 'path', 'legend', 'label',
        'input', 'select', 'textarea', 'button',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'strong', 'em', 'figure', 'figcaption', 'table', 'tr', 'td', 'th',
        'summary', 'details', 'nav', 'header', 'footer', 'picture', 'video', 'iframe',
        'blockquote', 'hr', 'small', 'code',
    ];

    /** Proprietà CSS standard in kebab-case (longhand e shorthand). */
    public const PROPERTIES = [
        'align-content', 'align-items', 'align-self', 'all', 'animation', 'animation-delay',
        'animation-direction', 'animation-duration', 'animation-fill-mode', 'animation-iteration-count',
        'animation-name', 'animation-play-state', 'animation-timing-function', 'appearance',
        'aspect-ratio', 'backdrop-filter', 'backface-visibility', 'background', 'background-attachment',
        'background-blend-mode', 'background-clip', 'background-color', 'background-image',
        'background-origin', 'background-position', 'background-position-x', 'background-position-y',
        'background-repeat', 'background-size', 'block-size', 'border', 'border-block',
        'border-block-color', 'border-block-end', 'border-block-end-color', 'border-block-end-style',
        'border-block-end-width', 'border-block-start', 'border-block-start-color',
        'border-block-start-style', 'border-block-start-width', 'border-block-style',
        'border-block-width', 'border-bottom', 'border-bottom-color', 'border-bottom-left-radius',
        'border-bottom-right-radius', 'border-bottom-style', 'border-bottom-width', 'border-collapse',
        'border-color', 'border-end-end-radius', 'border-end-start-radius', 'border-image',
        'border-image-outset', 'border-image-repeat', 'border-image-slice', 'border-image-source',
        'border-image-width', 'border-inline', 'border-inline-color', 'border-inline-end',
        'border-inline-end-color', 'border-inline-end-style', 'border-inline-end-width',
        'border-inline-start', 'border-inline-start-color', 'border-inline-start-style',
        'border-inline-start-width', 'border-inline-style', 'border-inline-width', 'border-left',
        'border-left-color', 'border-left-style', 'border-left-width', 'border-radius', 'border-right',
        'border-right-color', 'border-right-style', 'border-right-width', 'border-spacing',
        'border-start-end-radius', 'border-start-start-radius', 'border-style', 'border-top',
        'border-top-color', 'border-top-left-radius', 'border-top-right-radius', 'border-top-style',
        'border-top-width', 'border-width', 'bottom', 'box-decoration-break', 'box-shadow',
        'box-sizing', 'break-after', 'break-before', 'break-inside', 'caption-side', 'caret-color',
        'clear', 'clip', 'clip-path', 'color', 'color-scheme', 'column-count', 'column-fill',
        'column-gap', 'column-rule', 'column-rule-color', 'column-rule-style', 'column-rule-width',
        'column-span', 'column-width', 'columns', 'content', 'counter-increment', 'counter-reset',
        'cursor', 'direction', 'display', 'empty-cells', 'filter', 'flex', 'flex-basis',
        'flex-direction', 'flex-flow', 'flex-grow', 'flex-shrink', 'flex-wrap', 'float', 'font',
        'font-family', 'font-feature-settings', 'font-kerning', 'font-size', 'font-size-adjust',
        'font-stretch', 'font-style', 'font-variant', 'font-variant-ligatures',
        'font-variant-numeric', 'font-variation-settings', 'font-weight', 'gap', 'grid', 'grid-area',
        'grid-auto-columns', 'grid-auto-flow', 'grid-auto-rows', 'grid-column', 'grid-column-end',
        'grid-column-start', 'grid-gap', 'grid-row', 'grid-row-end', 'grid-row-start', 'grid-template',
        'grid-template-areas', 'grid-template-columns', 'grid-template-rows', 'hanging-punctuation',
        'height', 'hyphens', 'image-rendering', 'inline-size', 'inset', 'inset-block',
        'inset-block-end', 'inset-block-start', 'inset-inline', 'inset-inline-end',
        'inset-inline-start', 'isolation', 'justify-content', 'justify-items', 'justify-self', 'left',
        'letter-spacing', 'line-break', 'line-height', 'list-style', 'list-style-image',
        'list-style-position', 'list-style-type', 'margin', 'margin-block', 'margin-block-end',
        'margin-block-start', 'margin-bottom', 'margin-inline', 'margin-inline-end',
        'margin-inline-start', 'margin-left', 'margin-right', 'margin-top', 'mask', 'mask-image',
        'mask-position', 'mask-repeat', 'mask-size', 'max-block-size', 'max-height', 'max-inline-size',
        'max-width', 'min-block-size', 'min-height', 'min-inline-size', 'min-width', 'mix-blend-mode',
        'object-fit', 'object-position', 'offset', 'opacity', 'order', 'orphans', 'outline',
        'outline-color', 'outline-offset', 'outline-style', 'outline-width', 'overflow',
        'overflow-anchor', 'overflow-wrap', 'overflow-x', 'overflow-y', 'overscroll-behavior',
        'padding', 'padding-block', 'padding-block-end', 'padding-block-start', 'padding-bottom',
        'padding-inline', 'padding-inline-end', 'padding-inline-start', 'padding-left', 'padding-right',
        'padding-top', 'page-break-after', 'page-break-before', 'page-break-inside', 'perspective',
        'perspective-origin', 'place-content', 'place-items', 'place-self', 'pointer-events',
        'position', 'quotes', 'resize', 'right', 'rotate', 'row-gap', 'scale', 'scroll-behavior',
        'scroll-margin', 'scroll-padding', 'scroll-snap-align', 'scroll-snap-type', 'shape-outside',
        'tab-size', 'table-layout', 'text-align', 'text-align-last', 'text-decoration',
        'text-decoration-color', 'text-decoration-line', 'text-decoration-style',
        'text-decoration-thickness', 'text-indent', 'text-overflow', 'text-shadow', 'text-transform',
        'text-underline-offset', 'text-wrap', 'top', 'touch-action', 'transform', 'transform-origin',
        'transform-style', 'transition', 'transition-delay', 'transition-duration',
        'transition-property', 'transition-timing-function', 'translate', 'unicode-bidi',
        'user-select', 'vertical-align', 'visibility', 'white-space', 'widows', 'width',
        'will-change', 'word-break', 'word-spacing', 'word-wrap', 'writing-mode', 'z-index',
    ];

    /** Tetto dei rules di fromLegacy: le regole vecchie oltre il ventesimo si scartano. */
    private const LEGACY_MAX = 20;

    public const KEYS = ['when', 'target', 'child', 'nth', 'state', 'pseudo', 'css', 'attr', 'within', 'next', 'siblings', 'media'];

    public const CLASS_BODY = '\.nc-[a-z0-9]+(?:-[a-z0-9]+)*(?:__[a-z0-9-]+)?(?:--[a-z0-9-]+)?';
    private const CLASS_NAME = '/^' . self::CLASS_BODY . '$/D';
    public const U_CLASS = '/^\.u-[a-z][a-z0-9-]{0,40}$/D';
    public const CUSTOM_PROPERTY = '/^--[a-z][a-z0-9-]{0,60}$/D';
    public const INTEGER = '/^-?\d+$/D';
    public const AN_PLUS_B = '/^-?\d*n(?:[+-]\d+)?$/D';
    public const ATTR_NAME = '/^(?:data|aria)-[a-z][a-z0-9-]{0,40}$/D';
    /** Stato proprio is:<nome>, scritto dai comportamenti come classe is-<nome>. */
    public const IS_STATE = '/^is:([a-z][a-z0-9-]{0,30})$/D';
    public const ATTR_VALUE = '/^[a-z0-9_-]{1,60}$/D';
    /** Riferimento media:<file> come parola intera nel valore. */
    private const MEDIA_REF = '#(?<![^\s,])media:([A-Za-z0-9][A-Za-z0-9._-]{0,200})(?![^\s,])#';
    /** URL ammesso per un riferimento media: assoluto http(s) o relativo che inizia con "/". */
    private const MEDIA_URL = '#^(?:https?://|/)[^\s"\'()\\\\<>;{}]*$#D';

    /** Vero per una proprietà standard o una custom property (--nome). */
    public static function isProperty(string $name): bool
    {
        return in_array($name, self::PROPERTIES, true) || preg_match(self::CUSTOM_PROPERTY, $name) === 1;
    }

    /**
     * Controlla solo la struttura di style.custom; i valori delle dichiarazioni non si controllano qui (vedi valueError()).
     * @return list<ValidationError>
     */
    public static function errors(mixed $custom, string $base): array
    {
        if (!is_array($custom) || !array_is_list($custom)) {
            return [new ValidationError(
                path: $base,
                message: 'style.custom must be a list of rules',
                fix: 'use a list of at most ' . self::MAX_RULES . ' rules, each an object with css',
            )];
        }
        if (count($custom) > self::MAX_RULES) {
            return [new ValidationError(
                path: $base,
                message: 'too many rules',
                got: count($custom),
                fix: 'use at most ' . self::MAX_RULES . ' rules',
            )];
        }

        $errors = [];
        foreach ($custom as $i => $rule) {
            $at = $base . '/' . $i;
            if (!is_array($rule) || array_is_list($rule)) {
                $errors[] = new ValidationError(
                    path: $at,
                    message: 'rule must be an object',
                    fix: 'use an object with css and optional keys: ' . implode(', ', self::KEYS),
                );
                continue;
            }

            foreach (array_keys($rule) as $key) {
                if (!in_array($key, self::KEYS, true)) {
                    $errors[] = self::invalid($at . '/' . $key, 'unknown key', $key, self::KEYS);
                }
            }

            if (array_key_exists('when', $rule)) {
                $error = self::stateError($at . '/when', $rule['when']);
                if ($error !== null) {
                    $errors[] = $error;
                }
            }

            if (array_key_exists('target', $rule)) {
                $error = self::targetError($at . '/target', $rule['target']);
                if ($error !== null) {
                    $errors[] = $error;
                }
            }

            if (array_key_exists('within', $rule)) {
                if (!self::isClass($rule['within'])) {
                    $errors[] = self::invalid($at . '/within', 'unknown within', $rule['within'], self::classNames());
                }
                if (!array_key_exists('target', $rule)) {
                    $errors[] = new ValidationError(
                        path: $at . '/within',
                        message: 'within needs a target',
                        fix: 'add a target, or drop within',
                    );
                }
            }

            if (array_key_exists('child', $rule) && !is_bool($rule['child'])) {
                $errors[] = new ValidationError(
                    path: $at . '/child',
                    message: 'child must be a boolean',
                    got: $rule['child'],
                    fix: 'use true (direct child, >) or false (descendant)',
                );
            }

            if (array_key_exists('nth', $rule) && !self::isNth($rule['nth'])) {
                $errors[] = self::invalid(
                    $at . '/nth',
                    'unknown nth',
                    $rule['nth'],
                    ['first', 'last', 'odd', 'even', 'integer', 'an+b'],
                );
            }

            if (array_key_exists('state', $rule)) {
                $error = self::stateError($at . '/state', $rule['state']);
                if ($error !== null) {
                    $errors[] = $error;
                }
                if (!array_key_exists('target', $rule)) {
                    $errors[] = new ValidationError(
                        path: $at . '/state',
                        message: 'state needs a target',
                        fix: 'add a target, or use when for the node itself',
                    );
                }
            }

            if (array_key_exists('attr', $rule) && !self::isAttr($rule['attr'])) {
                $errors[] = new ValidationError(
                    path: $at . '/attr',
                    message: 'attr must be 1 to ' . self::MAX_ATTRS . ' pairs with a data-* or aria-* name',
                    got: $rule['attr'],
                    fix: 'use {"data-x": "value"} or {"aria-hidden": true}; values use only a-z, 0-9, _ and -',
                );
            }

            foreach (['next', 'siblings'] as $key) {
                if (!array_key_exists($key, $rule)) {
                    continue;
                }
                if (!self::isTarget($rule[$key])) {
                    $errors[] = self::invalid($at . '/' . $key, 'unknown target', $rule[$key], self::targetNames());
                }
                if (!array_key_exists('target', $rule)) {
                    $errors[] = new ValidationError(
                        path: $at . '/' . $key,
                        message: $key . ' needs a target',
                        fix: 'add a target: the ' . $key . ' element is taken from it',
                    );
                }
            }
            if (array_key_exists('next', $rule) && array_key_exists('siblings', $rule)) {
                $errors[] = new ValidationError(
                    path: $at . '/siblings',
                    message: 'next and siblings are exclusive',
                    fix: 'use next (adjacent, +) or siblings (any following, ~), not both',
                );
            }

            if (
                array_key_exists('media', $rule)
                && !(is_string($rule['media']) && array_key_exists($rule['media'], self::MEDIA))
            ) {
                $errors[] = self::invalid($at . '/media', 'unknown media', $rule['media'], array_keys(self::MEDIA));
            }

            if (array_key_exists('pseudo', $rule) && !in_array($rule['pseudo'], self::PSEUDOS, true)) {
                $errors[] = self::invalid($at . '/pseudo', 'unknown pseudo', $rule['pseudo'], self::PSEUDOS);
            }

            $css = $rule['css'] ?? null;
            if (!is_array($css) || array_is_list($css)) {
                $errors[] = new ValidationError(
                    path: $at . '/css',
                    message: 'css must be an object with at least one property',
                    fix: 'add at least one declaration, e.g. {"color": "#111"}',
                );
                continue;
            }
            foreach (array_keys($css) as $prop) {
                if (!is_string($prop) || !self::isProperty($prop)) {
                    $errors[] = new ValidationError(
                        path: $at . '/css/' . $prop,
                        message: 'unknown CSS property',
                        got: $prop,
                        fix: 'use a standard CSS property in kebab-case (background-color) or a custom property (--name)',
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * Selettore CSS di una regola già validata da errors(); $self è la classe del nodo (es. ".nc-x1").
     * Con più target (lista) restituisce un selettore per target, separati da virgola.
     * @param array<string,mixed> $rule
     */
    public static function selector(array $rule, string $self): string
    {
        $when = isset($rule['when']) ? self::stateCss($rule['when']) : '';
        $nth = isset($rule['nth']) ? self::nthSuffix((string) $rule['nth']) : '';
        $attr = isset($rule['attr']) ? self::attrCss($rule['attr']) : '';
        $pseudo = isset($rule['pseudo']) ? '::' . $rule['pseudo'] : '';

        if (!isset($rule['target'])) {
            return $self . $when . $nth . $attr . $pseudo;
        }

        $targets = is_array($rule['target']) ? $rule['target'] : [$rule['target']];
        $within = isset($rule['within']) ? ' ' . $rule['within'] : '';
        $child = ($rule['child'] ?? false) === true ? '>' : ' ';
        $state = isset($rule['state']) ? self::stateCss($rule['state']) : '';
        $sibling = match (true) {
            isset($rule['next']) => '+' . $rule['next'],
            isset($rule['siblings']) => '~' . $rule['siblings'],
            default => '',
        };

        $selectors = [];
        foreach ($targets as $target) {
            $selectors[] = $self . $when . $within . $child . $target . $nth . $state . $attr . $sibling . $pseudo;
        }

        return implode(',', $selectors);
    }

    /**
     * Query del media della regola, null se la regola non ha media.
     * @param array<string,mixed> $rule
     */
    public static function mediaQuery(array $rule): ?string
    {
        $media = $rule['media'] ?? null;

        return is_string($media) ? (self::MEDIA[$media] ?? null) : null;
    }

    /**
     * Suffisso CSS di uno stato fisso o parametrico (is:, has:, not:); null se fuori dalla grammatica.
     * not: accetta uno stato fisso, is: o has:, mai un altro not:.
     */
    public static function stateSuffix(mixed $state): ?string
    {
        if (!is_string($state)) {
            return null;
        }
        if (array_key_exists($state, self::STATES)) {
            return self::STATES[$state];
        }
        if (preg_match(self::IS_STATE, $state, $m) === 1) {
            return '.is-' . $m[1];
        }
        if (preg_match('/^has:(.+)$/D', $state, $m) === 1) {
            return self::isTarget($m[1]) ? ':has(' . $m[1] . ')' : null;
        }
        if (preg_match('/^not:(.+)$/D', $state, $m) === 1 && !str_starts_with($m[1], 'not:')) {
            $inner = self::stateSuffix($m[1]);

            return $inner === null ? null : ':not(' . $inner . ')';
        }

        return null;
    }

    /**
     * Codice dell'errore di un valore di dichiarazione, null se è ammesso.
     * Un riferimento media:<file> vale solo per le proprietà in URL_PROPERTIES.
     */
    public static function valueError(string $property, string|int|float $value): ?string
    {
        if (is_float($value) && !is_finite($value)) {
            return 'unsafe';
        }

        $text = (string) $value;
        $refs = count(self::mediaRefs($text));
        if ($refs > 0 && !in_array($property, self::URL_PROPERTIES, true)) {
            return 'media-property';
        }
        if ($refs > self::MAX_MEDIA_REFS) {
            return 'media-count';
        }

        $plain = (string) preg_replace(self::MEDIA_REF, 'none', $text);

        return Sanitizer::cssValue($plain) ? null : 'unsafe';
    }

    /**
     * Valore di dichiarazione pronto per il CSS: ogni media:<file> diventa url("...") con l'URL dato dal callback.
     * Restituisce null se il valore non è ammesso o se un URL non esiste o non è sicuro.
     */
    public static function compileValue(string $property, string $value, ?\Closure $media): ?string
    {
        if (self::valueError($property, $value) !== null) {
            return null;
        }

        $files = self::mediaRefs($value);
        if ($files === []) {
            return $value;
        }
        if ($media === null) {
            return null;
        }

        $urls = [];
        foreach ($files as $file) {
            $url = $media($file);
            if (!is_string($url) || preg_match(self::MEDIA_URL, $url) !== 1) {
                return null;
            }
            $urls[$file] = $url;
        }

        return (string) preg_replace_callback(
            self::MEDIA_REF,
            static fn (array $m): string => 'url("' . $urls[$m[1]] . '")',
            $value,
        );
    }

    /**
     * Peso di style.custom (byte stimati del CSS prodotto); 0 se la struttura non è valida.
     */
    public static function weight(mixed $custom): int
    {
        if (self::errors($custom, 'style.custom') !== []) {
            return 0;
        }

        $weight = 0;
        /** @var list<array<string,mixed>> $custom */
        foreach ($custom as $rule) {
            $weight += strlen(self::selector($rule, '.nc-xxxxxx')) + 2;
            foreach ($rule['css'] as $prop => $value) {
                $weight += strlen((string) $prop) + strlen((string) $value) + 2;
            }
            $media = self::mediaQuery($rule);
            if ($media !== null) {
                $weight += strlen($media) + 8;
            }
        }

        return $weight;
    }

    /**
     * Converte la forma vecchia (selettore → proprietà → valore). Un selettore fuori dalla grammatica si scarta.
     * @param array<string,mixed> $legacy
     * @return list<array<string,mixed>>
     */
    public static function fromLegacy(array $legacy): array
    {
        $rules = [];
        foreach ($legacy as $selector => $declarations) {
            if (count($rules) === self::LEGACY_MAX) {
                break;
            }
            $rule = self::parseLegacy((string) $selector, $declarations);
            if ($rule !== null) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /** @return array<string,mixed>|null */
    private static function parseLegacy(string $selector, mixed $declarations): ?array
    {
        if (!is_array($declarations) || preg_match(self::legacyPattern(), $selector, $m) !== 1) {
            return null;
        }

        $rule = [];
        $when = $m['when'] ?? '';
        if ($when !== '') {
            $name = array_search($when, self::STATES, true);
            if ($name === false) {
                return null;
            }
            $rule['when'] = $name;
        }

        $target = $m['target'] ?? '';
        if ($target !== '') {
            $rule['target'] = $target;
            if (($m['child'] ?? '') === ' > ') {
                $rule['child'] = true;
            }

            $nth = $m['nth'] ?? '';
            if ($nth !== '') {
                $rule['nth'] = match ($nth) {
                    ':first-child' => 'first',
                    ':last-child' => 'last',
                    default => substr($nth, 11, -1),
                };
            }

            $state = $m['state'] ?? '';
            if ($state !== '') {
                $name = array_search($state, self::STATES, true);
                if ($name === false) {
                    return null;
                }
                $rule['state'] = $name;
            }
        }

        $pseudo = ($m['pseudo'] ?? '') . ($m['legacyPseudo'] ?? '');
        if ($pseudo !== '') {
            if (!in_array($pseudo, self::PSEUDOS, true)) {
                return null;
            }
            $rule['pseudo'] = $pseudo;
        }

        $css = [];
        foreach ($declarations as $prop => $value) {
            if (is_string($value) || is_int($value) || is_float($value)) {
                $css[(string) $prop] = $value;
            }
        }
        if ($css === []) {
            return null;
        }
        $rule['css'] = $css;

        return $rule;
    }

    /** Grammatica dei selettori vecchi: & + when + (' > ' o ' ') + target + nth + state + pseudo. */
    private static function legacyPattern(): string
    {
        $states = self::alternation(array_values(self::STATES));
        $elements = self::alternation(self::ELEMENTS) . '(?![a-z0-9])';
        $target = '(?:' . $elements . '|' . self::CLASS_BODY . ')';
        $nth = ':first-child|:last-child|:nth-child\((?:odd|even|-?\d+|-?\d*n(?:[+-]\d+)?)\)';

        return '#^&(?P<when>' . $states . '*)'
            . '(?:(?P<child> > | )(?P<target>' . $target . ')(?P<nth>' . $nth . ')?(?P<state>' . $states . '*))?'
            . '(?:::(?P<pseudo>[a-z-]+)|:(?P<legacyPseudo>before|after))?$#D';
    }

    /** @param list<string> $items */
    private static function alternation(array $items): string
    {
        return '(?:' . implode('|', array_map(static fn (string $s): string => preg_quote($s, '#'), $items)) . ')';
    }

    private static function nthSuffix(string $nth): string
    {
        return match ($nth) {
            'first' => ':first-child',
            'last' => ':last-child',
            default => ':nth-child(' . $nth . ')',
        };
    }

    /** Suffisso di una lista di stati (when, state): stringa singola o lista di 1-3, in AND. */
    private static function stateCss(mixed $states): string
    {
        $list = is_array($states) && array_is_list($states) ? $states : [$states];
        $css = '';
        foreach ($list as $state) {
            $css .= (string) self::stateSuffix($state);
        }

        return $css;
    }

    /** @param array<string,mixed> $attr */
    private static function attrCss(array $attr): string
    {
        $css = '';
        foreach ($attr as $name => $value) {
            $css .= $value === true ? '[' . $name . ']' : '[' . $name . '="' . $value . '"]';
        }

        return $css;
    }

    /** Errore di when/state: una stringa o una lista di 1-3 stati validi. */
    private static function stateError(string $path, mixed $value): ?ValidationError
    {
        $states = is_array($value) && array_is_list($value) ? $value : [$value];
        if ($states === [] || count($states) > self::MAX_STATES) {
            return new ValidationError(
                path: $path,
                message: 'state list must have 1 to ' . self::MAX_STATES . ' states',
                got: count($states),
                fix: 'use one to ' . self::MAX_STATES . ' states, applied together',
            );
        }
        foreach ($states as $state) {
            if (self::stateSuffix($state) === null) {
                return self::invalid($path, 'unknown state', $state, self::stateNames());
            }
        }

        return null;
    }

    /** Errore di target: un elemento o una lista di 1-6 target distinti. */
    private static function targetError(string $path, mixed $value): ?ValidationError
    {
        $targets = is_array($value) && array_is_list($value) ? $value : [$value];
        if ($targets === [] || count($targets) > self::MAX_TARGETS) {
            return new ValidationError(
                path: $path,
                message: 'target list must have 1 to ' . self::MAX_TARGETS . ' targets',
                got: count($targets),
                fix: 'use at most ' . self::MAX_TARGETS . ' targets, or split the rule',
            );
        }
        foreach ($targets as $target) {
            if (!self::isTarget($target)) {
                return self::invalid($path, 'unknown target', $target, self::targetNames());
            }
        }
        if (count(array_unique($targets)) !== count($targets)) {
            return new ValidationError(
                path: $path,
                message: 'duplicate target',
                got: $value,
                fix: 'list each target once',
            );
        }

        return null;
    }

    /** @return list<string> */
    private static function stateNames(): array
    {
        return [...array_keys(self::STATES), 'is:<name>', 'has:<target>', 'not:<state>'];
    }

    /** @return list<string> */
    private static function targetNames(): array
    {
        return [...self::ELEMENTS, '.nc-<name>', '.u-<name>'];
    }

    /** @return list<string> */
    private static function classNames(): array
    {
        return ['.nc-<name>', '.u-<name>'];
    }

    /** @return list<string> */
    private static function mediaRefs(string $value): array
    {
        preg_match_all(self::MEDIA_REF, $value, $m);

        return $m[1];
    }

    /** Vero per un elemento (ELEMENTS) o una classe di progetto (.nc-) o di utilità (.u-). */
    private static function isTarget(mixed $target): bool
    {
        return is_string($target) && (in_array($target, self::ELEMENTS, true) || self::isClass($target));
    }

    /** Vero per una classe .nc-<name> o .u-<name>. */
    private static function isClass(mixed $class): bool
    {
        return is_string($class)
            && (preg_match(self::CLASS_NAME, $class) === 1 || preg_match(self::U_CLASS, $class) === 1);
    }

    /** Vero per un oggetto di 1-3 coppie data- o aria- con valore stringa oppure true. */
    private static function isAttr(mixed $attr): bool
    {
        if (!is_array($attr) || array_is_list($attr) || count($attr) > self::MAX_ATTRS) {
            return false;
        }
        foreach ($attr as $name => $value) {
            if (!is_string($name) || preg_match(self::ATTR_NAME, $name) !== 1) {
                return false;
            }
            if ($value !== true && (!is_string($value) || preg_match(self::ATTR_VALUE, $value) !== 1)) {
                return false;
            }
        }

        return true;
    }

    private static function isNth(mixed $nth): bool
    {
        if (is_int($nth)) {
            return true;
        }

        return is_string($nth)
            && (in_array($nth, ['first', 'last', 'odd', 'even'], true)
                || preg_match(self::INTEGER, $nth) === 1
                || preg_match(self::AN_PLUS_B, $nth) === 1);
    }

    /** @param list<mixed> $allowed */
    private static function invalid(string $path, string $message, mixed $got, array $allowed): ValidationError
    {
        return new ValidationError(
            path: $path,
            message: $message,
            got: $got,
            allowed: $allowed,
            fix: 'use one of: ' . implode(', ', $allowed),
        );
    }
}
