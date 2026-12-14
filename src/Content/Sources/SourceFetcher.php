<?php

declare(strict_types=1);

namespace Nucleo\Content\Sources;

use Nucleo\OAuth\UrlGuard;

defined('ABSPATH') || exit;

/**
 * Scarica una fonte remota (JSON o CSV) e la converte in righe. Non scrive nulla: lo fa SourceRunner.
 */
final class SourceFetcher
{
    /** @var callable(string, array<string,mixed>): mixed */
    private $http;
    private UrlGuard $guard;

    /** @param (callable(string, array<string,mixed>): mixed)|null $http */
    public function __construct(?callable $http = null, ?UrlGuard $guard = null)
    {
        $this->http = $http ?? static fn (string $url, array $args): mixed => wp_safe_remote_get($url, $args);
        $this->guard = $guard ?? new UrlGuard();
    }

    /**
     * @param list<string> $hosts
     * @return list<array<string,string>>|\WP_Error
     */
    public function fetch(string $url, string $format, string $items, array $hosts): array|\WP_Error
    {
        $parts = wp_parse_url($url);
        if (
            !is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || !in_array(strtolower($parts['host'] ?? ''), $hosts, true)
            || !$this->guard->isSafePublicUrl($url)
        ) {
            return new \WP_Error('url_not_allowed', __('URL not allowed: https, a listed host and a public address are required.', 'nucleo'));
        }
        if (!in_array($format, Sources::FORMATS, true)) {
            return new \WP_Error('invalid_format', __('Unsupported format.', 'nucleo'));
        }

        $response = ($this->http)($url, [
            'timeout' => Sources::TIMEOUT,
            'redirection' => 0,
            'limit_response_size' => Sources::MAX_BYTES + 1,
            'user-agent' => defined('NUCLEO_VERSION') ? 'Nucleo/' . NUCLEO_VERSION : 'Nucleo',
            'headers' => ['Accept' => $format === 'csv' ? 'text/csv' : 'application/json'],
        ]);
        if ($response instanceof \WP_Error) {
            return new \WP_Error('fetch_failed', $response->get_error_message());
        }
        if (!is_array($response)) {
            return new \WP_Error('fetch_failed', __('Invalid HTTP response.', 'nucleo'));
        }

        $code = (int) ($response['response']['code'] ?? 0);
        if ($code !== 200) {
            /* translators: %s or %d: value named in the message. */
            return new \WP_Error('http_status', sprintf(__('HTTP status %d.', 'nucleo'), $code));
        }
        $body = (string) ($response['body'] ?? '');
        if (strlen($body) > Sources::MAX_BYTES) {
            return new \WP_Error('too_large', __('Response exceeds the size limit.', 'nucleo'));
        }

        return $format === 'csv' ? self::parseCsv($body) : self::parseJson($body, $items);
    }

    /** @return list<array<string,string>>|\WP_Error */
    private static function parseJson(string $body, string $items): array|\WP_Error
    {
        try {
            $node = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new \WP_Error('invalid_json', __('Invalid JSON.', 'nucleo'));
        }

        foreach ($items === '' ? [] : explode('.', $items) as $key) {
            if (!is_array($node) || !array_key_exists($key, $node)) {
                /* translators: %s or %d: value named in the message. */
                return new \WP_Error('items_not_found', sprintf(__('Items path not found: %s', 'nucleo'), $items));
            }
            $node = $node[$key];
        }
        if (!is_array($node)) {
            return new \WP_Error('invalid_items', __('Items path is neither a list of objects nor an object of values.', 'nucleo'));
        }
        if (count($node) > Sources::MAX_ROWS) {
            /* translators: %s or %d: value named in the message. */
            return new \WP_Error('too_many_rows', sprintf(__('Too many rows: the maximum is %d.', 'nucleo'), Sources::MAX_ROWS));
        }

        $rows = [];
        if (array_is_list($node)) {
            foreach ($node as $object) {
                if (!is_array($object)) {
                    return new \WP_Error('invalid_items', __('Items path is neither a list of objects nor an object of values.', 'nucleo'));
                }
                $row = [];
                foreach ($object as $field => $value) {
                    if (!is_array($value)) {
                        $row[(string) $field] = self::scalar($value);
                    }
                }
                $rows[] = $row;
            }

            return $rows;
        }

        foreach ($node as $key => $value) {
            if (is_array($value)) {
                return new \WP_Error('invalid_items', __('Items path is neither a list of objects nor an object of values.', 'nucleo'));
            }
            $rows[] = ['key' => (string) $key, 'value' => self::scalar($value)];
        }

        return $rows;
    }

    /** @return list<array<string,string>>|\WP_Error */
    private static function parseCsv(string $body): array|\WP_Error
    {
        if (str_starts_with($body, "\xEF\xBB\xBF")) {
            $body = substr($body, 3);
        }

        $headers = null;
        $rows = [];
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, ',', '"', '');
            if ($headers === null) {
                $headers = $cells;
                continue;
            }
            if (count($cells) !== count($headers)) {
                continue;
            }
            if (count($rows) >= Sources::MAX_ROWS) {
                /* translators: %s or %d: value named in the message. */
                return new \WP_Error('too_many_rows', sprintf(__('Too many rows: the maximum is %d.', 'nucleo'), Sources::MAX_ROWS));
            }
            $row = [];
            foreach ($headers as $i => $header) {
                $row[(string) $header] = (string) $cells[$i];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            $value === null => '',
            default => (string) $value,
        };
    }
}
