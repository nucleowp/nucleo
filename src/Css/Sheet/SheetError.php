<?php

declare(strict_types=1);

namespace Nucleo\Css\Sheet;

defined('ABSPATH') || exit;

/** Errore dell'analisi di un foglio: posizione (da 1), codice stabile e messaggio in inglese, già tradotto con __(). */
final class SheetError
{
    public function __construct(
        public readonly int $line,
        public readonly int $column,
        public readonly string $code,
        public readonly string $message,
    ) {
    }

    /** @return array{line:int,column:int,code:string,message:string} */
    public function toArray(): array
    {
        return ['line' => $this->line, 'column' => $this->column, 'code' => $this->code, 'message' => $this->message];
    }
}
