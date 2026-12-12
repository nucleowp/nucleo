<?php

declare(strict_types=1);

namespace Nucleo\Messages;

defined('ABSPATH') || exit;

/** Testo di un messaggio non valido. code: message_syntax, message_placeholder, message_function, message_live o un expr_*. */
final class MessageException extends \InvalidArgumentException
{
    /** @param list<string> $allowed valori ammessi da suggerire (segnaposto, funzioni) */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly string $fix = '',
        public readonly array $allowed = [],
    ) {
        parent::__construct($message);
    }
}
