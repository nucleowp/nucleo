<?php

declare(strict_types=1);

namespace Nucleo\Css\Sheet;

defined('ABSPATH') || exit;

/**
 * Esito di Analyzer::analyze. css: il foglio da servire, ricostruito dai token (commenti tolti, url(media:...) già
 * risolti); vuoto se ci sono errori. classes: nomi delle classi nei selettori (senza punto, ordinati, unici).
 * media: file citati come media:<file>, unici, in ordine di comparsa.
 */
final class SheetResult
{
    /**
     * @param list<SheetError> $errors
     * @param list<string> $classes
     * @param list<string> $media
     */
    public function __construct(
        public readonly string $css,
        public readonly array $errors,
        public readonly array $classes,
        public readonly array $media,
    ) {
    }

    public function ok(): bool
    {
        return $this->errors === [];
    }
}
