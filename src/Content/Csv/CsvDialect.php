<?php

declare(strict_types=1);

namespace Nucleo\Content\Csv;

defined('ABSPATH') || exit;

/** Dialetto di un file CSV rilevato da CsvCodec::detect. encoding: 'UTF-8' oppure 'Windows-1252'. */
final readonly class CsvDialect
{
    public const DELIMITERS = [',', ';', "\t"];

    public const ENCODINGS = ['UTF-8', 'Windows-1252'];

    public function __construct(
        public string $delimiter = ',',
        public string $encoding = 'UTF-8',
        public bool $bom = false,
    ) {
    }

    /**
     * Dialetto con delimitatore e codifica forzati da $override (chiavi delimiter, encoding). Una chiave assente,
     * null o '' lascia il valore rilevato. Il BOM resta quello rilevato.
     *
     * @param array<string,mixed> $override
     * @throws \InvalidArgumentException
     */
    public function with(array $override): self
    {
        $delimiter = $override['delimiter'] ?? null;
        $delimiter = $delimiter === null || $delimiter === '' ? $this->delimiter : $delimiter;
        if (!is_string($delimiter) || !in_array($delimiter, self::DELIMITERS, true)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new \InvalidArgumentException(__('Invalid delimiter: use comma, semicolon or tab.', 'nucleo'));
        }
        $encoding = $override['encoding'] ?? null;
        $encoding = $encoding === null || $encoding === '' ? $this->encoding : $encoding;
        if (!is_string($encoding) || !in_array($encoding, self::ENCODINGS, true)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new \InvalidArgumentException(__('Invalid encoding: use UTF-8 or Windows-1252.', 'nucleo'));
        }

        return new self($delimiter, $encoding, $this->bom);
    }

    /** @return array{delimiter:string,encoding:string,bom:bool} */
    public function toArray(): array
    {
        return ['delimiter' => $this->delimiter, 'encoding' => $this->encoding, 'bom' => $this->bom];
    }
}
