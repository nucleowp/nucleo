<?php

declare(strict_types=1);

namespace Nucleo\Content\Sources;

defined('ABSPATH') || exit;

/**
 * Persistenza delle fonti remote (#346): definizioni, esito dell'ultima esecuzione e ora dell'ultima chiamata HTTP,
 * in tre opzioni senza autoload. Le voci non valide in opzione vengono saltate.
 */
final class SourceStore
{
    /**
     * @return array<string,Source>
     */
    public static function all(): array
    {
        $sources = [];
        foreach (self::read(Sources::OPTION) as $id => $data) {
            if (!is_array($data)) {
                continue;
            }
            $id = (string) $id;
            $owner = is_int($data['owner'] ?? null) ? $data['owner'] : 0;
            unset($data['owner']);
            try {
                $sources[$id] = Source::fromArray($id, $data, $owner);
            } catch (\InvalidArgumentException) {
                continue;
            }
        }
        return $sources;
    }

    public static function get(string $id): ?Source
    {
        return self::all()[$id] ?? null;
    }

    /**
     * @throws \InvalidArgumentException se la fonte è nuova e le fonti sono già MAX_SOURCES
     */
    public static function put(Source $source): void
    {
        $raw = self::read(Sources::OPTION);
        if (!isset($raw[$source->id]) && count($raw) >= Sources::MAX_SOURCES) {
            /* translators: %s or %d: value named in the message. */
            throw new \InvalidArgumentException(sprintf(__('At most %d sources', 'nucleo'), Sources::MAX_SOURCES)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error.
        }
        $raw[$source->id] = $source->toArray(true);
        self::write(Sources::OPTION, $raw);
    }

    public static function delete(string $id): void
    {
        $raw = self::read(Sources::OPTION);
        unset($raw[$id]);
        self::write(Sources::OPTION, $raw);

        $status = self::read(Sources::STATUS_OPTION);
        unset($status[$id]);
        self::write(Sources::STATUS_OPTION, $status);

        $calls = self::read(Sources::CALLS_OPTION);
        unset($calls[$id]);
        self::write(Sources::CALLS_OPTION, $calls);
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function status(string $id): ?array
    {
        $status = self::read(Sources::STATUS_OPTION)[$id] ?? null;
        return is_array($status) ? $status : null;
    }

    /**
     * @param array<string,mixed> $status
     */
    public static function setStatus(string $id, array $status): void
    {
        $all = self::read(Sources::STATUS_OPTION);
        $all[$id] = $status;
        self::write(Sources::STATUS_OPTION, $all);
    }

    public static function lastCall(string $id): int
    {
        $at = self::read(Sources::CALLS_OPTION)[$id] ?? 0;
        return is_int($at) ? $at : 0;
    }

    public static function setLastCall(string $id, int $at): void
    {
        $calls = self::read(Sources::CALLS_OPTION);
        $calls[$id] = $at;
        self::write(Sources::CALLS_OPTION, $calls);
    }

    /**
     * @return array<mixed>
     */
    private static function read(string $option): array
    {
        $value = get_option($option, []);
        return is_array($value) ? $value : [];
    }

    /**
     * @param array<mixed> $value
     */
    private static function write(string $option, array $value): void
    {
        update_option($option, $value, false);
    }
}
