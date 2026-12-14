<?php

declare(strict_types=1);

namespace Nucleo\Content\Sources;

use Nucleo\Content\ContentWriter;
use Nucleo\Content\FieldValues;

defined('ABSPATH') || exit;

/**
 * Esegue una fonte (#346): scarica le righe, le abbina ai post per chiave e scrive i campi con ContentWriter.
 * Su esecuzione reale salva l'esito in SourceStore; a secco salva solo l'ora dell'ultima chiamata.
 */
final class SourceRunner
{
    private readonly SourceFetcher $fetcher;
    private readonly \Closure $now;

    /**
     * @param (callable(): int)|null $now ora corrente in timestamp (per i test)
     */
    public function __construct(?SourceFetcher $fetcher = null, ?callable $now = null)
    {
        $this->fetcher = $fetcher ?? new SourceFetcher();
        $this->now = $now === null ? static fn (): int => time() : \Closure::fromCallable($now);
    }

    /**
     * @return array<string,mixed>
     */
    public function run(Source $s, bool $dryRun = false): array
    {
        $now = ($this->now)();
        $gap = $s->minGap * 60;
        $last = SourceStore::lastCall($s->id);
        if ($now - $last < $gap) {
            return self::fail($dryRun, 'too_soon', __('The source was called too recently.', 'nucleo'))
                + ['retryAfter' => $last + $gap - $now];
        }
        SourceStore::setLastCall($s->id, $now);

        $rows = $this->fetcher->fetch($s->url, $s->format, $s->items, $s->hosts());
        if ($rows instanceof \WP_Error) {
            $result = self::fail($dryRun, (string) $rows->get_error_code(), $rows->get_error_message());
        } elseif ($rows === []) {
            $result = self::fail($dryRun, 'empty_response', __('The source returned no rows.', 'nucleo'));
        } else {
            $result = $this->apply($s, $rows, $dryRun);
        }

        if (!$dryRun) {
            SourceStore::setStatus($s->id, $result + ['at' => $now]);
        }

        return $result;
    }

    /**
     * @param list<array<string,string>> $rows
     * @return array<string,mixed>
     */
    private function apply(Source $s, array $rows, bool $dryRun): array
    {
        $counts = self::counts();
        $counts['rows'] = count($rows);
        $errors = [];

        $fieldTypes = [];
        foreach (FieldValues::fieldsFor(['postType' => $s->type]) as $field) {
            if (is_string($field['key'] ?? null)) {
                $fieldTypes[$field['key']] = is_string($field['type'] ?? null) ? $field['type'] : '';
            }
        }
        $hosts = $s->hosts();

        /** @var list<array{type:string,slug:string,fields:array<string,string>}> $items */
        $items = [];
        /** @var array<int,string> $keys chiave della riga per ogni voce di $items */
        $keys = [];
        foreach ($rows as $row) {
            $key = $row[$s->matchKey] ?? '';
            if ($key === '') {
                $counts['failed']++;
                self::addError($errors, ['key' => '', 'code' => 'missing_key', 'message' => sprintf(
                    /* translators: 1: expected key, 2: keys found in the row. */
                    __('The row has no match key "%1$s". Keys in the row: %2$s.', 'nucleo'),
                    $s->matchKey,
                    $row === [] ? '-' : implode(', ', array_keys($row))
                )]);
                continue;
            }

            $check = self::rowFields($s, $row, $fieldTypes, $hosts);
            if ($check['errors'] !== []) {
                foreach ($check['errors'] as $error) {
                    $counts['failed']++;
                    self::addError($errors, ['key' => $key] + $error);
                }
                continue;
            }

            $posts = get_posts([
                'post_type' => $s->type,
                'post_status' => array_values(array_diff(get_post_stati(), ['trash'])),
                'meta_query' => [['key' => $s->matchField, 'value' => $key]],
                'numberposts' => -1,
                'suppress_filters' => true,
            ]);
            if ($posts === []) {
                $counts['notFound']++;
                continue;
            }

            foreach ($posts as $post) {
                if (!$post instanceof \WP_Post) {
                    continue;
                }
                if ($post->post_name === '') {
                    $counts['failed']++;
                    self::addError($errors, ['key' => $key, 'code' => 'no_slug', 'message' => __('The item has no slug.', 'nucleo')]);
                    continue;
                }
                $keys[count($items)] = $key;
                $items[] = ['type' => $s->type, 'slug' => $post->post_name, 'fields' => $check['fields']];
            }
        }

        if ($items !== []) {
            $out = (new ContentWriter($dryRun))->upsert($items);
            $counts['updated'] += $out['updated'];
            $counts['unchanged'] += $out['unchanged'];
            foreach ($out['errors'] as $error) {
                $counts['failed']++;
                self::addError($errors, [
                    'key' => $keys[$error['index']] ?? '',
                    'field' => $error['path'],
                    'code' => $error['code'],
                    'message' => $error['message'],
                ]);
            }
        }

        return ['ok' => true, 'dryRun' => $dryRun, 'counts' => $counts, 'errors' => $errors];
    }

    /**
     * Valori da scrivere per una riga, oppure gli errori che la escludono per intero.
     *
     * @param array<string,string> $row
     * @param array<string,string> $fieldTypes campo del modello → tipo
     * @param list<string> $hosts
     * @return array{fields: array<string,string>, errors: list<array{field:string,code:string,message:string}>}
     */
    private static function rowFields(Source $s, array $row, array $fieldTypes, array $hosts): array
    {
        $fields = [];
        $errors = [];
        foreach ($s->map as $remote => $target) {
            if (!array_key_exists($remote, $row)) {
                continue;
            }
            $value = $row[$remote];
            if (!isset($fieldTypes[$target])) {
                $errors[] = ['field' => $target, 'code' => 'unknown_field', 'message' => __('The field is not in the model for this type.', 'nucleo')];
                continue;
            }
            if ($fieldTypes[$target] === 'url' && !self::allowedUrl($value, $hosts)) {
                $errors[] = ['field' => $target, 'code' => 'url_not_allowed', 'message' => __('URL not allowed: https and a listed host are required.', 'nucleo')];
                continue;
            }
            $fields[$target] = $value;
        }

        return ['fields' => $fields, 'errors' => $errors];
    }

    /**
     * @param list<string> $hosts
     */
    private static function allowedUrl(string $value, array $hosts): bool
    {
        $parts = wp_parse_url($value);

        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && in_array(strtolower((string) ($parts['host'] ?? '')), $hosts, true);
    }

    /**
     * @param array<int,array<string,mixed>> $errors
     * @param array<string,mixed> $error
     */
    private static function addError(array &$errors, array $error): void
    {
        if (count($errors) < Sources::MAX_ERRORS) {
            $errors[] = $error;
        }
    }

    /**
     * @return array<string,mixed>
     */
    private static function fail(bool $dryRun, string $code, string $message): array
    {
        return ['ok' => false, 'dryRun' => $dryRun, 'counts' => self::counts(), 'errors' => [], 'error' => ['code' => $code, 'message' => $message]];
    }

    /**
     * @return array{rows:int,updated:int,unchanged:int,notFound:int,failed:int}
     */
    private static function counts(): array
    {
        return ['rows' => 0, 'updated' => 0, 'unchanged' => 0, 'notFound' => 0, 'failed' => 0];
    }
}
