<?php

declare(strict_types=1);

namespace Nucleo\Content\Sources;

defined('ABSPATH') || exit;

/**
 * Definizione di una fonte remote (#346): un URL https letto a orari fissi e scritto nei campi di un tipo di contenuto,
 * abbinando le righe per chiave. Si costruisce solo da fromArray(), che valida ogni campo.
 */
final readonly class Source
{
    /**
     * @param array<string,string> $map chiave remota → campo del modello
     * @param list<string> $allowedHosts host extra ammessi per i dati (oltre a quello dell'URL)
     */
    public function __construct(
        public string $id,
        public string $url,
        public string $format,
        public string $items,
        public string $type,
        public string $matchField,
        public string $matchKey,
        public array $map,
        public string $schedule,
        public int $minGap,
        public array $allowedHosts,
        public int $owner,
    ) {
    }

    /**
     * Legge una fonte da sources/<id>.json (senza owner) e valida ogni campo.
     *
     * @param array<string,mixed> $data
     * @throws \InvalidArgumentException con la chiave non valida nel messaggio
     */
    public static function fromArray(string $id, array $data, int $owner = 0): self
    {
        if (!preg_match(Sources::ID_PATTERN, $id)) {
            throw self::invalid('id');
        }
        foreach (array_keys($data) as $key) {
            if (!in_array($key, ['url', 'format', 'items', 'type', 'match', 'map', 'schedule', 'minGap', 'allowedHosts'], true)) {
                throw self::invalid((string) $key); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error.
            }
        }

        $url = $data['url'] ?? null;
        $parts = is_string($url) ? wp_parse_url($url) : false;
        if (
            !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !is_string($parts['host'] ?? null)
            || filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
        ) {
            throw self::invalid('url');
        }

        $format = $data['format'] ?? 'json';
        if (!is_string($format) || !in_array($format, Sources::FORMATS, true)) {
            throw self::invalid('format');
        }

        $items = $data['items'] ?? '';
        if (!is_string($items) || strlen($items) > 100 || !preg_match('/\A[a-zA-Z0-9_.-]*\z/', $items)) {
            throw self::invalid('items');
        }

        $type = $data['type'] ?? null;
        if (!is_string($type) || !preg_match('/\A[a-z0-9_-]+\z/', $type)) {
            throw self::invalid('type');
        }

        $match = $data['match'] ?? null;
        if (!is_array($match)) {
            throw self::invalid('match');
        }
        $matchField = $match['field'] ?? null;
        if (!is_string($matchField) || !preg_match('/\A[a-z0-9_-]+\z/', $matchField)) {
            throw self::invalid('match.field');
        }
        $matchKey = $match['key'] ?? null;
        if (!is_string($matchKey) || $matchKey === '') {
            throw self::invalid('match.key');
        }

        $map = $data['map'] ?? null;
        if (!is_array($map) || count($map) < 1 || count($map) > Sources::MAX_MAP) {
            throw self::invalid('map');
        }
        $cleanMap = [];
        foreach ($map as $remote => $target) {
            $remote = (string) $remote;
            if ($remote === '' || !is_string($target) || !preg_match('/\A[a-z0-9_-]+\z/', $target) || $target === $matchField) {
                throw self::invalid('map');
            }
            $cleanMap[$remote] = $target;
        }

        $schedule = $data['schedule'] ?? 'twicedaily';
        if (!is_string($schedule) || !in_array($schedule, Sources::SCHEDULES, true)) {
            throw self::invalid('schedule');
        }

        $minGap = $data['minGap'] ?? Sources::MIN_GAP_DEFAULT;
        if (!is_int($minGap) || $minGap < Sources::MIN_GAP_MIN || $minGap > Sources::MIN_GAP_MAX) {
            throw self::invalid('minGap');
        }

        $allowedHosts = $data['allowedHosts'] ?? [];
        if (!is_array($allowedHosts) || !array_is_list($allowedHosts) || count($allowedHosts) > Sources::MAX_HOSTS) {
            throw self::invalid('allowedHosts');
        }
        foreach ($allowedHosts as $host) {
            if (!is_string($host) || $host !== strtolower($host) || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                throw self::invalid('allowedHosts');
            }
        }

        return new self(
            id: $id,
            url: $url,
            format: $format,
            items: $items,
            type: $type,
            matchField: $matchField,
            matchKey: $matchKey,
            map: $cleanMap,
            schedule: $schedule,
            minGap: $minGap,
            allowedHosts: $allowedHosts,
            owner: $owner,
        );
    }

    /**
     * Forma del file sources/<id>.json, con i default espliciti. L'owner entra solo con $withOwner (per l'opzione).
     *
     * @return array<string,mixed>
     */
    public function toArray(bool $withOwner = false): array
    {
        $data = [
            'url' => $this->url,
            'format' => $this->format,
            'items' => $this->items,
            'type' => $this->type,
            'match' => ['field' => $this->matchField, 'key' => $this->matchKey],
            'map' => $this->map,
            'schedule' => $this->schedule,
            'minGap' => $this->minGap,
            'allowedHosts' => $this->allowedHosts,
        ];
        if ($withOwner) {
            $data['owner'] = $this->owner;
        }
        return $data;
    }

    /**
     * Host ammessi per i dati: quello dell'URL e allowedHosts, in minuscolo e senza duplicati.
     *
     * @return list<string>
     */
    public function hosts(): array
    {
        $host = strtolower((string) wp_parse_url($this->url, PHP_URL_HOST));
        return array_values(array_unique([$host, ...$this->allowedHosts]));
    }

    private static function invalid(string $key): \InvalidArgumentException
    {
        /* translators: %s or %d: value named in the message. */
        return new \InvalidArgumentException(sprintf(__('Invalid source key: %s', 'nucleo'), $key));
    }
}
