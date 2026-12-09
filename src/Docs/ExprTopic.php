<?php

declare(strict_types=1);

namespace Nucleo\Docs;

defined('ABSPATH') || exit;

use Nucleo\Expr\Library;
use Nucleo\Expr\Limits;
use Nucleo\Expr\Wp\Destination;

/** Topic "expressions" di nucleo/catalog-get: forma expr, grammatica, radici, errori e destinazioni (docs/contracts/expr.md, expr-integration.md). */
final class ExprTopic
{
    /** @return array{topic:string,summary:string,rules:list<string>,data:array<string,mixed>} */
    public static function topic(): array
    {
        return [
            'topic' => 'expressions',
            'summary' => 'Expression language (expr): {"expr": "<expression>"} is the main form wherever a document reads data: bind, visibility.when, settings.where, settings.orderBy, when of native form fields. Older forms stay accepted.',
            'rules' => [
                'Form: {"expr": "<expression>"} in bind (with an optional fallback), visibility.when (one object, not a list), settings.where, settings.orderBy ([{"expr", "dir"}], dir asc or desc, at most 3 entries) and when of native form fields. Older keys (source, field, is, op, value...) stay accepted. expr alone in its object: mixing it with older keys is expr_mixed_form.',
                'Grammar: root.field, [n] (index), [*] (every element, flattened one level), [\'name\'] (a name with a hyphen, a dot or uppercase, for example post.tax[\'product-line\']), value |filter:args, ?? (falls back when the value is null, blank text or an empty list), and, or, not, in, not in, comparisons (== != < <= > >=), literals, today and now.',
                'Roots: the roots of data.roots (post, item, param, term, author, user, site, form, acf, metabox, jetengine), plus woo (price, regular_price, sale_price, sku, stock_status, rating; products only), query (search, found, page; not in cards) and var (form conditions only).',
                'user: id, name, first_name, last_name, email, avatar, role, roles. user is null for an anonymous visitor: filled(user) means logged in, and \'editor\' in user.roles checks a role.',
                'site: name, description, url, login_url, logout_url, register_url, lost_password_url. menu_order is available on post and item.',
                'meta(post|user|<ref>, \'key\') reads the meta of a key registered with show_in_rest. refs(\'type.field\', <ref>?) lists the posts whose field points to the current post (or to <ref>). External fields of a ref: post.speakers[0].acf.<field>.',
                'bind {expr, fallback?}: the fallback replaces a result that is empty text or null once converted to text. The type expected by each key is in data.destinations.',
                'Field conditions (when of native form fields) read only form.* and var.* (the browser evaluates them, and the server again) or neither (evaluated at render: the field is left out when false). Mixing the two is expr_form_mixed. The browser evaluates only literals, form, var, members, ==, !=, in, not in, and, or, not, filled, empty, lower and upper; any other node is expr_client_unsupported.',
                'settings.where becomes the WP_Query of the node (meta_query, tax_query, author, post__in), not a filter applied after the query, so pagination and counts stay right. Allowed: and, or, not, parentheses; on the left item.<field> of the model with no hops, item.date, item.title, item.author; on the right a literal, a list of literals, today, now or user.id; ==, !=, <, <=, >, >=, in, not in; \'<slug>\' in item.tax.<taxonomy> and not in; filled(item.<field>), empty(item.<field>); user.id == item.<field> and user.id in item.<field>. Anything else is expr_where_unsupported, with a fix.',
                'settings.orderBy: each entry has one path only: item.date, item.title, item.menu_order or item.<field> of type number, date, text or select. dir is asc or desc; at most 3 entries.',
                'Page cost above data.limits.PAGE_COST_WARN gives the quality warning perf.expr.cost. It does not block publishing.',
                'Errors carry path (the expr key, for example /root/children/0/bind/content.text/expr), code (expr_*), message, fix (a corrected expression when known) and span ([start, end] in bytes). Guide rule R3.7 applies.',
            ],
            'data' => [
                'roots' => Library::ROOTS,
                'functions' => Library::FUNCTIONS,
                'filters' => Library::FILTERS,
                'limits' => (new \ReflectionClass(Limits::class))->getConstants(),
                'errors' => [
                    'expr_syntax', 'expr_too_long', 'expr_too_deep', 'expr_too_costly', 'expr_unknown_root', 'expr_root_unavailable',
                    'expr_unknown_field', 'expr_unknown_function', 'expr_unknown_filter', 'expr_arity', 'expr_type', 'expr_hops', 'expr_filter_arg',
                    'expr_mixed_form', 'expr_where_unsupported', 'expr_form_mixed', 'expr_client_unsupported',
                ],
                'destinations' => self::destinations(),
            ],
        ];
    }

    /**
     * Chiavi del documento in cui finisce un'espressione: kind ed escape vengono da Destination::for.
     *
     * @return list<array{key:string,kind:string,escape:string,accepts:list<string>}>
     */
    private static function destinations(): array
    {
        $keys = ['content.text', 'content.html', 'content.src', 'settings.href', 'settings.lang', 'style.<key>', 'visible', 'visibility.when', 'form.when', 'where', 'orderBy'];

        return array_map(static function (string $key): array {
            $destination = Destination::for(str_replace('<key>', 'color', $key));

            return [
                'key' => $key,
                'kind' => $destination->kind,
                'escape' => $destination->escape,
                'accepts' => self::accepts($destination->kind),
            ];
        }, $keys);
    }

    /** @return list<string> valori che la destinazione accetta, per kind */
    private static function accepts(string $kind): array
    {
        return match ($kind) {
            'text' => ['any scalar', 'select', 'ref', 'term', 'user', 'image', 'file'],
            'html' => ['text', 'html'],
            'url' => ['url', 'text', 'image', 'file', 'ref'],
            'boolean' => ['boolean'],
            'lang', 'css' => ['text'],
            'where' => ['boolean per item'],
            'order' => ['one path'],
            // Un kind nuovo di Destination::KINDS senza descrizione non accetta nulla finché non si aggiunge qui.
            default => [],
        };
    }
}
