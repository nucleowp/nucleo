<?php

declare(strict_types=1);

namespace Nucleo\Css;

defined('ABSPATH') || exit;

use Nucleo\Schema\ValidationError;

/**
 * style.roles (ADR-015): ruolo dell'anatomia → proprietà CSS di CustomRules::PROPERTIES, con stato e breakpoint.
 * Forma: {"<ruolo>": {"<proprietà>": valore, "<stato>": {"<proprietà>": valore}}}, con valore scalare o
 * {base?, md?, lg?, xl?} come nelle chiavi di style. Il ruolo può essere "modello:chiave" per i ruoli "modello:*"
 * (come KeyedParts). Lo stato è una chiave di CustomRules::STATES, letta a ogni chiamata, e va prima dello
 * pseudo-elemento del selettore del ruolo; uno stato dentro uno stato è un errore. Il compilatore è StyleCompiler: queste dichiarazioni entrano nella stessa
 * lista di quelle di style.parts, dopo di esse.
 */
final class RoleStyles
{
    /**
     * Errori di struttura, ruolo, proprietà, stato, breakpoint e valore.
     *
     * @param array<string,string> $roles ruolo (o modello "nome:*") → selettore, da Registry::roleSelectors()
     * @param ?callable(string):?string $unknownToken primo token sconosciuto del valore, o null
     * @return list<ValidationError>
     */
    public static function errors(mixed $style, array $roles, string $base, ?callable $unknownToken = null): array
    {
        if (!is_array($style) || array_is_list($style)) {
            return [new ValidationError(
                path: $base . '/roles',
                message: 'style.roles must be an object keyed by role',
                fix: 'use {"<role>": {"<property>": value}}',
            )];
        }

        $errors = [];
        foreach ($style as $role => $decls) {
            $role = (string) $role;
            $at = $base . '/roles/' . $role;
            if (KeyedParts::resolve($roles, $role) === null) {
                $errors[] = new ValidationError(
                    path: $at,
                    message: 'unknown role',
                    got: $role,
                    allowed: array_keys($roles),
                    fix: 'use a role of the node anatomy',
                );
                continue;
            }
            if (!is_array($decls) || array_is_list($decls)) {
                $errors[] = new ValidationError(
                    path: $at,
                    message: 'role declarations must be an object',
                    fix: 'use {"<property>": value} or {"<state>": {"<property>": value}}',
                );
                continue;
            }

            foreach ($decls as $key => $value) {
                $key = (string) $key;
                $kat = $at . '/' . $key;
                if (array_key_exists($key, CustomRules::STATES)) {
                    if (!is_array($value) || array_is_list($value)) {
                        $errors[] = new ValidationError(
                            path: $kat,
                            message: 'state declarations must be an object of properties',
                            fix: 'use {"<property>": value}',
                        );
                        continue;
                    }
                    foreach ($value as $prop => $propValue) {
                        $prop = (string) $prop;
                        $pat = $kat . '/' . $prop;
                        if (array_key_exists($prop, CustomRules::STATES)) {
                            $errors[] = new ValidationError(
                                path: $pat,
                                message: 'a state cannot be inside another state',
                                got: $prop,
                                fix: 'move the state to the role level or use a single state',
                            );
                            continue;
                        }
                        array_push($errors, ...self::propertyErrors($prop, $propValue, $pat, $unknownToken));
                    }
                    continue;
                }
                if (is_array($value) && !CustomRules::isProperty($key)) {
                    $errors[] = new ValidationError(
                        path: $kat,
                        message: 'unknown state',
                        got: $key,
                        allowed: array_keys(CustomRules::STATES),
                        fix: 'use a state of CustomRules::STATES or a CSS property',
                    );
                    continue;
                }
                array_push($errors, ...self::propertyErrors($key, $value, $kat, $unknownToken));
            }
        }
        return $errors;
    }

    /**
     * Dichiarazioni di style.roles già validato, nel formato interno di StyleCompiler:
     * breakpoint → lista di [selettore relativo al nodo, "proprietà:valore"]. Ruoli o valori non validi si scartano.
     *
     * @param array<string,string> $roles ruolo → selettore
     * @param callable(string,mixed):?string $value (proprietà, valore) → valore pronto per il CSS (token risolti, controllato), o null per scartarlo
     * @return array<string,list<array{0:string,1:string}>>
     */
    public static function declarations(mixed $style, array $roles, callable $value): array
    {
        $out = [];
        if (!is_array($style) || array_is_list($style)) {
            return $out;
        }
        foreach ($style as $role => $decls) {
            $selector = KeyedParts::resolve($roles, (string) $role);
            if ($selector === null || !is_array($decls) || array_is_list($decls)) {
                continue;
            }
            foreach ($decls as $key => $item) {
                $key = (string) $key;
                if (array_key_exists($key, CustomRules::STATES)) {
                    if (!is_array($item) || array_is_list($item)) {
                        continue;
                    }
                    foreach ($item as $prop => $propValue) {
                        self::add($out, self::selector($selector, $key), (string) $prop, $propValue, $value);
                    }
                    continue;
                }
                self::add($out, $selector, $key, $item, $value);
            }
        }
        return $out;
    }

    /** Selettore di un ruolo con lo stato: lo stato va prima di "::" ("  legend::before" + hover → " legend:hover::before"). */
    public static function selector(string $roleSelector, ?string $state): string
    {
        $suffix = $state !== null && array_key_exists($state, CustomRules::STATES) ? CustomRules::STATES[$state] : '';
        if ($suffix === '') {
            return $roleSelector;
        }
        $pos = strpos($roleSelector, '::');
        if ($pos === false) {
            return $roleSelector . $suffix;
        }
        return substr($roleSelector, 0, $pos) . $suffix . substr($roleSelector, $pos);
    }

    /** @return list<ValidationError> */
    private static function propertyErrors(string $name, mixed $value, string $at, ?callable $unknownToken): array
    {
        if (!CustomRules::isProperty($name)) {
            return [new ValidationError(
                path: $at,
                message: 'property not allowed: use a CSS property of style.custom',
                got: $name,
                fix: 'use a CSS property in kebab-case, e.g. "font-weight", or a custom property --name',
            )];
        }
        if (!is_array($value)) {
            return self::valueErrors($name, $value, $at, $unknownToken);
        }
        if (array_is_list($value)) {
            return [new ValidationError(
                path: $at,
                message: 'value must be a scalar or an object of breakpoints',
                fix: 'use a scalar or {base, md, lg, xl}',
            )];
        }
        $errors = [];
        foreach ($value as $bp => $item) {
            $bpAt = $at . '/' . $bp;
            if (!in_array((string) $bp, Breakpoints::KEYS, true)) {
                $errors[] = new ValidationError(
                    path: $bpAt,
                    message: 'unknown breakpoint: use base, md, lg or xl',
                    got: (string) $bp,
                    allowed: Breakpoints::KEYS,
                    fix: 'use one of the breakpoints: ' . implode(', ', Breakpoints::KEYS),
                );
                continue;
            }
            array_push($errors, ...self::valueErrors($name, $item, $bpAt, $unknownToken));
        }
        return $errors;
    }

    /** @return list<ValidationError> */
    private static function valueErrors(string $property, mixed $value, string $at, ?callable $unknownToken): array
    {
        if (!is_scalar($value) || is_bool($value) || (is_float($value) && !is_finite($value))) {
            return [new ValidationError(
                path: $at,
                message: 'value must be a finite string or number',
                fix: 'use a CSS value as a string or number',
            )];
        }
        $text = (string) $value;
        if (preg_match('/url\s*\(/i', $text) === 1) {
            return [new ValidationError(
                path: $at,
                message: 'url() is not allowed in style.roles',
                got: $text,
                fix: 'use a CSS value without url(); a file of the media library enters as media:<file>',
            )];
        }
        if (is_string($value) && $unknownToken !== null) {
            $token = $unknownToken($value);
            if ($token !== null) {
                return [new ValidationError(
                    path: $at,
                    message: 'unknown token',
                    got: $token,
                    fix: 'use a token defined in the design tokens',
                )];
            }
        }
        if (is_string($value) && str_contains($value, '$')) {
            return [];
        }
        // Lo stesso controllo di style.custom: media:<file> vale solo nelle proprietà con URL.
        $code = CustomRules::valueError($property, $value);
        if ($code !== null) {
            return [new ValidationError(
                path: $at,
                message: $code === 'unsafe' ? 'invalid CSS value' : 'media:<file> is not allowed here',
                got: $text,
                fix: $code === 'unsafe' ? 'use a valid CSS value' : 'use media:<file> only in background-image, mask-image, list-style-image and their shorthands, at most ' . CustomRules::MAX_MEDIA_REFS . ' per value',
            )];
        }
        return [];
    }

    /** @param array<string,list<array{0:string,1:string}>> $out */
    private static function add(array &$out, string $selector, string $prop, mixed $value, callable $css): void
    {
        if (!CustomRules::isProperty($prop)) {
            return;
        }
        if (!is_array($value)) {
            self::put($out, 'base', $selector, $prop, $value, $css);
            return;
        }
        if (array_is_list($value)) {
            return;
        }
        foreach ($value as $bp => $item) {
            if (in_array((string) $bp, Breakpoints::KEYS, true)) {
                self::put($out, (string) $bp, $selector, $prop, $item, $css);
            }
        }
    }

    /** @param array<string,list<array{0:string,1:string}>> $out */
    private static function put(array &$out, string $bp, string $selector, string $prop, mixed $value, callable $css): void
    {
        $text = $css($prop, $value);
        if ($text === null) {
            return;
        }
        $out[$bp][] = [$selector, $prop . ':' . $text];
    }
}
