<?php

declare(strict_types=1);

namespace Nucleo\Extend;

defined('ABSPATH') || exit;

/** Esito di un'azione. message è per il visitatore; data resta sul server. */
final class ActionResult
{
    /**
     * @param array<string,mixed> $data
     * @param array<string,string> $fieldErrors messaggi per campo del modulo, per il visitatore
     */
    public function __construct(
        public readonly bool $ok,
        public readonly string $message = '',
        public readonly array $data = [],
        public readonly array $fieldErrors = [],
    ) {
    }

    public static function ok(string $message = ''): self
    {
        return new self(true, $message);
    }

    /** @param array<string,string> $fieldErrors */
    public static function fail(string $message, array $fieldErrors = []): self
    {
        return new self(false, $message, [], $fieldErrors);
    }
}
