<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

/** Validazione lato server dei valori inviati. Ignora i campi non dichiarati, i campi context e le note. */
final class FormValidator
{
    private const TEL_RE = '/^[0-9 +().-]{5,30}$/D';
    private const NUMBER_RE = '/^-?[0-9]+(\.[0-9]+)?$/D';
    private const DATE_RE = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D';

    /**
     * @param array<string,mixed> $input valori grezzi (wp_unslash già applicato)
     * @param int $contextId post della pagina, per le condizioni `post:` (0 se assente)
     * @param array<string,string>|null $vars variabili del passo OTP verificato; null = le chiavi 'var:<nome>' di $input (forma vecchia)
     * @return array{values: array<string,string|list<string>>, errors: array<string,string>}
     */
    public static function validate(FormConfig $config, array $input, int $contextId = 0, ?array $vars = null): array
    {
        $vars ??= FormExpr::varsFromInput($input);
        /** @var array<string,string|list<string>> $values */
        $values = [];
        /** @var array<string,string> $errors */
        $errors = [];
        $messages = FormMessages::all();
        foreach ($config->fields as $field) {
            $name = (string) $field['name'];
            $type = (string) $field['type'];
            if ($type === 'context' || $type === 'note') {
                continue;
            }
            // Campo con condizione falsa: nascosto, non obbligatorio, non validato e non salvato.
            if (isset($field['when']) && !FormExpr::test($field['when'], $input, $contextId, $vars)) {
                continue;
            }
            $raw = $input[$name] ?? null;

            if ($type === 'checkboxes') {
                $list = self::choices($raw);
                if ($list === []) {
                    if ($field['required'] === true) {
                        $errors[$name] = $messages['required'];
                    }
                    continue;
                }
                $error = self::checkChoices($field, $list, $messages);
                if ($error === null) {
                    $values[$name] = $list;
                } else {
                    $errors[$name] = $error;
                }
                continue;
            }

            if ($type === 'file') {
                // File dell'upload (FormRest::params): tipo reale, dimensione e numero. I nomi diventano definitivi dopo FormFiles::stash.
                /** @var list<array{name: string, tmp_name: string, size: int, error: int}> $uploads scritto da FormFiles::uploads */
                $uploads = is_array($input['_nc_files'][$name] ?? null) ? array_values($input['_nc_files'][$name]) : [];
                if ($uploads === []) {
                    if ($field['required'] === true) {
                        $errors[$name] = $messages['required'];
                    }
                    continue;
                }
                $key = FormFiles::check($field, $uploads);
                if ($key === null) {
                    $names = array_map(static fn (array $file): string => sanitize_file_name((string) $file['name']), $uploads);
                    $values[$name] = $field['multiple'] === true ? $names : $names[0];
                } else {
                    $errors[$name] = $messages[$key];
                }
                continue;
            }

            if ($type === 'hidden') {
                // Con prefill param.<nome> il valore arriva dall'URL della pagina, quindi dal browser.
                $text = str_starts_with((string) ($field['prefill'] ?? ''), 'param.') ? self::scalar($raw, 'text') : (string) $field['value'];
            } else {
                $text = self::scalar($raw, $type);
            }
            if ($text === '') {
                if ($field['required'] === true) {
                    $errors[$name] = $messages['required'];
                }
                continue;
            }
            $error = self::checkText($field, $text, $messages);
            if ($error === null && $type === 'password' && $field['match'] !== '') {
                $error = self::scalar($input[$field['match']] ?? null, 'password') === $text ? null : $messages['passwordMatch'];
            }
            if ($error === null) {
                $values[$name] = $text;
            } else {
                $errors[$name] = $error;
            }
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /**
     * Primo errore di un campo a scelta multipla, o null.
     * @param array<string,mixed> $field
     * @param list<string> $list
     * @param array<string,string> $messages
     */
    private static function checkChoices(array $field, array $list, array $messages): ?string
    {
        return array_diff($list, self::optionValues($field)) === []
            ? null
            : $messages['choices'];
    }

    /**
     * Primo errore di un campo testuale, o null se il valore è valido.
     * @param array<string,mixed> $field
     * @param array<string,string> $messages
     */
    private static function checkText(array $field, string $value, array $messages): ?string
    {
        return match ($field['type']) {
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) === false
                ? $messages['email']
                : self::length($field, $value, $messages),
            'url' => self::isHttpUrl($value)
                ? self::length($field, $value, $messages)
                : $messages['url'],
            'tel' => preg_match(self::TEL_RE, $value) === 1
                ? self::length($field, $value, $messages)
                : $messages['tel'],
            'text', 'textarea' => self::length($field, $value, $messages),
            'number' => self::number($field, $value, $messages),
            'date' => self::date($field, $value, $messages),
            'select', 'radio' => in_array($value, self::optionValues($field), true)
                ? null
                : $messages['choice'],
            'password' => mb_strlen($value) < $field['minLength'] ? $messages['passwordShort'] : null,
            'checkbox', 'consent' => $value === '1' ? null : $messages['invalid'],
            default => null,
        };
    }

    /**
     * @param array<string,mixed> $field
     * @param array<string,string> $messages
     */
    private static function length(array $field, string $value, array $messages): ?string
    {
        return mb_strlen($value) > $field['maxLength'] ? $messages['length'] : null;
    }

    /**
     * @param array<string,mixed> $field
     * @param array<string,string> $messages
     */
    private static function number(array $field, string $value, array $messages): ?string
    {
        if (preg_match(self::NUMBER_RE, $value) !== 1) {
            return $messages['number'];
        }
        $dot = strpos($value, '.');
        $decimals = $dot === false ? 0 : strlen($value) - $dot - 1;
        if ($decimals > $field['decimals']) {
            return $messages['decimals'];
        }
        $number = (float) $value;
        if (
            (is_numeric($field['min']) && $number < (float) $field['min'])
            || (is_numeric($field['max']) && $number > (float) $field['max'])
        ) {
            return $messages['range'];
        }

        return null;
    }

    /**
     * @param array<string,mixed> $field
     * @param array<string,string> $messages
     */
    private static function date(array $field, string $value, array $messages): ?string
    {
        $date = preg_match(self::DATE_RE, $value) === 1
            ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value)
            : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            return $messages['date'];
        }
        if (($field['min'] !== '' && $value < $field['min']) || ($field['max'] !== '' && $value > $field['max'])) {
            return $messages['dateRange'];
        }

        return null;
    }

    private static function isHttpUrl(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string) wp_parse_url($value, PHP_URL_SCHEME));

        return $scheme === 'http' || $scheme === 'https';
    }

    /**
     * @param array<string,mixed> $field
     * @return list<string>
     */
    private static function optionValues(array $field): array
    {
        $options = $field['options'];
        // optionsFrom: anche le scelte dai post, così un valore dinamico è accettato.
        if (isset($field['optionsFrom'])) {
            $options = [...$options, ...OptionsSource::resolve($field['optionsFrom'])];
        }

        return array_column($options, 'value');
    }

    /**
     * Valori di un campo a scelta multipla: stringhe non vuote, senza duplicati.
     * @param mixed $raw valore grezzo: stringa singola o lista
     * @return list<string>
     */
    private static function choices(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = [$raw];
        }
        if (!is_array($raw)) {
            return [];
        }
        /** @var list<string> $out */
        $out = [];
        foreach ($raw as $item) {
            if (!is_string($item) && !is_int($item)) {
                continue;
            }
            $text = sanitize_text_field((string) $item);
            if ($text !== '') {
                $out[] = $text;
            }
        }

        return array_values(array_unique($out));
    }

    /** Valore scalare sanificato per tipo di campo: email, URL, testo su più righe, testo semplice per gli altri. */
    private static function scalar(mixed $raw, string $type): string
    {
        if (is_bool($raw)) {
            return $raw ? '1' : '';
        }
        if (!is_scalar($raw)) {
            return '';
        }
        // La password non si sanifica né si rifila: il confronto con l'altro campo è esatto.
        if ($type === 'password') {
            return (string) $raw;
        }
        $text = (string) $raw;

        return trim(match ($type) {
            // Un indirizzo non valido resta testo: checkText lo segnala come errore invece di scartarlo.
            'email' => sanitize_email($text) !== '' ? sanitize_email($text) : sanitize_text_field($text),
            'url' => sanitize_url($text),
            'textarea' => sanitize_textarea_field($text),
            default => sanitize_text_field($text),
        });
    }
}
