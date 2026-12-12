<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Schema\ValidationError;

/**
 * Liste chiuse di nc/element: tag, ruoli, attributi. Una sola fonte per il renderer, il validatore e il motore qualità.
 * Documentazione: store/content/docs/{it,en}/blocks-schema.md, sezione nc/element.
 */
final class ElementSpec
{
    /** Tag con figli: quelli di nc/section, più sezione e raggruppamento. */
    public const FLOW_TAGS = [
        ...SectionRenderer::TAGS,
        'article', 'search', 'address', 'hgroup', 'figure', 'figcaption', 'blockquote', 'ul', 'ol', 'li', 'dl', 'dt', 'dd',
    ];

    /** Tag di testo: solo content.text, niente figli. */
    public const TEXT_TAGS = [
        'p', 'span', 'small', 'strong', 'em', 'b', 'i', 'u', 's', 'mark', 'abbr', 'cite', 'q', 'dfn', 'code', 'kbd',
        'samp', 'var', 'sub', 'sup', 'time', 'bdi',
    ];

    /** Tag rifiutati che un blocco copre con le sue garanzie: il rimedio dell'errore nomina il blocco. */
    public const REPLACED_BY = [
        'a' => 'nc/button', 'button' => 'nc/button',
        'h1' => 'nc/heading', 'h2' => 'nc/heading', 'h3' => 'nc/heading', 'h4' => 'nc/heading', 'h5' => 'nc/heading', 'h6' => 'nc/heading',
        'img' => 'nc/image', 'picture' => 'nc/image', 'svg' => 'nc/icon',
        'video' => 'nc/video', 'audio' => 'nc/embed', 'iframe' => 'nc/embed', 'object' => 'nc/embed', 'embed' => 'nc/embed',
        'form' => 'nc/native-form', 'input' => 'nc/native-form', 'select' => 'nc/native-form', 'textarea' => 'nc/native-form',
        'label' => 'nc/native-form', 'fieldset' => 'nc/native-form', 'legend' => 'nc/native-form', 'output' => 'nc/native-form',
        'details' => 'nc/accordion', 'summary' => 'nc/accordion', 'dialog' => 'behaviors dialog', 'hr' => 'nc/divider',
        'table' => 'a dedicated block', 'script' => 'settings.script', 'style' => 'style.roles', 'template' => 'a dedicated block',
    ];

    /** Ruoli ammessi in attributes.role: struttura del documento, landmark e regioni live. Niente ruoli di widget. */
    public const ROLES = [
        'alert', 'article', 'banner', 'complementary', 'contentinfo', 'definition', 'document', 'feed', 'figure', 'generic',
        'group', 'img', 'list', 'listitem', 'log', 'main', 'marquee', 'navigation', 'none', 'note', 'presentation', 'region',
        'search', 'separator', 'status', 'term', 'timer',
    ];

    /** Ruoli di widget rifiutati, con il blocco o il comportamento che li fa davvero. */
    public const WIDGET_ROLES = [
        'button' => 'nc/button', 'link' => 'nc/button', 'checkbox' => 'nc/native-form', 'radio' => 'nc/native-form',
        'switch' => 'nc/native-form', 'textbox' => 'nc/native-form', 'combobox' => 'nc/native-form', 'listbox' => 'nc/native-form',
        'option' => 'nc/native-form', 'slider' => 'nc/native-form', 'spinbutton' => 'nc/native-form', 'searchbox' => 'nc/search',
        'tab' => 'nc/tabs', 'tablist' => 'nc/tabs', 'tabpanel' => 'nc/tabs', 'menu' => 'nc/menu', 'menubar' => 'nc/menu',
        'menuitem' => 'nc/menu', 'dialog' => 'behaviors dialog', 'alertdialog' => 'behaviors dialog', 'heading' => 'nc/heading',
        'form' => 'nc/native-form', 'application' => 'a dedicated block', 'tree' => 'a dedicated block', 'grid' => 'a dedicated block', 'table' => 'a dedicated block',
    ];

    /** Ruolo implicito del tag (header e footer come landmark di pagina, section come region). Assente: generic. */
    public const IMPLICIT_ROLES = [
        'p' => 'paragraph', 'strong' => 'strong', 'em' => 'emphasis', 's' => 'deletion', 'mark' => 'mark', 'dfn' => 'term',
        'code' => 'code', 'sub' => 'subscript', 'sup' => 'superscript', 'time' => 'time', 'abbr' => 'none', 'cite' => 'none',
        'address' => 'group', 'hgroup' => 'group', 'figure' => 'figure', 'figcaption' => 'none', 'blockquote' => 'blockquote',
        'ul' => 'list', 'ol' => 'list', 'li' => 'listitem', 'dl' => 'none', 'dt' => 'term', 'dd' => 'definition',
        'section' => 'region', 'article' => 'article', 'aside' => 'complementary', 'nav' => 'navigation', 'header' => 'banner',
        'footer' => 'contentinfo', 'main' => 'main', 'search' => 'search',
    ];

    /** Tag che ammettono solo alcuni ruoli espliciti (ARIA in HTML). Gli altri tag ammettono ogni ruolo di ROLES. */
    public const ROLE_TAGS = [
        'main' => ['main'],
        'header' => ['banner', 'group', 'none', 'presentation'],
        'footer' => ['contentinfo', 'group', 'none', 'presentation'],
        'nav' => ['navigation', 'none', 'presentation'],
        'aside' => ['complementary', 'feed', 'none', 'note', 'presentation', 'region', 'search'],
        'section' => [
            'alert', 'banner', 'complementary', 'contentinfo', 'document', 'feed', 'group', 'log', 'main', 'marquee',
            'navigation', 'none', 'note', 'presentation', 'region', 'search', 'status',
        ],
        'article' => ['article', 'document', 'feed', 'main', 'none', 'presentation', 'region'],
        'search' => ['search', 'group', 'none', 'presentation', 'region'],
        'ul' => ['list', 'group', 'none', 'presentation'],
        'ol' => ['list', 'group', 'none', 'presentation'],
        'li' => ['listitem', 'none', 'presentation', 'separator'],
        'dl' => ['group', 'list', 'none', 'presentation'],
        'dt' => ['term', 'listitem'],
        'dd' => ['definition'],
        'figcaption' => ['group', 'none', 'presentation'],
    ];

    /** Ruoli landmark, per i duplicati senza etichetta. */
    public const LANDMARK_ROLES = ['banner', 'complementary', 'contentinfo', 'main', 'navigation', 'region', 'search'];

    /** Ruoli su cui ARIA vieta un nome dato dall'autore (settings.label, aria-labelledby). */
    public const NAME_PROHIBITED = [
        'generic', 'none', 'presentation', 'paragraph', 'strong', 'emphasis', 'deletion', 'mark', 'code', 'subscript',
        'superscript', 'term', 'definition', 'time', 'caption',
    ];

    /**
     * aria-* ammessi e forma del valore: idrefs (id separati da spazi, al massimo IDREFS_MAX), bool ("true"/"false" o
     * booleano), int:<min>:<max>, oppure l'elenco dei token ammessi (aria-relevant: uno o più, separati da spazi).
     */
    public const ARIA = [
        'aria-labelledby' => 'idrefs', 'aria-describedby' => 'idrefs', 'aria-controls' => 'idrefs', 'aria-owns' => 'idrefs',
        'aria-details' => 'idrefs', 'aria-flowto' => 'idrefs',
        'aria-hidden' => 'bool', 'aria-atomic' => 'bool', 'aria-busy' => 'bool',
        'aria-live' => ['off', 'polite', 'assertive'],
        'aria-relevant' => ['additions', 'removals', 'text', 'all'],
        'aria-current' => ['page', 'step', 'location', 'date', 'time', 'true', 'false'],
        'aria-level' => 'int:1:99', 'aria-posinset' => 'int:1:9999', 'aria-setsize' => 'int:-1:9999',
        'aria-orientation' => ['horizontal', 'vertical'],
    ];

    /** aria-* validi solo con questi ruoli effettivi (esplicito, o implicito del tag). */
    public const ARIA_ROLES = [
        'aria-level' => ['listitem'],
        'aria-posinset' => ['listitem', 'article'],
        'aria-setsize' => ['listitem', 'article'],
        'aria-orientation' => ['separator'],
    ];

    /** aria-* di testo: vanno tradotti, quindi si scrivono in settings.label o come testo visibile. */
    public const ARIA_TEXT = ['aria-label', 'aria-description', 'aria-roledescription', 'aria-valuetext', 'aria-placeholder', 'aria-braillelabel'];

    /** aria-* di stato: li scrivono i comportamenti (toggle, dialog) o i blocchi interattivi, un valore fisso resta indietro. */
    public const ARIA_STATE = ['aria-expanded', 'aria-pressed', 'aria-selected', 'aria-checked', 'aria-modal', 'aria-disabled', 'aria-haspopup', 'aria-activedescendant', 'aria-invalid', 'aria-required'];

    /** Attributi globali rifiutati con la chiave del documento che li sostituisce. */
    public const MOVED = [
        'id' => 'settings.anchor', 'class' => 'settings.className', 'style' => 'style or style.roles', 'lang' => 'settings.lang',
        'title' => 'settings.label',
    ];

    public const DIR = ['ltr', 'rtl', 'auto'];
    public const TABINDEX_MIN = -1;
    public const TABINDEX_MAX = 99;
    public const IDREFS_MAX = 8;
    public const MAX_ATTRIBUTES = 24;

    /** data-*: minuscole, cifre e trattini; data-nc-* è riservato a Nucleo. */
    public const DATA_NAME = '/\Adata-(?!nc-)[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/';
    public const DATA_NAME_MAX = 64;
    public const DATA_VALUE_MAX = 1000;
    /** Valore che inizia con uno schema eseguibile, dopo aver tolto spazi e caratteri di controllo: rifiutato. */
    public const SCRIPT_SCHEME = '/\A(?:javascript|vbscript|data):/i';
    /** Un id citato da un aria-* idrefs. */
    public const IDREF = '/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/';
    /** datetime di time: data, ora, data e ora con fuso, durata. */
    public const DATETIME = '/\A(?:\d{4}(?:-\d{2}(?:-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,3})?)?(?:Z|[+-]\d{2}:?\d{2})?)?)?)?|\d{2}:\d{2}(?::\d{2})?|P(?:\d+[YMWD])*(?:T(?:\d+[HMS])+)?)\z/';

    public static function isTag(string $tag): bool
    {
        return in_array($tag, self::FLOW_TAGS, true) || in_array($tag, self::TEXT_TAGS, true);
    }

    public static function acceptsChildren(string $tag): bool
    {
        return in_array($tag, self::FLOW_TAGS, true);
    }

    /** Ruolo esplicito se ammesso, altrimenti quello implicito del tag. */
    public static function effectiveRole(string $tag, ?string $role): string
    {
        if ($role !== null && in_array($role, self::ROLES, true)) {
            return $role;
        }

        return self::IMPLICIT_ROLES[$tag] ?? 'generic';
    }

    public static function roleFitsTag(string $tag, string $role): bool
    {
        if (!isset(self::ROLE_TAGS[$tag])) {
            return in_array($role, self::ROLES, true);
        }

        return in_array($role, self::ROLE_TAGS[$tag], true);
    }

    /**
     * Attributi validi del tag, con il valore da stampare (null = attributo booleano), ordinati per nome.
     * Quelli non validi vengono scartati: gli errori li segnala errors().
     *
     * @param array<mixed> $attributes
     * @return array<string,?string>
     */
    public static function attributes(string $tag, array $attributes): array
    {
        return self::scanAttributes($tag, $attributes, '')[1];
    }

    /**
     * Valori idref validi, per nome aria-* (idrefs).
     *
     * @param array<mixed> $attributes
     * @return array<string,list<string>>
     */
    public static function idrefs(array $attributes): array
    {
        $out = [];
        foreach (self::ARIA as $name => $kind) {
            $ids = $kind === 'idrefs' ? self::idrefList($attributes[$name] ?? null) : null;
            if ($ids !== null) {
                $out[$name] = $ids;
            }
        }

        return $out;
    }

    /** @param array<mixed> $attributes */
    public static function tabindex(array $attributes): ?int
    {
        $number = self::wholeNumber($attributes['tabindex'] ?? null);

        return $number !== null && $number >= self::TABINDEX_MIN && $number <= self::TABINDEX_MAX ? $number : null;
    }

    /**
     * Errori di un nodo nc/element, con il suo path nel documento.
     *
     * @param array<string,mixed> $node
     * @return list<ValidationError>
     */
    public static function errors(array $node, string $path): array
    {
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $bind = is_array($node['bind'] ?? null) ? $node['bind'] : [];
        $attributes = is_array($settings['attributes'] ?? null) ? $settings['attributes'] : [];
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];
        $tag = $settings['tag'] ?? 'div';
        $effective = is_string($tag) && self::isTag($tag) ? $tag : 'div';
        $errors = [];

        if (!is_string($tag) || !self::isTag($tag)) {
            /* translators: %s: nome del blocco che copre il tag rifiutato, per esempio nc/button */
            $fix = is_string($tag) && isset(self::REPLACED_BY[$tag])
                /* translators: %s: nome del blocco che copre il tag, per esempio nc/button */
                ? sprintf(__('use %s instead', 'nucleo'), self::REPLACED_BY[$tag])
                : __('use one of the listed tags', 'nucleo');
            $errors[] = new ValidationError(
                "$path/settings/tag",
                __('this HTML tag is not in the closed list of nc/element', 'nucleo'),
                $tag,
                [...self::FLOW_TAGS, ...self::TEXT_TAGS],
                $fix,
                'element_tag_not_allowed',
            );
        }

        if (count($attributes) > self::MAX_ATTRIBUTES) {
            $errors[] = new ValidationError(
                "$path/settings/attributes",
                /* translators: %d: numero massimo di attributi su un elemento */
                sprintf(__('an element allows at most %d attributes', 'nucleo'), self::MAX_ATTRIBUTES),
                count($attributes),
                [],
                __('keep only the attributes you need', 'nucleo'),
                'element_attribute_not_allowed',
            );
        }
        $errors = [...$errors, ...self::scanAttributes($effective, $attributes, $path)[0]];

        if ($children !== [] && !self::acceptsChildren($effective)) {
            $errors[] = new ValidationError(
                "$path/children",
                __('this tag takes text only, not children', 'nucleo'),
                count($children),
                [],
                __('use content.text, or a grouping tag such as div', 'nucleo'),
                'element_children_not_allowed',
            );
        }

        if (in_array($effective, ['ul', 'ol', 'dl'], true)) {
            $allowed = $effective === 'dl' ? ['dt', 'dd', 'div'] : ['li'];
            $fix = $effective === 'dl'
                ? __('use an nc/element with tag dt, dd or div', 'nucleo')
                : __('use an nc/element with tag li', 'nucleo');
            foreach ($children as $i => $child) {
                $childTag = self::childTag($child);
                if ($childTag === null || !in_array($childTag, $allowed, true)) {
                    $errors[] = new ValidationError(
                        "$path/children/$i",
                        __('a list takes only the items of its kind as children', 'nucleo'),
                        $childTag ?? (is_array($child) ? ($child['type'] ?? null) : null),
                        $allowed,
                        $fix,
                        'element_child_invalid',
                    );
                }
            }
        }

        $label = (is_string($settings['label'] ?? null) && trim($settings['label']) !== '') || isset($bind['settings.label']);
        $role = is_string($attributes['role'] ?? null) ? $attributes['role'] : null;
        if ($label && in_array(self::effectiveRole($effective, $role), self::NAME_PROHIBITED, true)) {
            $errors[] = new ValidationError(
                "$path/settings/label",
                __('this role forbids a name given by the author, so settings.label is not printed as a name', 'nucleo'),
                $settings['label'] ?? null,
                [],
                __('add a role such as region or group, or use a sectioning tag', 'nucleo'),
                'element_label_prohibited',
            );
        }

        return $errors;
    }

    /**
     * Attributi di un elemento: errori e valori validi, in un solo passaggio.
     *
     * @param array<mixed> $attributes
     * @return array{0: list<ValidationError>, 1: array<string,?string>}
     */
    private static function scanAttributes(string $tag, array $attributes, string $path): array
    {
        $errors = [];
        $valid = [];
        $role = is_string($attributes['role'] ?? null) ? $attributes['role'] : null;
        foreach ($attributes as $key => $value) {
            $name = (string) $key;
            $result = self::checkAttribute($tag, $name, $value, $role, $path);
            if ($result['error'] !== null) {
                $errors[] = $result['error'];
            } else {
                $valid[$name] = $result['value'];
            }
        }
        ksort($valid);

        return [$errors, $valid];
    }

    /**
     * Un attributo: errore oppure valore da stampare (null = attributo booleano).
     *
     * @return array{error: ?ValidationError, value: ?string}
     */
    private static function checkAttribute(string $tag, string $name, mixed $value, ?string $role, string $path): array
    {
        $at = $path . '/settings/attributes/' . $name;
        $ok = static fn (?string $v): array => ['error' => null, 'value' => $v];
        $notAllowed = static fn (string $message, string $fix): array => [
            'error' => new ValidationError($at, $message, $name, [], $fix, 'element_attribute_not_allowed'),
            'value' => null,
        ];
        $invalid = static fn (string $message, array $allowed, string $fix): array => [
            'error' => new ValidationError($at, $message, $value, array_values($allowed), $fix, 'element_attribute_invalid'),
            'value' => null,
        ];

        if (preg_match('/\Aon/i', $name) === 1) {
            return $notAllowed(
                __('event handler attributes are not allowed', 'nucleo'),
                __('use behaviors or a site script (settings.script)', 'nucleo'),
            );
        }
        if (isset(self::MOVED[$name])) {
            return $notAllowed(
                __('this attribute has its own key in the document', 'nucleo'),
                /* translators: %s: chiave del documento che sostituisce l'attributo, per esempio settings.anchor */
                sprintf(__('use %s', 'nucleo'), self::MOVED[$name]),
            );
        }
        if (in_array($name, self::ARIA_TEXT, true)) {
            return $notAllowed(
                __('text aria attributes are translated, so they belong in the document text', 'nucleo'),
                __('use settings.label', 'nucleo'),
            );
        }
        if (in_array($name, self::ARIA_STATE, true)) {
            return $notAllowed(
                __('state aria attributes are written by behaviors or by interactive blocks', 'nucleo'),
                __('behaviors write this state', 'nucleo'),
            );
        }
        if (preg_match('/\A[a-z][a-z0-9-]*\z/', $name) !== 1) {
            return $notAllowed(
                __('attribute names are case-sensitive and written in lowercase', 'nucleo'),
                __('write the name in lowercase', 'nucleo'),
            );
        }

        if (str_starts_with($name, 'data-')) {
            if (preg_match(self::DATA_NAME, $name) !== 1 || strlen($name) > self::DATA_NAME_MAX) {
                return $notAllowed(
                    __('this data attribute name is reserved to Nucleo or too long', 'nucleo'),
                    __('use data-<name> with lowercase letters, digits and hyphens', 'nucleo'),
                );
            }
            if (is_bool($value)) {
                return $ok($value ? 'true' : 'false');
            }
            if (is_int($value) || is_float($value)) {
                return $ok((string) $value);
            }
            if (!is_string($value)) {
                return $invalid(
                    __('the data value must be text, a number or a boolean', 'nucleo'),
                    [],
                    __('write the value as text', 'nucleo'),
                );
            }
            if (strlen($value) > self::DATA_VALUE_MAX) {
                return $invalid(
                    /* translators: %d: lunghezza massima del valore in byte */
                    sprintf(__('the data value is longer than %d bytes', 'nucleo'), self::DATA_VALUE_MAX),
                    [],
                    __('shorten the value', 'nucleo'),
                );
            }
            if (preg_match('/[\x00-\x08\x0B-\x1F]/', $value) === 1) {
                return $invalid(
                    __('the data value contains control characters', 'nucleo'),
                    [],
                    __('remove the control characters', 'nucleo'),
                );
            }
            $squashed = (string) preg_replace('/[\s\x00-\x1F\x7F]+/', '', $value);
            if (preg_match(self::SCRIPT_SCHEME, $squashed) === 1) {
                return $invalid(
                    __('the data value starts with an executable scheme', 'nucleo'),
                    [],
                    __('write a plain value, not a javascript:, vbscript: or data: URL', 'nucleo'),
                );
            }

            return $ok($value);
        }

        if (str_starts_with($name, 'aria-')) {
            if (!isset(self::ARIA[$name])) {
                return $notAllowed(
                    __('this aria attribute is not in the closed list', 'nucleo'),
                    __('use one of the listed aria-* attributes, or behaviors for state', 'nucleo'),
                );
            }
            if (isset(self::ARIA_ROLES[$name]) && !in_array(self::effectiveRole($tag, $role), self::ARIA_ROLES[$name], true)) {
                return $invalid(
                    /* translators: %s: nome dell'attributo aria-*, per esempio aria-level */
                    sprintf(__('%s is not valid on this role', 'nucleo'), $name),
                    self::ARIA_ROLES[$name],
                    __('use a tag or a role that allows it', 'nucleo'),
                );
            }
            $kind = self::ARIA[$name];
            if ($kind === 'idrefs') {
                $ids = self::idrefList($value);
                if ($ids === null) {
                    return $invalid(
                        /* translators: %d: numero massimo di id */
                        sprintf(__('the value must be from 1 to %d ids separated by spaces', 'nucleo'), self::IDREFS_MAX),
                        [],
                        __('write the id of existing elements of the page', 'nucleo'),
                    );
                }

                return $ok(implode(' ', $ids));
            }
            if ($kind === 'bool') {
                if (is_bool($value)) {
                    return $ok($value ? 'true' : 'false');
                }
                if ($value === 'true' || $value === 'false') {
                    return $ok($value);
                }

                return $invalid(__('the value must be true or false', 'nucleo'), ['true', 'false'], __('write true or false', 'nucleo'));
            }
            if (is_string($kind) && str_starts_with($kind, 'int:')) {
                [, $min, $max] = explode(':', $kind);
                $number = self::wholeNumber($value);
                if ($number === null || $number < (int) $min || $number > (int) $max) {
                    return $invalid(
                        /* translators: %1$d: valore minimo, %2$d: valore massimo */
                        sprintf(__('the value must be a whole number from %1$d to %2$d', 'nucleo'), (int) $min, (int) $max),
                        [],
                        __('write a whole number in the range', 'nucleo'),
                    );
                }

                return $ok((string) $number);
            }
            $allowedValues = is_array($kind) ? $kind : [];
            $tokens = is_string($value) ? (preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: []) : [];
            $several = $name === 'aria-relevant';
            $valid = $tokens !== [] && ($several || count($tokens) === 1);
            foreach ($tokens as $token) {
                if (!in_array($token, $allowedValues, true)) {
                    $valid = false;
                }
            }
            if (!$valid) {
                return $invalid(
                    /* translators: %s: valori ammessi, separati da virgole */
                    sprintf(__('the value must be one of: %s', 'nucleo'), implode(', ', $allowedValues)),
                    $allowedValues,
                    __('use one of the listed values', 'nucleo'),
                );
            }

            return $ok(implode(' ', $tokens));
        }

        if ($name === 'role') {
            if (!is_string($value)) {
                return $invalid(__('the role must be text', 'nucleo'), self::ROLES, __('use one of the listed roles', 'nucleo'));
            }
            if (isset(self::WIDGET_ROLES[$value])) {
                return $invalid(
                    /* translators: %s: ruolo di widget, per esempio button */
                    sprintf(__('the role "%s" is a widget role', 'nucleo'), $value),
                    self::ROLES,
                    /* translators: %s: blocco o comportamento che realizza il ruolo, per esempio nc/button */
                    sprintf(__('use %s', 'nucleo'), self::WIDGET_ROLES[$value]),
                );
            }
            if (!in_array($value, self::ROLES, true)) {
                return $invalid(
                    /* translators: %s: ruolo non ammesso */
                    sprintf(__('the role "%s" is not in the list', 'nucleo'), $value),
                    self::ROLES,
                    __('use one of the listed roles', 'nucleo'),
                );
            }
            if (!self::roleFitsTag($tag, $value)) {
                return $invalid(
                    /* translators: 1: ruolo, 2: tag */
                    sprintf(__('the role "%1$s" does not fit the tag %2$s', 'nucleo'), $value, $tag),
                    self::ROLE_TAGS[$tag] ?? self::ROLES,
                    __('use a role that fits the tag', 'nucleo'),
                );
            }

            return $ok($value);
        }

        if ($name === 'dir') {
            if (!is_string($value) || !in_array($value, self::DIR, true)) {
                return $invalid(__('dir must be ltr, rtl or auto', 'nucleo'), self::DIR, __('use one of ltr, rtl, auto', 'nucleo'));
            }

            return $ok($value);
        }
        if ($name === 'hidden') {
            if ($value === true) {
                return $ok(null);
            }
            if ($value === 'until-found') {
                return $ok('until-found');
            }

            return $invalid(__('hidden is true or until-found', 'nucleo'), [true, 'until-found'], __('use until-found to keep the content searchable', 'nucleo'));
        }
        if ($name === 'inert') {
            if ($value === true) {
                return $ok(null);
            }

            return $invalid(__('inert is true only', 'nucleo'), [true], __('write inert as true, or leave it out', 'nucleo'));
        }
        if ($name === 'tabindex') {
            $number = self::wholeNumber($value);
            if ($number === null || $number < self::TABINDEX_MIN || $number > self::TABINDEX_MAX) {
                return $invalid(
                    /* translators: 1: valore minimo, 2: valore massimo */
                    sprintf(__('tabindex must be a whole number from %1$d to %2$d', 'nucleo'), self::TABINDEX_MIN, self::TABINDEX_MAX),
                    [],
                    __('use a value in the range, or leave it out', 'nucleo'),
                );
            }

            return $ok((string) $number);
        }
        if ($name === 'datetime') {
            if ($tag !== 'time') {
                return $invalid(__('datetime is allowed only on the time tag', 'nucleo'), ['time'], __('use the time tag, or leave datetime out', 'nucleo'));
            }
            if (!is_string($value) || preg_match(self::DATETIME, $value) !== 1) {
                return $invalid(
                    __('datetime must be a date, a time, a date with time, or a duration', 'nucleo'),
                    [],
                    __('write datetime in ISO 8601, for example 2026-12-12', 'nucleo'),
                );
            }

            return $ok($value);
        }

        return $notAllowed(
            /* translators: %s: nome dell'attributo non ammesso */
            sprintf(__('the attribute "%s" is not in the closed list', 'nucleo'), $name),
            __('use one of the listed attributes', 'nucleo'),
        );
    }

    /** @return ?list<string> id validi, oppure null. */
    private static function idrefList(mixed $value): ?array
    {
        if (!is_string($value)) {
            return null;
        }
        $ids = preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($ids === [] || count($ids) > self::IDREFS_MAX) {
            return null;
        }
        foreach ($ids as $id) {
            if (preg_match(self::IDREF, $id) !== 1) {
                return null;
            }
        }

        return $ids;
    }

    /** Intero da numero o da stringa numerica; null per il resto. */
    private static function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A-?\d{1,9}\z/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /** Tag di un figlio nc/element, altrimenti null. */
    private static function childTag(mixed $child): ?string
    {
        if (!is_array($child) || ($child['type'] ?? null) !== 'nc/element') {
            return null;
        }
        $settings = is_array($child['settings'] ?? null) ? $child['settings'] : [];
        $tag = $settings['tag'] ?? 'div';

        return is_string($tag) ? $tag : null;
    }
}
