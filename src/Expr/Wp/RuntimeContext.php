<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp;

defined('ABSPATH') || exit;

use Nucleo\Runtime\Loop;

/**
 * I dati di una richiesta per valutare un albero salvato. Contratto: docs/contracts/expr-integration.md.
 * item: elemento del ciclo (WP_Post, WP_Term o riga di un ripetitore o componente).
 * formValues e vars: già tagliati a maxLength da chi li passa.
 * search: testo cercato nella nc/collection che disegna la scheda; null fuori da una sua scheda o senza ricerca.
 */
final class RuntimeContext
{
    /**
     * @param \WP_Post|\WP_Term|array<string,mixed>|null $item
     * @param array<string,mixed> $formValues
     * @param array<string,mixed> $vars
     */
    public function __construct(
        public readonly ?int $postId = null,
        public readonly ?int $termId = null,
        public readonly \WP_Post|\WP_Term|array|null $item = null,
        public readonly array $formValues = [],
        public readonly array $vars = [],
        public readonly ?string $search = null,
    ) {
    }

    /** Contesto della richiesta in corso: elemento del ciclo di Loop, altrimenti l'oggetto richiesto. */
    public static function current(): self
    {
        $post = Loop::post();
        $term = Loop::term();
        $item = Loop::active() ? (Loop::item() ?? $post ?? $term) : null;
        $postId = self::documentPostId();
        if ($term === null) {
            $queried = get_queried_object();
            $term = $queried instanceof \WP_Term ? $queried : null;
        }

        return new self($postId > 0 ? $postId : null, $term?->term_id, $item, search: $item !== null ? Loop::search() : null);
    }

    /**
     * Post del documento: quello del ciclo, altrimenti l'oggetto richiesto solo se è un post. Su un archivio di termine
     * o di autore get_queried_object_id() è l'id del termine o dell'utente, non quello di un post: 0.
     */
    public static function documentPostId(): int
    {
        $post = Loop::post();
        if ($post !== null) {
            return $post->ID;
        }
        $queried = get_queried_object();

        return $queried instanceof \WP_Post ? $queried->ID : 0;
    }

    /**
     * @param array<string,mixed> $formValues
     * @param array<string,mixed> $vars
     */
    public function withForm(array $formValues, array $vars = []): self
    {
        return new self($this->postId, $this->termId, $this->item, $formValues, $vars, $this->search);
    }
}
