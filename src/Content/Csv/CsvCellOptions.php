<?php

declare(strict_types=1);

namespace Nucleo\Content\Csv;

defined('ABSPATH') || exit;

/**
 * Opzioni di conversione delle celle (CsvCells). I formati di data sono formati PHP di DateTimeImmutable;
 * in import si accetta anche la forma di export (Y-m-d, Y-m-d H:i, H:i).
 */
final readonly class CsvCellOptions
{
    public function __construct(
        public string $separator = '|',
        public string $decimal = '.',
        public string $dateFormat = 'Y-m-d',
        public string $datetimeFormat = 'Y-m-d H:i',
        public string $timeFormat = 'H:i',
    ) {
    }

    /**
     * Chiavi: separator, decimal ('.' o ','), dateFormat, datetimeFormat, timeFormat. Quelle assenti hanno il default.
     *
     * @param array<string,mixed> $input
     * @throws \InvalidArgumentException con un messaggio per l'utente
     */
    public static function fromArray(array $input): self
    {
        $default = new self();
        $value = static function (string $key, string $fallback) use ($input): string {
            $raw = $input[$key] ?? $fallback;
            if (!is_string($raw) || $raw === '') {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
                throw new \InvalidArgumentException(sprintf(/* translators: %s: option name. */ __('Invalid cell option: %s.', 'nucleo'), $key));
            }

            return $raw;
        };
        $options = new self(
            $value('separator', $default->separator),
            $value('decimal', $default->decimal),
            $value('dateFormat', $default->dateFormat),
            $value('datetimeFormat', $default->datetimeFormat),
            $value('timeFormat', $default->timeFormat),
        );
        if (!in_array($options->decimal, ['.', ','], true)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new \InvalidArgumentException(sprintf(/* translators: %s: option name. */ __('Invalid cell option: %s.', 'nucleo'), 'decimal'));
        }

        return $options;
    }
}
