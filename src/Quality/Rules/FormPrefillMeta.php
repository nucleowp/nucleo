<?php

declare(strict_types=1);

namespace Nucleo\Quality\Rules;

defined('ABSPATH') || exit;

use Nucleo\Quality\ComposedPage;
use Nucleo\Quality\Issue;
use Nucleo\Quality\Rule;
use Nucleo\Quality\Severity;

/**
 * Campo di un nc/native-form precompilato con user.meta:<chiave> che non è registrata per gli utenti con show_in_rest
 * o è protetta: il campo resta vuoto. Avviso che non blocca la pubblicazione.
 */
final class FormPrefillMeta implements Rule
{
    private const PREFIX = 'user.meta:';

    public function id(): string
    {
        return 'form.prefill.meta';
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
                if (!is_array($field)) {
                    continue;
                }
                $key = self::metaKey($field);
                if ($key === null || self::readable($key)) {
                    continue;
                }
                $issues[] = new Issue(
                    $this->id(),
                    $this->severity(),
                    sprintf(
                        /* translators: 1: the form field name, 2: the user meta key it is prefilled from. */
                        __('The field "%1$s" is prefilled from user meta "%2$s", which is not registered with show_in_rest or is protected: the field stays empty.', 'nucleo'),
                        (string) ($field['name'] ?? ''),
                        $key,
                    ),
                    [['doc' => $entry['doc'], 'id' => $entry['id']]],
                    [],
                    false,
                );
            }
        }

        return $issues;
    }

    /**
     * Chiave di user.meta:<chiave> da prefill o, per un campo context, da from; null se assente.
     * @param array<mixed> $field
     */
    private static function metaKey(array $field): ?string
    {
        $source = $field['type'] === 'context' ? ($field['from'] ?? '') : ($field['prefill'] ?? '');
        if (!is_string($source) || !str_starts_with($source, self::PREFIX) || strlen($source) === strlen(self::PREFIX)) {
            return null;
        }

        return substr($source, strlen(self::PREFIX));
    }

    /** Meta utente registrata con show_in_rest e non protetta. */
    private static function readable(string $key): bool
    {
        $registered = get_registered_meta_keys('user');

        return !empty($registered[$key]['show_in_rest']) && !is_protected_meta($key, 'user');
    }
}
