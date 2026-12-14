<?php

declare(strict_types=1);

namespace Nucleo\Cli;

defined('ABSPATH') || exit;

/**
 * Impostazioni di "wp nucleo csv import": file --map-file sopra cui le opzioni assoc di WP-CLI prevalgono.
 * Forma del file: {"type", "mapping": {"<intestazione>": "<id colonna>"}, "rules", "cellOptions", "dialect"}.
 * Qui non si validano i valori: li valida il core (CsvImportRules, CsvCellOptions, CsvDialect).
 */
final readonly class CsvImportPlan
{
    /**
     * @param array<int|string,string> $mapping intestazione (o indice di colonna) → id colonna
     * @param array<string,mixed> $rules
     * @param array<string,mixed> $cellOptions
     * @param array<string,mixed> $dialect
     */
    public function __construct(
        public ?string $type,
        public array $mapping,
        public array $rules,
        public array $cellOptions,
        public array $dialect,
    ) {
    }

    /**
     * @throws \InvalidArgumentException con un messaggio per l'utente
     */
    public static function fromJson(string $json): self
    {
        try {
            $root = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- solo riga di comando e test.
            throw new \InvalidArgumentException(__('Invalid map file: not valid JSON.', 'nucleo'), 0, $e);
        }
        if (!$root instanceof \stdClass) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- solo riga di comando e test.
            throw new \InvalidArgumentException(__('Invalid map file: the root must be a JSON object.', 'nucleo'));
        }
        $data = get_object_vars($root);

        $type = $data['type'] ?? null;
        if ($type !== null && !is_string($type)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- solo riga di comando e test.
            throw new \InvalidArgumentException(__('Invalid map file: type must be a string.', 'nucleo'));
        }

        $mapping = $data['mapping'] ?? [];
        if ($mapping instanceof \stdClass) {
            $mapping = get_object_vars($mapping);
        }
        if (!is_array($mapping)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- solo riga di comando e test.
            throw new \InvalidArgumentException(__('Invalid map file: mapping must be an object or a list.', 'nucleo'));
        }
        $columns = [];
        foreach ($mapping as $header => $id) {
            // Null (colonna senza mappatura) diventa stringa vuota.
            $id ??= '';
            if (!is_string($id)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- solo riga di comando e test.
                throw new \InvalidArgumentException(__('Invalid map file: mapping values must be strings.', 'nucleo'));
            }
            $columns[$header] = $id;
        }

        return new self(
            $type,
            $columns,
            self::object($data, 'rules'),
            self::object($data, 'cellOptions'),
            self::object($data, 'dialect'),
        );
    }

    /**
     * Opzioni assoc di WP-CLI sopra il file. Assenti = resta il valore del file.
     *
     * @param array<string,mixed> $assoc
     * @throws \InvalidArgumentException se un'opzione con valore arriva senza valore o con mappa non valida
     */
    public function withAssoc(array $assoc): self
    {
        $type = self::text($assoc, 'type') ?? $this->type;

        $mapping = $this->mapping;
        $map = self::text($assoc, 'map');
        if ($map !== null) {
            $mapping = array_replace($mapping, self::parseMap($map));
        }

        $rules = self::strings($assoc, [
            'key' => 'key',
            'mode' => 'mode',
            'empty' => 'empty',
            'new-status' => 'newStatus',
        ], $this->rules);
        foreach (['create-terms' => 'createTerms', 'download-images' => 'downloadImages'] as $option => $name) {
            $flag = self::flag($assoc, $option);
            if ($flag !== null) {
                $rules[$name] = $flag;
            }
        }

        $cellOptions = self::strings($assoc, [
            'separator' => 'separator',
            'decimal' => 'decimal',
            'date-format' => 'dateFormat',
            'datetime-format' => 'datetimeFormat',
            'time-format' => 'timeFormat',
        ], $this->cellOptions);

        $dialect = self::strings($assoc, ['encoding' => 'encoding'], $this->dialect);
        $delimiter = self::text($assoc, 'delimiter');
        if ($delimiter !== null) {
            $dialect['delimiter'] = in_array($delimiter, ['tab', "\t", '\t'], true) ? "\t" : $delimiter;
        }

        return new self($type, $mapping, $rules, $cellOptions, $dialect);
    }

    /**
     * "Name=title,Price=field:price" → ['Name' => 'title', 'Price' => 'field:price'].
     * Ogni coppia si divide sull'ultimo "=".
     *
     * @return array<string,string>
     * @throws \InvalidArgumentException se una coppia è vuota, senza "=" o senza intestazione
     */
    public static function parseMap(string $map): array
    {
        $mapping = [];
        foreach (explode(',', $map) as $pair) {
            $pair = trim($pair);
            $eq = strrpos($pair, '=');
            if ($pair === '' || $eq === false) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- solo riga di comando e test.
                throw new \InvalidArgumentException(__('Invalid map: each pair must be header=column.', 'nucleo'));
            }
            $header = trim(substr($pair, 0, $eq));
            if ($header === '') {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- solo riga di comando e test.
                throw new \InvalidArgumentException(__('Invalid map: each pair must be header=column.', 'nucleo'));
            }
            $mapping[$header] = trim(substr($pair, $eq + 1));
        }

        return $mapping;
    }

    /**
     * La forma del file: le stesse chiavi che legge fromJson.
     *
     * @return array{type: ?string, mapping: array<int|string,string>, rules: array<string,mixed>, cellOptions: array<string,mixed>, dialect: array<string,mixed>}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'mapping' => $this->mapping,
            'rules' => $this->rules,
            'cellOptions' => $this->cellOptions,
            'dialect' => $this->dialect,
        ];
    }

    /**
     * Sezione del file che deve essere un oggetto (o vuota).
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function object(array $data, string $key): array
    {
        $value = $data[$key] ?? [];
        if ($value instanceof \stdClass) {
            return get_object_vars($value);
        }
        if ($value === []) {
            return [];
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- solo riga di comando e test.
        throw new \InvalidArgumentException(sprintf(/* translators: %s: key name */ __('Invalid map file: %s must be an object.', 'nucleo'), $key));
    }

    /**
     * Valore testuale di un'opzione assoc: null se assente.
     *
     * @param array<string,mixed> $assoc
     */
    private static function text(array $assoc, string $option): ?string
    {
        $value = $assoc[$option] ?? null;
        if ($value === null || is_string($value)) {
            return $value;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- solo riga di comando e test.
        throw new \InvalidArgumentException(sprintf(/* translators: %s: option name */ __('Option --%s needs a value.', 'nucleo'), $option));
    }

    /**
     * Flag booleano: presente = true; "false" o false = false; assente = null.
     *
     * @param array<string,mixed> $assoc
     */
    private static function flag(array $assoc, string $option): ?bool
    {
        $value = $assoc[$option] ?? null;
        if ($value === null) {
            return null;
        }

        return !in_array($value, [false, 'false'], true);
    }

    /**
     * Copia in $target le opzioni testuali presenti in $assoc; $names mappa opzione → chiave.
     *
     * @param array<string,mixed> $assoc
     * @param array<string,string> $names
     * @param array<string,mixed> $target
     * @return array<string,mixed>
     */
    private static function strings(array $assoc, array $names, array $target): array
    {
        foreach ($names as $option => $name) {
            $value = self::text($assoc, (string) $option);
            if ($value !== null) {
                $target[$name] = $value;
            }
        }

        return $target;
    }
}
