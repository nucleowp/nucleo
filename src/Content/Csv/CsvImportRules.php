<?php

declare(strict_types=1);

namespace Nucleo\Content\Csv;

defined('ABSPATH') || exit;

/**
 * Regole di CsvImporter::run.
 * key: 'slug', 'id' oppure 'field:<chiave>'. mode: 'create', 'update' o 'both'. empty: 'ignore' (chiave omessa)
 * o 'clear' (valore vuoto della colonna). newStatus: stato dei nuovi senza colonna status.
 */
final readonly class CsvImportRules
{
    public const MODES = ['create', 'update', 'both'];
    public const EMPTY = ['ignore', 'clear'];
    public const NEW_STATUSES = ['draft', 'pending', 'publish', 'private'];

    public function __construct(
        public string $key = 'slug',
        public string $mode = 'both',
        public string $empty = 'ignore',
        public string $newStatus = 'draft',
        public bool $createTerms = false,
        public bool $downloadImages = false,
    ) {
    }

    /**
     * @param array<string,mixed> $input chiavi come le proprietà; assenti = default
     * @throws \InvalidArgumentException con un messaggio per l'utente
     */
    public static function fromArray(array $input): self
    {
        $d = new self();
        $rules = new self(
            is_string($input['key'] ?? null) ? $input['key'] : $d->key,
            is_string($input['mode'] ?? null) ? $input['mode'] : $d->mode,
            is_string($input['empty'] ?? null) ? $input['empty'] : $d->empty,
            is_string($input['newStatus'] ?? null) ? $input['newStatus'] : $d->newStatus,
            (bool) ($input['createTerms'] ?? $d->createTerms),
            (bool) ($input['downloadImages'] ?? $d->downloadImages),
        );
        $keyOk = in_array($rules->key, ['slug', 'id'], true) || preg_match('/\Afield:[a-z0-9_-]+\z/i', $rules->key) === 1;
        $bad = match (true) {
            !$keyOk => 'key',
            !in_array($rules->mode, self::MODES, true) => 'mode',
            !in_array($rules->empty, self::EMPTY, true) => 'empty',
            !in_array($rules->newStatus, self::NEW_STATUSES, true) => 'newStatus',
            default => null,
        };
        if ($bad !== null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new \InvalidArgumentException(sprintf(/* translators: %s: rule name. */ __('Invalid import rule: %s.', 'nucleo'), $bad));
        }

        return $rules;
    }
}
