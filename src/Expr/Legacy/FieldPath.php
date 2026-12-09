<?php

declare(strict_types=1);

namespace Nucleo\Expr\Legacy;

use Nucleo\Expr\Library;

defined('ABSPATH') || exit;

/** Campo di una forma vecchia ({source, field, via?}) → FieldRef. */
final class FieldPath
{
    /** Sorgenti che leggono un post: solo queste accettano via (come BindSlot::VIA_SOURCES). */
    public const VIA_SOURCES = ['post', 'nucleo', 'author', 'acf', 'metabox', 'jetengine', 'woo'];

    /** @throws Untranslatable */
    public static function resolve(string $source, string $field, ?string $via = null): FieldRef
    {
        if ($field === '') {
            throw Untranslatable::invalid('the field is empty');
        }

        $base = 'post';
        if ($via !== null) {
            if ($via === '') {
                throw Untranslatable::invalid('via is empty');
            }
            if (str_contains($via, '.')) {
                throw Untranslatable::invalid('via is a single field, not a path');
            }
            if (!in_array($source, self::VIA_SOURCES, true)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                throw Untranslatable::invalid("source '$source' does not accept via");
            }
            if ($source === 'woo') {
                throw Untranslatable::gap("via on source 'woo' is not expressed yet");
            }
            $base = self::member('post', $via, true) . '[0]';
        }

        switch ($source) {
            case 'post':
                if (in_array($field, ['id', 'slug', 'title', 'excerpt', 'url', 'image'], true)) {
                    return new FieldRef("$base.$field");
                }
                if ($field === 'image.alt') {
                    return new FieldRef("$base.image.alt");
                }
                if ($field === 'date') {
                    return new FieldRef("$base.date", null, '');
                }
                if ($field === 'date.raw') {
                    return new FieldRef("$base.date", null, 'Y-m-d');
                }
                if (str_starts_with($field, 'tax:')) {
                    $list = self::key("$base.tax", substr($field, 4));

                    return new FieldRef("join($list)", $list);
                }
                if (str_starts_with($field, 'meta:')) {
                    return new FieldRef('meta(' . $base . ', ' . Lit::string(substr($field, 5)) . ')');
                }
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                throw Untranslatable::invalid("post field '$field' is unknown");

            case 'nucleo':
                if (str_starts_with($field, 'refs:')) {
                    $pair = explode('.', substr($field, 5), 2);
                    if (count($pair) === 2 && $pair[0] !== '' && $pair[1] !== '') {
                        $args = Lit::string(substr($field, 5)) . ($via === null ? '' : ", $base");

                        return new FieldRef("count(refs($args))");
                    }
                }
                if (str_ends_with($field, '.count')) {
                    return new FieldRef('count(' . self::member($base, substr($field, 0, -6), true) . ')');
                }

                return new FieldRef(self::member($base, $field, true));

            case 'author':
                if (!in_array($field, ['name', 'bio', 'url'], true)) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                    throw Untranslatable::invalid("author field '$field' is unknown");
                }
                $owner = $via === null ? 'author' : "$base.author";

                return new FieldRef("$owner.$field");

            case 'site':
                if (!in_array($field, ['name', 'description', 'url'], true)) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                    throw Untranslatable::invalid("site field '$field' is unknown");
                }

                return new FieldRef("site.$field");

            case 'term':
                if (!Lit::ident($field)) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                    throw Untranslatable::invalid("term field '$field' is not a single identifier");
                }

                return new FieldRef("term.$field");

            case 'user':
                if (in_array($field, ['name', 'email', 'avatar', 'role'], true)) {
                    return new FieldRef("user.$field");
                }
                if (str_starts_with($field, 'meta:')) {
                    return new FieldRef('meta(user, ' . Lit::string(substr($field, 5)) . ')');
                }
                $userFields = [
                    'firstName' => 'user.first_name',
                    'lastName' => 'user.last_name',
                    'loginUrl' => 'site.login_url',
                    'logoutUrl' => 'site.logout_url',
                    'registerUrl' => 'site.register_url',
                    'lostPasswordUrl' => 'site.lost_password_url',
                ];
                if (isset($userFields[$field])) {
                    return new FieldRef($userFields[$field]);
                }
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                throw Untranslatable::invalid("user field '$field' is unknown");

            case 'acf':
            case 'metabox':
            case 'jetengine':
                $owner = $via === null ? $source : "$base.$source";

                return new FieldRef(self::key($owner, $field));

            case 'item':
            case 'param':
                return new FieldRef(self::member($source, $field, false));

            case 'woo':
            case 'query':
                return new FieldRef(self::member($source, $field, false));

            default:
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                throw Untranslatable::invalid("source '$source' is unknown");
        }
    }

    /**
     * $base seguito dal percorso a punti: un segmento di sole cifre diventa [n], gli altri .nome (o ['nome'] se non è un
     * identificatore). Un segmento che inizia con '_' e non è un identificatore resta gap.
     * $reserved: se il primo segmento è in Library::POST_RESERVED si scrive .field.<nome>.
     *
     * @throws Untranslatable
     */
    public static function member(string $base, string $path, bool $reserved): string
    {
        $out = $base;
        foreach (explode('.', $path) as $i => $segment) {
            if ($segment === '') {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                throw Untranslatable::invalid("path '$path' has an empty segment");
            }
            if (preg_match('/^[0-9]+$/D', $segment) === 1) {
                if (strlen($segment) > 18) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                    throw Untranslatable::invalid("path '$path' has an index over 18 digits");
                }
                if ($i === 0) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
                    throw Untranslatable::invalid("path '$path' starts with an index");
                }
                $out .= "[$segment]";
                continue;
            }
            if (!Lit::ident($segment)) {
                $out = self::bracket($out, $segment, $path);
                continue;
            }
            if ($i === 0 && $reserved && in_array($segment, Library::POST_RESERVED, true)) {
                $out .= ".field.$segment";
            } else {
                $out .= ".$segment";
            }
        }

        return $out;
    }

    /**
     * Un solo nome dopo $base: .nome se è un identificatore, ['nome'] altrimenti. Un nome che inizia con '_' e non è
     * un identificatore resta gap.
     *
     * @throws Untranslatable
     */
    public static function key(string $base, string $name): string
    {
        if ($name === '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
            throw Untranslatable::invalid("the name after '$base' is empty");
        }
        if (Lit::ident($name)) {
            return "$base.$name";
        }

        return self::bracket($base, $name, $name);
    }

    /** @throws Untranslatable */
    private static function bracket(string $base, string $segment, string $path): string
    {
        if (str_starts_with($segment, '_')) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio interno per lastReason(), mai stampato in HTML.
            throw Untranslatable::gap("segment '$segment' of '$path' starts with an underscore");
        }

        return $base . '[' . Lit::string($segment) . ']';
    }
}
