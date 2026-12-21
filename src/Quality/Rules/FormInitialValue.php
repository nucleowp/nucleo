<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Forms\FormConfig;
use Nucleo\Forms\FormValidator;
use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/**
 * value di un campo di nc/native-form che non ha effetto: il tipo non lo usa, o il modulo stesso lo rifiuterebbe
 * (non è fra le opzioni, formato o limiti sbagliati). Avviso che non blocca la pubblicazione.
 */
final class FormInitialValue implements Rule
{
    public function id(): string
    {
        return 'form.value.invalid';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function check(ComposedPage $page): array
    {
        $issues = [];
        foreach ($page->nodes as $entry) {
            if ($entry['type'] !== 'nc/native-form') {
                continue;
            }
            $fields = $entry['node']['settings']['fields'] ?? [];
            foreach (is_array($fields) ? $fields : [] as $field) {
                $message = is_array($field) ? self::problem($field) : null;
                if ($message !== null) {
                    $issues[] = new Issue($this->id(), $this->severity(), $message, [['doc' => $entry['doc'], 'id' => $entry['id']]], [], false);
                }
            }
        }

        return $issues;
    }

    /** @param array<mixed> $raw campo come scritto nel documento */
    private static function problem(array $raw): ?string
    {
        $value = $raw['value'] ?? '';
        // Una condizione falsa salterebbe il controllo; obbligatorio e no qui non contano.
        unset($raw['when'], $raw['required']);
        $config = FormConfig::fromNode('value', ['fields' => [$raw]], []);
        $field = $config->fields[0] ?? null;
        if (!is_scalar($value) || (string) $value === '' || $field === null || $field['type'] === 'hidden') {
            return null;
        }
        $name = (string) $field['name'];
        if (!in_array($field['type'], FormConfig::INITIAL_TYPES, true)) {
            return sprintf(
                /* translators: 1: the form field name, 2: the field type. */
                __('The "value" of the field "%1$s" is ignored: a field of type %2$s has no initial value.', 'nucleo'),
                $name,
                (string) $field['type'],
            );
        }
        $valid = $field['type'] === 'checkbox'
            ? in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on', '0', 'false', 'no', 'off'], true)
            : FormValidator::validate($config, [$name => (string) $value])['errors'] === [];

        return $valid ? null : sprintf(
            /* translators: 1: the initial value of the field, 2: the form field name. */
            __('The initial value "%1$s" of the field "%2$s" is not valid for the field: check its options, format and limits.', 'nucleo'),
            (string) $value,
            $name,
        );
    }
}
