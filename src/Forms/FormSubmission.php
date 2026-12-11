<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

use WP_Post;

/** Un invio validato: valori dei campi (context compresi), post di contesto, documento, nodo e prove di consenso. */
final class FormSubmission
{
    /**
     * @param array<string,string|list<string>> $values
     * @param array<string,array{text:string,at:string}> $consents prova per campo consent accettato: testo e data
     * @param array<string,string> $secrets valori dei campi password (nome => testo): solo alle azioni component
     * @param array<string,string> $vars variabili del passo OTP verificato (nome => testo): solo ai segnaposto {var:x}, mai ai dati salvati
     * @param array<string, list<array{path: string, name: string, type: string, size: int}>> $files file dei campi file nell'area temporanea (FormFiles::stash)
     */
    public function __construct(
        public readonly int $doc,
        public readonly FormConfig $config,
        public readonly array $values,
        public readonly ?WP_Post $context,
        public readonly string $ip,
        public readonly array $consents = [],
        public readonly array $secrets = [],
        public readonly array $vars = [],
        public readonly array $files = [],
    ) {
    }

    /**
     * Sostituisce i segnaposto {field:x} (etichetta della scelta), {field:x.value} (valore grezzo), {var:x} (variabile
     * del passo OTP), {masked:x} (valore mascherato), {post.title}, {post.url}, {post.id}, {site.name}, {fields} e le
     * chiavi di $extra ({code}). Restituisce testo semplice.
     * @param array<string,string> $extra
     */
    public function fill(string $template, array $extra = []): string
    {
        $tokens = [
            'site.name' => (string) get_bloginfo('name'),
            'post.id' => $this->context === null ? '' : (string) $this->context->ID,
            'post.title' => $this->context === null ? '' : (string) $this->context->post_title,
            'post.url' => $this->context === null ? '' : (string) get_permalink($this->context),
            'fields' => $this->fieldLines(),
        ];
        foreach ($extra as $key => $value) {
            $tokens[$key] = $value;
        }

        // Una sola passata: i valori inseriti non vengono riletti come segnaposto.
        $text = preg_replace_callback(
            '/\{([^{}]+)\}/',
            function (array $match) use ($tokens): string {
                $key = $match[1];
                if (array_key_exists($key, $tokens)) {
                    return $tokens[$key];
                }
                if (str_starts_with($key, 'var:')) {
                    return $this->vars[substr($key, 4)] ?? '';
                }
                if (str_starts_with($key, 'masked:')) {
                    return $this->masked($this->rawText(substr($key, 7)));
                }
                if (str_starts_with($key, 'field:') && str_ends_with($key, '.value')) {
                    return $this->rawText(substr($key, 6, -6));
                }
                if (str_starts_with($key, 'field:')) {
                    return $this->valueText(substr($key, 6));
                }

                return $match[0];
            },
            $template,
        );

        return (string) $text;
    }

    /** Valore grezzo di un campo come testo: liste unite con ", ", campo assente = stringa vuota. */
    private function rawText(string $name): string
    {
        $value = $this->values[$name] ?? '';

        return is_array($value) ? implode(', ', $value) : $value;
    }

    /**
     * Valore mascherato: email come m***@d***.it (prima lettera della parte locale e del dominio, TLD tenuto),
     * altro testo come prima lettera e ***. Vuoto resta vuoto.
     */
    private function masked(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            return mb_substr($value, 0, 1) . '***';
        }

        $at = strrpos($value, '@');
        $local = $at === false ? $value : substr($value, 0, $at);
        $domain = $at === false ? '' : substr($value, $at + 1);
        $dot = strrpos($domain, '.');
        $tld = $dot === false ? '' : substr($domain, $dot);

        return mb_substr($local, 0, 1) . '***@' . mb_substr($domain, 0, 1) . '***' . $tld;
    }

    /**
     * Testo mostrato di un campo: etichetta della scelta per select, radio e checkboxes, "Yes" per checkbox
     * e consenso accettati, altrimenti il valore grezzo.
     */
    private function valueText(string $name): string
    {
        $field = $this->config->field($name);
        if ($field === null) {
            return $this->rawText($name);
        }

        return match ($field['type']) {
            'select', 'radio', 'checkboxes' => $this->optionLabels($field),
            'checkbox', 'consent' => ($this->values[$name] ?? '') === '1' ? __('Yes', 'nucleo') : '',
            default => $this->rawText($name),
        };
    }

    /**
     * Etichette delle opzioni scelte, unite con ", "; un valore senza opzione corrispondente resta com'è.
     * @param array<string,mixed> $field
     */
    private function optionLabels(array $field): string
    {
        $labels = [];
        foreach ((array) ($this->values[(string) $field['name']] ?? []) as $chosen) {
            $label = $chosen;
            foreach ($field['options'] as $option) {
                if ($option['value'] === $chosen) {
                    $label = $option['label'];
                    break;
                }
            }
            $labels[] = $label;
        }

        return implode(', ', $labels);
    }

    /** Righe "etichetta: valore" dei campi non context che hanno un valore. */
    private function fieldLines(): string
    {
        $lines = [];
        foreach ($this->config->fields as $field) {
            if ($field['type'] === 'context') {
                continue;
            }
            $text = $this->valueText((string) $field['name']);
            if ($text === '') {
                continue;
            }
            $label = $field['label'] !== '' ? $field['label'] : $field['name'];
            $lines[] = wp_strip_all_tags($label) . ': ' . $text;
        }

        return implode("\n", $lines);
    }
}
