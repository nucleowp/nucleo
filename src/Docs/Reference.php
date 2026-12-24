<?php

declare(strict_types=1);

namespace Nucleo\Docs;

defined('ABSPATH') || exit;

use Nucleo\Behaviors\Markup as Behaviors;
use Nucleo\Css\Breakpoints;
use Nucleo\Css\Motion;
use Nucleo\Css\PropertyMap;
use Nucleo\Sections\ParamTypes;
use Nucleo\Tokens\TokenSet;

/**
 * Argomenti di nucleo/catalog-get (topic): le regole che un agente deve conoscere senza leggere il codice.
 * Le parti che dipendono dal codice (token, proprietà di stile, breakpoint) si leggono dalle classi, non si copiano.
 * Testi in inglese, come le descrizioni delle ability.
 */
final class Reference
{
    /**
     * Livelli per realizzare un design, dal più vincolato al più libero: il componente PHP è l'ultimo.
     * Li citano le istruzioni del server MCP, nucleo/gap-report e il topic components; la regola R4.6 della guida li spiega.
     */
    public const LEVELS = 'block settings and style keys; design tokens; style.roles and style.parts; style.custom on the node; settings.className with the site stylesheet (styles/*.css); composition (the child blocks of nc/collection and nc/native-form, settings.icons, nc/element); behaviors on the node and the events and api of the blocks; '
        . 'components';

    public const TOPICS = [
        'documents', 'expressions', 'tokens', 'styles', 'bindings', 'visibility', 'data', 'theme', 'site-files', 'acknowledge', 'components', 'model', 'layouts',
    ];

    /**
     * @param array<string,array<int|string,mixed>> $tokens token correnti del sito (TokenSet::toArray)
     * @param string $themeCss CSS di base del tema attivo, vuoto se il tema non è nucleo-canvas
     * @param array<string,list<string>> $blockGroups blocco → gruppi di supports.style (topic styles)
     * @return array{topic:string,summary:string,rules:list<string>,data:array<string,mixed>}|null
     */
    public static function topic(string $name, array $tokens = [], string $themeCss = '', array $blockGroups = []): ?array
    {
        return match ($name) {
            'documents' => self::documents(),
            'expressions' => ExprTopic::topic(),
            'tokens' => self::tokens($tokens),
            'styles' => self::styles($blockGroups),
            'bindings' => self::bindings(),
            'visibility' => self::visibility(),
            'data' => self::data(),
            'theme' => self::theme($themeCss),
            'site-files' => self::siteFiles(),
            'acknowledge' => self::acknowledge(),
            'components' => self::components(),
            'model' => ModelTopic::topic(),
            'layouts' => LayoutsTopic::topic(),
            default => null,
        };
    }

    /**
     * Chiavi di stile dei gruppi dati, con proprietà CSS, selettore e valori ammessi.
     *
     * @param list<string> $groups gruppi di supports.style del blocco; vuoto = tutti
     * @return array<string,list<array{key:string,property:string,selector?:string,values?:list<string>,number:string}>>
     */
    public static function styleKeys(array $groups = []): array
    {
        $out = [];
        foreach (PropertyMap::keysByGroup() as $group => $keys) {
            if ($groups !== [] && !in_array($group, $groups, true)) {
                continue;
            }
            foreach ($keys as $key) {
                $out[$group][] = self::styleKey($group, $key);
            }
        }

        return $out;
    }

    /** @return array{key:string,property:string,selector?:string,values?:list<string>,number:string} */
    private static function styleKey(string $group, string $key): array
    {
        $motion = $group === 'motion';
        $values = $motion ? Motion::allowed($key) : PropertyMap::allowed($key);

        // Proprietà CSS: la prima dichiarazione prodotta da un valore di prova accettato.
        $property = '';
        foreach ([$values[0] ?? null, 2, '1s', 'opacity 200ms', 'grayscale(1)'] as $sample) {
            if ($sample === null) {
                continue;
            }
            $declaration = PropertyMap::declarations($key, $sample)[0] ?? '';
            if ($declaration !== '') {
                $property = (string) strstr($declaration, ':', true);
                break;
            }
        }

        $entry = ['key' => $key, 'property' => $property];
        $selector = PropertyMap::selector($key);
        if ($selector !== '') {
            $entry['selector'] = trim($selector);
        }
        if ($values !== []) {
            $entry['values'] = array_values(array_map('strval', $values));
        }

        $accepts = $motion ? Motion::accepts($key, 2) : PropertyMap::accepts($key, 2);
        $number = $accepts ? (PropertyMap::declarations($key, 2)[0] ?? '') : '';
        $entry['number'] = match (true) {
            $key === 'columns' => 'N becomes repeat(N,minmax(0,1fr)); a string is used as written',
            $key === 'resultsColumns' => 'N (1-12) becomes repeat(N,minmax(0,1fr)); per breakpoint {"base": 2, "lg": 4}',
            $number === '' => 'numbers not accepted',
            str_ends_with($number, ':2px') => 'a number gets px',
            str_ends_with($number, 'ms') => 'a number is in ms',
            default => 'a number is used without unit',
        };

        return $entry;
    }

    /**
     * @param array<string,array<int|string,mixed>> $tokens
     * @return array{topic:string,summary:string,rules:list<string>,data:array<string,mixed>}
     */
    private static function tokens(array $tokens): array
    {
        $defaults = TokenSet::defaults()->toArray();
        $keys = [];
        foreach ($defaults as $group => $values) {
            $keys[$group] = array_map('strval', array_keys($values));
        }

        return [
            'topic' => 'tokens',
            'summary' => 'Design tokens: fixed groups, default keys plus keys added by the site, and the optional group motion with the site @keyframes. A node value "$group.key" becomes var(--nc-group-key).',
            'rules' => [
                'The groups are a closed list: color, space, text, font, radius, shadow, container, fluid and rendering (data.keys lists the default keys of each), plus the optional motion, which holds only keyframes. A new key extends a scale: tokens-set {"space": {"20": 6}} creates $space.20 (keys: lowercase letters, digits and -, at most 48 per group). An unknown group returns invalid_tokens; a $group.key that does not exist is rejected in documents. data.current has the keys of the site.',
                'Formats: color = CSS color (#hex, rgb()/rgba(), hsl(), oklch(), var(--nc-*), transparent, currentColor, basic names); space = number of rem >= 0 (16px = 1rem); text = [minRem, maxRem] pair, fluid with clamp() between fluid.min and fluid.max px of viewport (group fluid = {min, max} integers from 240 to 3840, min < max, default 360-1920, no CSS variable; equal text values = fixed size); font = font stack; radius and shadow = CSS text with the same rules as node style values (no url(), image-set(), comments, unbalanced brackets or quotes); container = integer of px > 0; rendering = {smoothing: "auto" | "antialiased"}, default auto (the system text rendering), no CSS variable: antialiased adds -webkit-font-smoothing:antialiased and -moz-osx-font-smoothing:grayscale on body, which makes text thinner on macOS.',
                'CSS variables: --nc-<group>-<key> in :root, for example --nc-space-4, --nc-text-xl, --nc-container-lg. A $token in a node value is replaced by var(); a $name that is not a token is not replaced and produces invalid CSS: check data.keys.',
                'tokens-set merges the values sent with the saved tokens: send only the keys to change. null removes a key (back to the default, or gone if the key is new). site.json "tokens" in push is the whole set: it replaces the saved tokens (merged on the defaults), and only when it differs from tokensBase.',
                'Commas are allowed in tokens and in node style values (two shadows, rgba(), minmax(0, 1fr)).',
                'motion: tokens-set {"motion": {"keyframes": {"<name>": {"<step>": {"<property>": value}}}}} declares the @keyframes of the site, used as $motion.<name> in animation and animation-name (style keys, style.roles, style.custom). Up to 24 keyframes; name: lowercase letters, digits and -, starting with a letter, at most 25 characters, not a preset name (' . implode(', ', Motion::presets()) . ': the presets work as $motion.<preset> too). 1 to 12 steps (from, to or a percentage from 0% to 100%), 1 to 12 declarations per step, at most 2048 bytes of CSS per name. Properties as in style.custom, without --variables, all, animation* and transition*; values are numbers, tokens or CSS text. motion has no default and no CSS variable: data.current lists it only when the site has keyframes.',
                'Containers: nc/section inner width is container.lg; theme.json contentSize = container.lg, wideSize = container.xl.',
            ],
            'data' => [
                'keys' => $keys,
                'defaults' => $defaults,
                'current' => $tokens,
            ],
        ];
    }

    /** @return array{topic:string,summary:string,rules:list<string>,data:array<string,mixed>} */
    private static function documents(): array
    {
        return [
            'topic' => 'documents',
            'summary' => 'Document format: {"schema": 1, "kind", "root", "meta"?, "params"?} with a tree of nodes. doc-validate checks a document without saving it.',
            'rules' => [
                'kind: page, layout (header, footer, templates) or section (reusable section with params). '
                    . 'root is one node, usually nc/section for a page.',
                'Node: {"id", "type", "content"?, "settings"?, "style"?, "bind"?, "visibility"?, "behaviors"?, "children"?, "guide"?}. guide {"distinct": "<reason>"} marks a block that looks like another one but differs on purpose: nucleo guide no longer counts it as a repeated block (R1.5). The schema also accepts the legacy "ref" ("section:<id>", without children): use nc/section-ref instead. Any other key is rejected. At document level, "blocks" ({"<block>": version}) records block versions and is written by Nucleo.',
                'id: ^[a-z0-9]{1,12}$ (lowercase letters and digits, no dash or underscore), unique in the document. Keep ids stable: patches, acknowledgements and translations point to them.',
                'type: a registered block (catalog-list). content holds texts (translatable), settings the options, style the CSS keys of the groups of the block (topic styles). Keys that the manifest does not declare are rejected.',
                'children: array of nodes, only when the manifest says children true (any block) or lists the allowed types. children false: no children. parents lists where a block may stand (nc/collection-card only inside nc/collection).',
                'Icons of buttons and fields: settings.icons.<role> = {"name", "position", "only"} on any block whose catalog-get lists settings.icons.roles. name is a built-in or site icon (empty removes it), position one of the role\'s positions, only true keeps the text for screen readers only. It wins over the block\'s *Icon settings, which stay as presets; color and size go in style.roles on the icon role.',
                'Composition: when the design asks for another order or place of the pieces of a block, the pieces are child blocks. nc/collection: nc/collection-filter, -sort, -active, -apply, -views, -count, -reset, -header and -empty stand in any container inside the collection, or outside it with settings.target = id of the collection. nc/native-form: nc/form-field, nc/form-step and nc/form-actions, next to nc/form-part and nc/form-success, only inside the form. nc/element gives a tag and its attributes from closed lists, for a wrapper needed only for the tag or a data-* attribute. catalog-get lists children, parents and ancestor of each block.',
                'behaviors: a key of the node, on any block, for a common interaction in the browser: a list of up to ' . Behaviors::MAX . ' objects with type ' . implode(', ', Behaviors::TYPES) . '. Each one sets the class is-<state>, which style.custom reads with when or state "is:<state>". toggle {state (open), target ("self", {"anchor": "<settings.anchor of another node>"} or {"closest": "<block>", "role"?}), aria (' . implode(', ', Behaviors::TOGGLE_ARIA) . '), closeOnEscape, closeOnOutside}: a click, Enter or Space on the node switches the class on the target. inview {state (inview), once (true), threshold (' . implode(', ', Behaviors::THRESHOLDS) . ')}: the node enters the screen. scrolled {state (scrolled), offset (80, in px, 0-' . Behaviors::OFFSET_MAX . '), target ("self" or "root")}: the page scrolls past offset. dialog {state (open), label or labelledBy, closeOnOutside (true)}: the node is a modal dialog, hidden until a toggle that targets it opens it. The runtime loads only on the pages that use a behavior and has no animation: write transitions in the CSS. Quality rules a11y.behavior-trigger and a11y.dialog-name report wrong uses.',
                'Events and api of the blocks: interactive blocks publish events (CustomEvent "nc-<block>:<event>" on the block root) and api (methods of root.nc<Block>). catalog-get lists them per block.',
                'Links (settings.href, link params): http(s), mailto:, tel:, relative URL, or a reference that follows renames: home, page:<slug>, post:<slug>, <post-type>:<slug>, term:<taxonomy>/<slug>.',
                'Reusable section (kind section): params {"<name>": {"type", "default"?, "required"?, "label"?}}, name ^[a-z][a-z0-9_]{0,31}$. Types: text (string), html (string), link (string, as links above), color (a token "$color.<key>", no literal color), boolean, image ({"src", "alt"?}), list (up to 30 entries: all strings, or all objects whose values are strings, booleans or images; "fields" {"<name>": type} declares and checks the fields of the objects).',
                'Parameters reach the nodes in two ways. bind {"<content|settings|style>.<key>": {"source": "param", "field": "<name>"}} for any type (image field "<name>.alt" reads the alt; "visible" with a boolean removes the node). In style, a color parameter can also be the whole value: "background": "$param.<name>", also per breakpoint. Other types in style are rejected. bind {"repeat": {"source": "param", "field": "<list>"}} copies the node once per entry; inside, field "item" is the entry and "item.<field>" a field of an object entry. "equals" (a value) turns the param into true or false; "map" ({"<value>": result}) picks a result from the param, or from true/false after equals: so a boolean or a text can choose a background, a variant or a layout. An image param that is empty removes the node it fills.',
                'nc/section-ref inserts a section: settings {"section": "<slug>", "params": {"<name>": value}}. Ids inside the section are renamed per instance; errors inside point to the nc/section-ref node. The quality checks of the page read the sections expanded with the params of each instance: an h1, an image alt or a color inside a section counts for the page. push --dry-run expands the sections of the same push too, and checks the pages already on the site that use a section the push changes. The children of nc/section-ref take the place of the one nc/slot of the section: a card grid is one section with an nc/slot, filled with nc/section-ref cards.',
                'bind with other sources reads post, term, author, site or model fields (topic bindings). visibility hides by breakpoint or condition (topic visibility).',
            ],
            'data' => [
                'kinds' => [
                    'page', 'layout', 'section',
                ],
                'nodeKeys' => ['id', 'type', 'content', 'settings', 'style', 'bind', 'visibility', 'behaviors', 'children', 'guide'],
                'idPattern' => '^[a-z0-9]{1,12}$',
                'paramTypes' => ParamTypes::TYPES,
                'paramNamePattern' => '^[a-z][a-z0-9_]{0,31}$',
                'example' => [
                    'schema' => 1,
                    'kind' => 'section',
                    'params' => [
                        'title' => ['type' => 'text', 'default' => 'Our lines'],
                        'band' => ['type' => 'color', 'default' => '$color.surface'],
                    ],
                    'root' => [
                        'id' => 'band',
                        'type' => 'nc/section',
                        'style' => ['background' => '$param.band', 'padding' => '$space.8 0'],
                        'children' => [[
                            'id' => 'title',
                            'type' => 'nc/heading',
                            'content' => ['text' => 'Our lines'],
                            'settings' => ['level' => 2],
                            'bind' => ['content.text' => ['source' => 'param', 'field' => 'title']],
                        ]],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string,list<string>> $blockGroups
     * @return array{topic:string,summary:string,rules:list<string>,data:array<string,mixed>}
     */
    private static function styles(array $blockGroups = []): array
    {
        return [
            'topic' => 'styles',
            'summary' => 'Node style: keys grouped as in supports.style of each block (catalog-get <block> lists them), then style.parts and style.roles for the inner elements, style.custom for free rules on the node, settings.className with the site stylesheet for real CSS. Use the first that covers the case.',
            'rules' => [
                'A key is accepted only if its group is in the supports.style of the block. Otherwise: "style group X not supported by the block". To style a block without that group, wrap it in nc/container.',
                'Value: a string, a number or an object by breakpoint {base, md, lg, xl} (mobile first, min-width in data.breakpoints).',
                'Numbers: the field number of each key says how a number is written ("a number gets px", "a number is used without unit", "a number is in ms", "numbers not accepted"). values lists the accepted values or their form.',
                'Forbidden in string values: ; { } < > backslash, url(, image-set(, expression(, @import, /* */, unbalanced brackets or quotes and control characters. Commas are allowed (rgba(0, 0, 0, 0.4), minmax(0, 1fr), two shadows).',
                'Values equal to a token must use the token ($space.4): push reports the literal as an error.',
                'Keys with a selector style an inner element of the block (for example the links of nc/menu).',
                'style.parts.<part>: styles an inner element declared in the parts of the block manifest (catalog-get name). Inside a part use the normal style keys of the groups size, spacing, typography, color, border, effects, layout and motion, with breakpoints and states: parts {"label": {"fontWeight": 600}, "placeholder": {"color": "$color.muted"}, "check": {"width": "22px", "accentColor": "$color.primary"}}.',
                'style.roles.<role>: styles an inner element by its role in the anatomy of the block (catalog-get name gives anatomy: role → selector, element, states; with names, roles). It accepts every CSS property of style.custom, with tokens, breakpoint objects {base, md, lg, xl} and a state as a nested object: roles {"panel": {"width": {"base": "100%", "md": "20rem"}}, "link": {"color": "$color.text", "hover": {"color": "$color.primary"}}}. States: the list of style.custom; a state inside a state is rejected. Every part of style.parts is also a role, and the role rules come after the part rules. A role styles only an element the block renders: for a selector between two roles, an attribute or a pseudo-element use style.custom. Using it is normal, not a gap.',
                'Precedence: the blocks\' base CSS sits in @layer nc-base only when site-describe gives cssLayers: true; then the document style always wins over it. With cssLayers: false the base CSS competes by specificity with the document style, so style.roles and style.custom can need a more specific selector: nucleo check --visual is the check.',
                'style.custom: the level after style.parts and style.roles, for the selectors a role does not write (states of the node, attributes, siblings, pseudo-elements). Using it is normal, not a gap. A list of rules; Nucleo builds the selector from closed lists: when (state of the node), target (an HTML element, a .nc- class or a .u- class inside the node, or a list of up to 6), within (a .nc- or .u- class between the node and the target), child (true: direct child), nth (first, last, odd, even, a number or an+b), state (state of the target), attr (1-3 data-* or aria-* attributes, value [a-z0-9_-] or true), next (sibling right after the target, +) or siblings (following siblings, ~), pseudo (before, after, marker, placeholder, first-letter, first-line, selection, backdrop), media (hover, reduced-motion, print); css: standard CSS property or --variable → value. Every selected element stays inside the node. Example: custom [{"target": "input", "state": "checked", "next": "label", "pseudo": "before", "css": {"content": "counter(g, upper-alpha)"}}]. when and state take a state or a list of up to 3: ' . implode(', ', array_keys(\Nucleo\Css\CustomRules::STATES)) . ', is:<name> (class is-<name>), has:<target>, not:<state>. Tokens work, $motion.<name> in animation and animation-name; media:<file> in background-image, mask-image, list-style-image and their shorthands; url(), { } ; and @ do not. Weight: quality rule perf.css.custom. Do not report a use of style.custom: nucleo-gap-report is for what no level covers (' . self::LEVELS . ') or for a bug.',
                'settings.className and the site stylesheet: the level after style.custom, for real CSS: a free selector, @container, @supports, @font-face, a rule shared by many nodes or a relation between two blocks. settings.className works on any block: up to 8 lowercase class names of at most 41 characters, separated by one space, printed with the prefix u- ("filters" → class u-filters). The rules live in styles/<name>.css of the site folder (nucleo push) or go through site-css-set (capability edit_css; dryRun checks without saving). The CSS is analysed on save: @import, @charset, @namespace, external url(), expression() and "</style" are rejected, media only as url("media:<file>"). The site stylesheet is printed after every other Nucleo style and may use !important, which style.roles and style.custom do not accept. Quality rules: perf.site-css.budget warns over the policy css.siteBudget (40 KB by default), style.class.undefined warns for a class with no rule. Using it is normal, not a gap.',
                'State keys: <key>Hover styles the node on mouse hover and on keyboard focus inside it; <key>Current styles it while it has the class is-current (the entry of the visible section in nc/toc). Keys: color, background, border and its sides, boxShadow, opacity, filter, fontWeight, textDecoration. Same group and values as the base key. Example, logo grey then colored on hover: filter "grayscale(1)", filterHover "grayscale(0)", transition "filter 200ms".',
                'data.blocks: block → accepted style groups. data.groups: group → keys. A key works on a block only if its group is in the list of the block.',
                'In a reusable section a color parameter can be a whole style value: "background": "$param.<name>" (topic documents).',
                'Breakpoint objects work for the columns key of a layout too: {"base": 1, "md": 2, "lg": 4}. The same form works for resultsColumns of nc/collection.',
            ],
            'data' => [
                'breakpoints' => Breakpoints::DEFAULTS,
                'blocks' => $blockGroups,
                'groups' => self::styleKeys(),
            ],
        ];
    }

    /** @return array{topic:string,summary:string,rules:list<string>,data:array<string,mixed>} */
    private static function bindings(): array
    {
        return [
            'topic' => 'bindings',
            'summary' => 'bind: {"content.<key>"|"settings.<key>": {"expr": "<expression>", "fallback"?}} is the main form (topic expressions) and replaces a content or settings value with data. {"source", "field", "fallback"?} stays accepted. Inside a reusable section, "style.<key>" and "visible" are also accepted with source param.',
            'rules' => [
                'Expression form: {"content.text": {"expr": "post.title"}} reads the title; the fallback applies when the result is empty. The old form with source and field stays accepted.',
                'Empty value: the fallback is used; without fallback the value is an empty string and the node still renders (empty text, link without href). To hide the node, add a visibility condition {"is": "filled", "source", "field"} (topic visibility).',
                'Pages: binds that read the page itself (post, nucleo, acf, metabox, jetengine, author, site) are resolved when the page is saved, and the page is compiled again when a watched meta changes. Layouts, sections in layouts and cards: binds are read on every request from the current item (card) or the current object of the request.',
                'Escape: keys ending in src, url, href or poster are URLs (esc_url); content.html is HTML filtered with wp_kses_post; every other key is plain text (esc_html).',
                'source nucleo, field "<key>": a field of the content model of the current post type. image = URL of the attachment; select = labels of the chosen options, comma separated; relation = title of the first related item; boolean = "1" or empty; repeater = no text (see repeaters).',
                'Repeaters: "<key>.<index>.<subfield>" (index from 0) reads one row. For a variable number of rows use nc/repeater (topic data): its child repeats for each row and reads the row with source item.',
                'Cards and repeater rows are cached and shared by every visitor: bind sources user and query are not allowed there.',
                'source item: inside an nc/repeater row (subfields of the row, plus index from 1) or a card of a data source component (fields of the item).',
                'source post: title, excerpt, date, url, image (featured image URL), meta:<key> (raw post meta, scalar only). source author: name, bio, url. source site: name, description, url. source term: name, description, url, count, slug and the fields of the model on the taxonomy; in a card of nc/collection with source terms it reads the term of the card, elsewhere the term of the archive (topic data). source user: name (visitor logged in).',
                'source param: only inside a reusable section, reads a parameter of the nc/section-ref. bind "visible" with a param of type boolean removes the node when false.',
                'style.<key> works only with source param (inside a reusable section): "style.background": {"source": "param", "field": "band"} sets the style key to the parameter value; with any other source the key is rejected. For a color parameter "background": "$param.band" in style does the same (topic documents). The value passes the same checks as any style value.',
                'Arrays, objects, false and null are not values: they render as empty.',
            ],
            'data' => [
                'sources' => ['post', 'nucleo', 'item', 'author', 'site', 'term', 'user', 'acf', 'metabox', 'jetengine', 'param'],
            ],
        ];
    }

    /** @return array{topic:string,summary:string,rules:list<string>,data:array<string,mixed>} */
    private static function visibility(): array
    {
        return [
            'topic' => 'visibility',
            'summary' => 'visibility: {"breakpoints": {...}, "when": {"expr": "<expression>"}} hides a node by screen width, or when the expression is false (topic expressions). "when" as a list of conditions on visitor or field value stays accepted.',
            'rules' => [
                'Expression form: {"when": {"expr": "filled(post.pdf)"}} hides the node when the post has no file. when is one object here, not a list.',
                'breakpoints: {"base": false, "lg": true} hides the node from base up to lg (CSS, the HTML stays in the page).',
                'when: list of conditions, all must hold (AND). The node is printed on the server only if they hold.',
                'Visitor conditions: {"is": "logged_in"}, {"is": "logged_out"}, {"is": "role:<slug>"}, {"is": "not_role:<slug>"} (true when the visitor lacks the role; anonymous visitors pass). Not allowed in cards (nc/query, nc/collection) and repeater rows.',
                'Field conditions: {"is": "filled"|"empty", "source": "<source>", "field": "<field>"}. Sources: post, nucleo, item, acf, metabox, jetengine, author, site, term (term reads the archive term of the request). Fields as in bind (topic bindings). filled = the value is not empty; for a repeater (source nucleo, field = repeater key) filled = at least one row. Allowed everywhere, also in cards and repeater rows (source item).',
                'Examples: hide the PDF button when there is no file: {"is": "filled", "source": "nucleo", "field": "pdf"}. Hide a block of the composition when the repeater is empty: {"is": "filled", "source": "nucleo", "field": "composizione"}.',
                'A reusable section can also remove a node with bind "visible" and a boolean parameter.',
            ],
            'data' => [
                'conditions' => ['logged_in', 'logged_out', 'role:<slug>', 'not_role:<slug>', 'filled', 'empty'],
            ],
        ];
    }

    /** @return array{topic:string,summary:string,rules:list<string>,data:array<string,mixed>} */
    private static function data(): array
    {
        return [
            'topic' => 'data',
            'summary' => 'Dynamic data in templates. Main form for filters and sorts (topic expressions): settings.where: {"expr": "<expression>"} and settings.orderBy: [{"expr", "dir"}]. Also repeaters, related posts, lists of terms, card grids, breadcrumbs.',
            'rules' => [
                'Expression form: settings.where {"expr": "item.end >= today"} keeps the items that end today or later. Older where lists ({field, op, value}) and orderby/then stay accepted.',
                'nc/repeater, settings.field = repeater key of the content model: the only child is the row, repeated for each row of the current post (the post of the card inside nc/query or nc/collection). In the row: bind {"source": "item", "field": "<subfield>"} and "index" (from 1; a subfield named index wins). Image subfields are URLs, relations the title of a published item. tag div|ul|ol; empty = text with no rows ("" prints nothing). The row follows the card rules. Nested repeater (two levels at most): in the row, an nc/repeater with settings.field = key of a sub-repeater of that row ("sessions", not "schedule.0.sessions"); its rows read bind {"source": "item", "field": "<subfield>"}. A dotted item field ("sessions.0.title", index from 0) reads one cell of a sub-repeater.',
                'nc/query, settings.relatedTo = taxonomy: published posts that share at least one term of that taxonomy with the current post, without the current post and without password-protected posts ("from the same line"). Type: the type of the current post when postType is "post" (the default) or a type without that taxonomy; otherwise settings.postType. Read on every request and cached until content changes. empty "" prints nothing when there are no results.',
                'nc/query, settings.relatedTo = "field:<key>": the items chosen in the relation field <key> of the current post, in the saved order (relation lists as cards). settings.where on nc/query and nc/collection: fixed filter [{field, op, value}] on model fields, op eq|neq|in|not_in|gt|gte|lt|lte|filled|empty, value "today" = site date. nc/collection settings.archive true = only the current term on a term archive layout. Model types with public false can be listed.',
                'Binds of every source accept format (PHP date format for date fields), equals and map (compare the saved value, for a select the value, not the label). post fields also: image.alt, tax:<taxonomy> (term names, empty without terms). visibility.when also accepts equals, not_equals and in with value, also inside cards. A field that does not exist for post, term, author, site or nucleo is the validation error unknown_field.',
                'Ordering by field:<key> (nc/query and nc/collection) keeps the contents without that field: first with order asc, last with desc (use settings.then for a second key); nc/query settings.order asc|desc. settings.where also accepts field "tax:<taxonomy>" with eq|neq|in|not_in and slug values: a fixed term. relatedTo "field:<key>" looks for the relation in every model type: set postType to the type the relation points to.',
                'Binds also accept case (lower|upper|capitalize, for example month names in lowercase after format) and template (text with {value}, for example "Register by {value}"; empty value = empty result). post date with format is formatted from the raw date. An image or link whose src/href comes from a bind needs no static value. nc/post-title tag h1-h6 or p.',
                'Reports from gap-report that failed or were rate limited are retried automatically by WP-Cron; gap-list shows sent, issue and issueNumber: an entry with issue has reached the team, do not report it again.',
                'Bind with parts instead of source/field: up to 6 values in one text, each with its own format/template, empty ones skipped, joined by separator (default " · "). template can be {zero?, one, other} to choose singular and plural from the number. nucleo <key>.count = rows of a repeater or published items of a relation (0 when empty).',
                'nc/query and nc/collection settings.then + thenOrder: second sort key (for example orderby field:year, then menu_order). nc/query accepts an nc/collection-empty child next to the card for a styled empty state.',
                'Reserved areas: login, registration, password reset and approval stay with WordPress (default role without access, then promote). Nucleo adds source user (read only, logged-in user: name, firstName, lastName, email, avatar, role, logoutUrl; always loginUrl, registerUrl, lostPasswordUrl; meta:<key> only for user meta registered with show_in_rest), nc/query settings.author "current" and where {field, is: "current_user"} (nc/query only), site-options-set loginBrand. Anything else (for example editing the profile on the site) is a site component written with the CLI, with the user\'s consent.',
                'gap-list queue.overdue true means WP-Cron is not running: gap-report with resend true and no need sends the waiting reports now.',
                'nc/search settings.target = "<prefix>_<key>" of the search filter of an nc/collection on the page: the form refreshes that collection instead of searching the site.',
                'nc/post-meta, fields "tax:<taxonomy>": linked terms of the current post, only for public taxonomies. settings.terms "chips" shows them as chips (token colors); "text" as a comma list.',
                'nc/breadcrumbs: homeLabel, archive (post type archive after Home; skipped when it is the home URL), parent {label, href} (a page, for example page:products, instead of the archive), taxonomy (a public taxonomy: the first term of the post in name order, with its parents; there is no primary term). Order: Home, parent or archive, terms, parent posts, current.',
                'nc/collection, settings.source "terms": the terms of a public taxonomy as cards, without PHP (product lines, categories, areas). settings.taxonomy = slug of the taxonomy. parent: "" all levels (default), "0" top level only, "<slug>" the direct children of that term. hideEmpty: true (default) hides terms without published posts of their own (a parent whose posts are all in its children is hidden too). parent accepts only "", "0" or an existing slug: any other value is rejected. orderby: name (default), slug, count or field:<key> (number, date, text or select field of the model on the taxonomy; terms without that field are left out); order asc (default) or desc. perPage and paging as for posts; only a filter of type search is allowed (it searches the term name), no sorts.',
                'Card of a term (source terms): bind {"source": "term", "field": ...} reads the term of the card: name, description, url (link to the term archive), count (published posts), slug, or the key of a field of the model on the taxonomy (image = URL of the attachment). Example: nc/image with bind content.src {"source": "term", "field": "image"}, nc/button with bind settings.href {"source": "term", "field": "url"}. Post blocks (nc/post-title, nc/post-image, nc/post-meta, nc/repeater) and the sources post, nucleo, item, author, acf, metabox, jetengine are not allowed in a term card.',
                'Grid of nc/collection: style.resultsColumns (group results) fixes the number of columns, also per breakpoint: {"base": 2, "lg": 4} = 2 columns on phones, 4 from lg. rowsColumns does the same for the rows view (default 1 column). resultsGap sets the space between cards. Without resultsColumns the columns fit the width (minimum 16rem: 1 column on phones); settings.cardSize "small" lowers the minimum to 9rem (2 columns on phones) without fixing the number.',
                'Visibility by field value: topic visibility.',
                'Data that no native block reads: a data source component with nc/collection (topic components).',
                'Email of nc/native-form: "to" = admin (default), an email address, or field:<field>; "replyTo" = field:<field>; settings.redirect = page shown after sending.',
            ],
            'data' => [],
        ];
    }

    /** @return array{topic:string,summary:string,rules:list<string>,data:array<string,mixed>} */
    private static function theme(string $themeCss): array
    {
        return [
            'topic' => 'theme',
            'summary' => 'Base HTML and CSS around the documents. Block markup and block CSS: catalog-get <block>, fields markup and css.',
            'rules' => [
                'Page shell (nucleo-canvas): header area layout (or a basic <header class="site-header"> without one), then <div id="main"> around a Nucleo page (the document has its own main) or <main id="main"> around single, archive, search and 404 layouts, with the before-content and after-content areas inside, then the footer area. No extra width or padding around documents: the width comes from nc/section.',
                'nc/section: <tag class="nc-section"><div class="nc-section__inner">children</div></tag>. The inner box has max-width var(--nc-container-lg), margin-inline auto and padding-inline var(--nc-space-4). Background and padding of the section go on the full-width outer tag.',
                'A section whose direct children include at least one section becomes a transparent wrapper: its inner box loses max-width and padding so the child sections reach the edges. Its other direct children (containers, headings, images) also go full width. Keep only sections as children of a wrapper, or give the other children their own section; for a single element set maxWidth "$container.lg", margin "0 auto" and padding on it.',
                'Links: the theme sets a { color: var(--nc-color-primary) } and keeps the browser underline. Remove it with textDecoration "none" on the block that has the typography group (nc/button and menu links have their own style).',
                'Box sizing is border-box everywhere. Headings use --nc-font-heading, body text --nc-font-body and --nc-text-base, line-height 1.6.',
                'LCP: Nucleo gives fetchpriority high to the first image of the page that is not decorative. Do not set it by hand.',
            ],
            'data' => [
                'css' => $themeCss,
            ],
        ];
    }

    /** @return array{topic:string,summary:string,rules:list<string>,data:array<string,mixed>} */
    private static function siteFiles(): array
    {
        return [
            'topic' => 'site-files',
            'summary' => 'Files of site-export, site-import and nucleo pull/push: relative path → JSON text.',
            'rules' => [
                'Site limits (rate limits, perPage, file sizes, budgets): nucleo-site-describe "policy" lists every key with value, default, min and max. Change one with nucleo-site-options-set {"policy": {"<key>": n}} between min and max (the whole map is replaced; site.json carries it in site.policy). Above max, or a readonly key, is a boundary: do not report it as a gap.',
                'Folders: sections/<slug>.json, pages/<slug>.json, posts/<slug>.json, layouts/<slug>.json, menus/<slug>.json, media/manifest.json, rules/assets.json, site.json. The site stylesheet is in styles/<name>.css: nucleo push sends it with site-css-set (topic styles).'
                    . ' Content items and terms (content/<type>/<slug>.json, terms/<taxonomy>.json) go through content-upsert and terms-set (nucleo push does it). Their files carry their own "base" (the hash read by nucleo pull), not the base of site.json: a conflict on them is solved with nucleo pull (pull --only does not take content/ and terms/) or nucleo push --force <file>.',
                'Document file: {"schema": 1, "kind": "page"|"layout"|"section"'
                    . ', "meta": {...}, "params"?: {...} (sections), "root": {node}, "wp": {...}}.',
                'wp block (required): slug, postType (page, post, nucleo_layout, nucleo_section), title, status ("publish" publishes, anything else is a draft); optional lang and translations {lang: path}. Pages: parent, the slug or path of the parent page ("azienda", "chi-siamo/azienda"), null for a top-level page (export writes it); without the key the parent stays as it is. The parent file is imported before its children; a parent neither on the site nor in pages/ (same language) gives an error, so does a cycle; a published child of an unpublished parent gives a warning. Menus, links and layout conditions then use the path ("page:azienda/controllo-qualita").',
                'meta keys read by Nucleo: layouts area (header, footer, before-content, after-content, single, archive, search, notfound'
                    . '; with WooCommerce also product and product-archive) and conditions {include, exclude, priority} (condition types and format: topic layouts)'
                    . '. Other keys are kept and ignored: meta.layout has no effect. A page always gets the header and footer layouts whose conditions match it; to remove them on one page, exclude the page in the layout conditions.',
                'meta.seo {title, description, image, noindex} sets the SEO of a document. It is ignored when Yoast or Rank Math is active. title, description, image and every value inside schema also take {"expr": "..."}, evaluated on each request.',
                'SEO of content without a document (posts, custom types) and of term archives: put meta.seo with expressions in the single or archive layout, for example title {"expr": "post.title"}, description {"expr": "post.excerpt"}, or term.name and term.description. Per field: document, then layout, then WordPress. Fixed text in a layout is ignored. og:image falls back to the featured image. To leave whole taxonomies, post types or authors out of the sitemap: nucleo-settings-set seo.sitemapExclude {taxonomies, postTypes, authors}; it does not add noindex, meta.seo.noindex on the archive layout does. Archives of terms, post types and authors and the posts page get a canonical link with the current page and without filters or sorting.',
                'meta.seo.schema: list of schema.org nodes of the page (Service, Product, ContactPage...), each with @type. The string "@business" in a node points to the business of the site (nucleo-site-options-set business), which is also printed on the homepage. A BreadcrumbList from the page parents is added to every page except the homepage; meta.seo.breadcrumbs false turns it off, and a page with nc/breadcrumbs keeps the one of the block. Pages with noindex, true or {expr}, from the document or from a layout, leave the WordPress sitemap. All of this is off when Yoast or Rank Math is active.',
                'Import order: site.json (tokens, then site options at the end), media/manifest.json, menus (created empty), sections (a section inserted in another first), pages, posts, layouts, then menu items, rules/assets.json, languages, site options. A page created in the same import resolves page:<slug> in the next files and in the menu items.',
                'Each file is created or updated by postType and slug. A file whose post changed on the site after the export (site.json "base" hash), for example with doc-patch or layout-conditions-set, and not locally is skipped with a warning: the site version stays. A file changed both locally and on the site is skipped with code conflict. The page parent counts as part of the document. To keep the site version: nucleo pull --only <file> rewrites that file and its base (a different local copy goes to .nucleo-backup/), then apply your change again. To overwrite the site version: nucleo push --force <file> (site-import force: ["<file>"]; force true overwrites every file). nucleo push writes the new base (base, tokensBase, siteBase) into site.json after a successful push, so the next push does not conflict with its own changes.',
                'site.json "site" (title, tagline, homepage, postsPage, language, dateFormat, timeFormat): with "siteBase" only the keys changed locally since the last pull or push are written. A key changed only on the site (for example with site-options-set) stays as it is on the site, also in the following pushes, until a pull brings it into site.json. A key changed both locally and on the site gives code conflict; force (or force ["site.json"]) writes it. dateFormat and timeFormat are PHP date formats ("j F Y", "H:i"), as in site-options-set.',
                'Menu file menus/<slug>.json: {"name", "items": [{"label", one of page | post | ref | url, "children"?}]}. page and post take a slug (a child page takes its path, "services/consulting"); ref takes <post-type>:<slug> for any public content type, term:<taxonomy>/<slug>, archive:<post-type> or home; url is for external links. Items to content, terms and archives are stored by ID: links stay correct when a slug changes; home is stored as the site address. Export skips items whose target is unpublished, deleted or private (site-export "skipped"). menu-set takes the same items.',
                'dryRun counts creations and updates without writing and returns the same errors per file: read them before the real import.',
                'Errors are per file and do not stop the other files: {file, message, code: error|conflict|duplicate|not_json, guide?}.',
                'site-import accepts acknowledge per file path; nucleo push --acknowledge <file> sends it after a confirmation typed by a human in the terminal (refused without a TTY). See topic acknowledge.',
                'References in files: links page:<slug>, <post-type>:<slug>, term:<taxonomy>/<slug>, home; media "media:<file name>" (resolved through media/manifest.json); sections by slug in nc/section-ref; menus in nc/menu settings.menu as "menu:<slug>" or the plain slug ("principale"), the slug being the menus/<slug>.json file name or the slug given to menu-set; doc-create and doc-patch accept the slug too and store the menu ID.',
            ],
            'data' => [
                'order' => ['site.json', 'media/manifest.json', 'menus/', 'sections/', 'pages/', 'posts/', 'layouts/', 'menu items', 'rules/assets.json', 'site options'],
                'postTypes' => ['page', 'post', 'nucleo_layout', 'nucleo_section'],
            ],
        ];
    }

    /** @return array{topic:string,summary:string,rules:list<string>,data:array<string,mixed>} */
    private static function acknowledge(): array
    {
        return [
            'topic' => 'acknowledge',
            'summary' => 'acknowledge: [{"rule", "node", "reason"}] accepts a blocking quality issue with a reason (for example the user consent).',
            'rules' => [
                'Accepted by doc-create, doc-patch, doc-publish and quality-check, and by site-import per file path. nucleo push --acknowledge asks a human to confirm each entry in the terminal and is refused without a TTY.',
                'Saved with the document (post meta _nucleo_ack of that document), one entry per rule and node. It stores a fingerprint of the node: it stays valid for later saves, imports and recompilations while the node does not change; when the node changes (content, settings, style), is removed or fixed, the entry is dropped and a new confirmation is needed.',
                'Reusable sections: an acknowledge given when saving the section covers only the section document. Each page or layout that inserts the section needs its own acknowledge, with node = id of its nc/section-ref node: it covers every node inside that instance. One per instance, because parameters (colors, texts) can change the result.',
                'Some rules cannot be forced: acknowledge does not cover them, fix the issue.',
                'Ask the user before acknowledging accessibility or consent issues and put the answer in reason.',
            ],
            'data' => [],
        ];
    }

    /** @return array{topic:string,summary:string,rules:list<string>,data:array<string,mixed>} */
    private static function components(): array
    {
        return [
            'topic' => 'components',
            'summary' => 'PHP components (nucleo component new): data sources, actions and blocks, in the site plugin nucleo-components, deployed outside MCP. It is the only place for PHP of the site, and the last level: for data or actions on the server that no block gives.',
            'rules' => [
                'A component is the last level. Before it, in this order: ' . substr(self::LEVELS, 0, -strlen('; components')) . '. Stop at the first level that covers the case: every level before the component is a normal way, not a gap (rule R4.6 of nucleo-guide; topics styles and documents). Style and browser behavior never need a component.',
                'Registration: data sources and actions through the hook nucleo/register_components, blocks through nucleo/register_blocks. nucleo component new writes the code and the registration for all three kinds; nucleo-components-list shows data sources and actions, catalog-get shows component blocks with the core ones.',
                'Data source (component new data-source): returns items (arrays) for nc/collection with source component; the card reads them with bind source item. Read on every request, cached for schema().ttl seconds.',
                'Action (component new action): runs when an nc/native-form is submitted.',
                'Block (component new block): its renderer runs when the document is saved and returns static HTML. It is not called on each request and does not see the current post, so it cannot render per-post data. For per-post data use binds, nc/repeater, nc/query with relatedTo, nc/post-meta, or a data source with nc/collection.',
                'Component code never travels through MCP, REST or push: nucleo component deploy copies it locally; on other environments a person deploys it.',
                'No mu-plugins, no code in functions.php or in the theme, no snippet plugins, no CSS or scripts printed in wp_head or wp_footer. They escape push, pull, quality checks and the asset optimizer, and theme updates overwrite them. When no level covers the case, tell the user it is a Nucleo gap, report it with nucleo-gap-report, propose the closest native way and write a component only with their consent.',
            ],
            'data' => [],
        ];
    }
}
