<?php

declare(strict_types=1);

namespace Nucleo\Expr;

defined('ABSPATH') || exit;

/**
 * Accesso ai dati per il valutatore. Implementata dall'integrazione sopra BindingResolver e FieldValues.
 * Valori restituiti: string, int, float, bool, DateTimeImmutable, Option, Entity, liste di questi, o null.
 * Un campo Date restituisce Day (mezzanotte nel fuso del sito), un campo DateTime un DateTimeImmutable.
 * Le relazioni portano solo a contenuti pubblicati e senza password; i meta protetti seguono
 * BindingResolver::metaReadable; un nome che inizia con '_' in qualunque segmento vale null.
 */
interface DataReader
{
    /** Valore della radice (di solito un Entity), null se assente. */
    public function root(string $name): mixed;

    /** Campo di un'entità. Per kind row legge da $owner->row. */
    public function field(Entity $owner, string $name): mixed;

    /**
     * Contenuti pubblicati di $postType che puntano a $target con $field (refs()), al massimo Limits::MAX_SPREAD.
     *
     * @return list<Entity>
     */
    public function referrers(Entity $target, string $postType, string $field): array;

    /** Numero dei contenuti pubblicati di $postType che puntano a $target con $field, senza tetto (count(refs())). */
    public function countReferrers(Entity $target, string $postType, string $field): int;

    /** Ora corrente nel fuso del sito (today e now). */
    public function now(): \DateTimeImmutable;

    /** Parametro GET della richiesta corrente, ripulito; null se manca o è vuoto. */
    public function param(string $name): ?string;
}
