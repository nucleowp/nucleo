<?php

declare(strict_types=1);

namespace Nucleo\Expr\Wp;

defined('ABSPATH') || exit;

use Nucleo\Compiler\LinkRefs;
use Nucleo\Compiler\LinkTargets;
use Nucleo\Expr\Ast\Node;
use Nucleo\Expr\Check\Types;
use Nucleo\Expr\Check\TypeChecker;
use Nucleo\Expr\DataReader;
use Nucleo\Expr\Entity;
use Nucleo\Expr\Eval\Evaluator;
use Nucleo\Expr\Eval\GuardedReader;
use Nucleo\Expr\Eval\Stringify;
use Nucleo\Expr\ExprError;
use Nucleo\Expr\ExprException;
use Nucleo\Expr\Legacy\LegacyTranslator;
use Nucleo\Expr\Parse\Codec;
use Nucleo\Expr\Parse\Parser;
use Nucleo\Expr\Plan\ReadPlan;
use Nucleo\Expr\Plan\ReadPlanner;
use Nucleo\Expr\Scope;
use Nucleo\Expr\Type;
use Nucleo\Expr\TypeKind;
use Nucleo\Schema\ValidationError;

/** Implementazione di ExprService su WordPress. Istanza unica per richiesta: Expr::service(). */
final class WpExprService implements ExprService
{
    /** @var callable(ScopeContext): Scope */
    private $scopes;

    /** @var callable(RuntimeContext): DataReader */
    private $readers;

    /** @var callable(string): ?string */
    private $links;

    /** Letture fatte dalle valutazioni di questa istanza, condivise tra tutte. */
    private int $reads = 0;

    /**
     * @param (callable(ScopeContext): Scope)|null          $scopes  di serie ScopeFactory::fromWordPress()->make(...)
     * @param (callable(RuntimeContext): DataReader)|null   $readers di serie new WpDataReader($ctx, ScopeFactory::fromWordPress())
     * @param (callable(string): ?string)|null              $links   riferimento interno ("page:chi-siamo") → URL; di serie LinkRefs + LinkTargets::lookup
     */
    public function __construct(?callable $scopes = null, ?callable $readers = null, ?callable $links = null)
    {
        $factory = null;
        $wpFactory = static function () use (&$factory): ScopeFactory {
            return $factory ??= ScopeFactory::fromWordPress();
        };

        $this->scopes = $scopes ?? static fn (ScopeContext $scope): Scope => $wpFactory()->make($scope);
        $this->readers = $readers ?? static fn (RuntimeContext $ctx): DataReader => new WpDataReader($ctx, $wpFactory());
        $this->links = $links ?? static function (string $value): ?string {
            $ref = LinkRefs::parse($value);
            $target = $ref === null ? null : LinkTargets::lookup($ref);

            return $target === null ? null : LinkRefs::href($ref, $target['url']);
        };
    }

    /** @return list<ValidationError> */
    public function check(string $source, ScopeContext $scope, Destination $dest, string $path): array
    {
        [, , $errors] = $this->analyse($source, ($this->scopes)($scope), $dest);

        return array_map(
            static fn (ExprError $e): ValidationError => new ValidationError(
                $path,
                $e->message,
                null,
                [],
                $e->fix,
                $e->code,
                [$e->start, $e->end],
            ),
            $errors,
        );
    }

    public function compile(string $source, ScopeContext $scope, Destination $dest): CompiledExpr
    {
        $built = ($this->scopes)($scope);
        $node = (new Parser())->parse($source);
        $result = (new TypeChecker())->check($node, $built, $source);
        if ($result->errors !== []) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new ExprException($result->errors[0]);
        }
        $type = $result->type;
        $mismatch = $this->mismatch($type, $source, $dest);
        if ($mismatch !== null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messaggio per JSON e WP_Error, escapato da chi lo stampa in HTML.
            throw new ExprException($mismatch);
        }

        $plan = ReadPlanner::plan($node, $built);
        $ast = Codec::toArray($node);
        // param() legge la richiesta corrente: mai valutata al salvataggio, come site.logout_url
        $constant = $plan->isConstant() && !self::readsParam($ast);
        $value = null;
        if ($constant) {
            // espressione senza letture: nessuna radice, nessuna keyword, nessun refs()
            $value = Evaluator::evaluate($node, new class () implements DataReader {
                public function root(string $name): mixed
                {
                    return null;
                }

                public function field(Entity $owner, string $name): mixed
                {
                    return null;
                }

                public function referrers(Entity $target, string $postType, string $field): array
                {
                    return [];
                }

                public function countReferrers(Entity $target, string $postType, string $field): int
                {
                    return 0;
                }

                public function now(): \DateTimeImmutable
                {
                    return current_datetime();
                }

                public function param(string $name): ?string
                {
                    return null;
                }
            });
        }

        $deps = Deps::fromPlan($plan);
        // @live: param() o una dipendenza della radice collection (bind:collection:<campo>)
        $live = !$constant && (self::readsParam($ast) || self::readsCollection($deps));

        return new CompiledExpr(
            $source,
            $ast,
            $type->name(),
            $plan->cost,
            $deps,
            $constant,
            $value,
            !$constant && self::pageOnly($plan),
            $live,
        );
    }

    /** @param list<string> $deps */
    private static function readsCollection(array $deps): bool
    {
        foreach ($deps as $dep) {
            if (str_starts_with($dep, 'bind:collection:')) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $ast */
    private static function readsParam(array $ast): bool
    {
        if (($ast['k'] ?? null) === 'call' && ($ast['name'] ?? null) === 'param') {
            return true;
        }
        foreach ($ast as $value) {
            if (is_array($value) && self::readsParam($value)) {
                return true;
            }
        }

        return false;
    }

    /** Radici che su una pagina leggono la pagina stessa (anche i campi di ACF, Meta Box, JetEngine) o il sito: vedi CompiledExpr::pageOnly. */
    private const PAGE_ROOTS = ['post', 'author', 'site', 'acf', 'metabox', 'jetengine'];

    private static function pageOnly(ReadPlan $plan): bool
    {
        if ($plan->keywords || $plan->hops > 0 || $plan->paths === []) {
            return false;
        }
        foreach ($plan->paths as $path) {
            $root = substr($path, 0, strcspn($path, '.[('));
            if (!in_array($root, self::PAGE_ROOTS, true) || self::sessionPath($path)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Campo del sito che dipende da chi guarda: il link di uscita porta il nonce dell'utente e della sessione. Calcolato
     * al salvataggio scriverebbe nell'HTML pubblico il nonce di chi salva.
     */
    private static function sessionPath(string $path): bool
    {
        return $path === 'site.logout_url' || str_starts_with($path, 'site.logout_url.') || str_starts_with($path, 'site.logout_url[');
    }

    /** @return array{expr: ?string, kind: string, reason: ?string} */
    public function translate(string $kind, mixed $legacy, ScopeContext $scope): array
    {
        $known = ['bind', 'when', 'where', 'fieldCondition', 'orderBy'];
        if (!in_array($kind, $known, true) || ($kind === 'orderBy' ? !is_string($legacy) : !is_array($legacy))) {
            return ['expr' => null, 'kind' => 'invalid', 'reason' => 'unknown kind or legacy value of the wrong type'];
        }

        $translator = new LegacyTranslator(($this->scopes)($scope));
        $expr = match ($kind) {
            'bind' => $translator->bind($legacy),
            'when' => $translator->when($legacy),
            'where' => $translator->where($legacy),
            'fieldCondition' => $translator->fieldCondition($legacy),
            default => $translator->orderBy($legacy),
        };

        return [
            'expr' => $expr,
            'kind' => $translator->lastKind() ?? ($expr === null ? 'gap' : 'ok'),
            'reason' => $expr === null ? $translator->lastReason() : null,
        ];
    }

    public function evaluate(array $ast, RuntimeContext $ctx): mixed
    {
        try {
            $reader = GuardedReader::wrap(new BudgetReader(($this->readers)($ctx), $this->reads));

            return Evaluator::evaluate(Codec::fromArray($ast), $reader);
        } catch (\Throwable $e) {
            $this->failed($e);

            return null;
        }
    }

    public function text(array $ast, RuntimeContext $ctx): string
    {
        try {
            $reader = GuardedReader::wrap(new BudgetReader(($this->readers)($ctx), $this->reads));

            return Stringify::text(Evaluator::evaluate(Codec::fromArray($ast), $reader), $reader);
        } catch (\Throwable $e) {
            $this->failed($e);

            return '';
        }
    }

    public function holds(array $ast, RuntimeContext $ctx): bool
    {
        return $this->evaluate($ast, $ctx) === true;
    }

    public function render(array $ast, RuntimeContext $ctx, Destination $dest): string
    {
        try {
            $reader = GuardedReader::wrap(new BudgetReader(($this->readers)($ctx), $this->reads));
            $text = Stringify::text(Evaluator::evaluate(Codec::fromArray($ast), $reader), $reader);

            return match ($dest->escape) {
                'text' => esc_html($text),
                'html' => wp_kses_post($text),
                'url' => $this->url($text),
                default => str_replace(['<', '>', '{', '}', ';', '\\'], '', wp_strip_all_tags($text)),
            };
        } catch (\Throwable $e) {
            $this->failed($e);

            return '';
        }
    }

    /** Un riferimento interno diventa l'URL del bersaglio; null se non risolto. */
    private function url(string $text): string
    {
        if (LinkRefs::parse($text) !== null || LinkRefs::parseMedia($text) !== null) {
            $text = ($this->links)($text) ?? '';
        }

        // Lo schema si verifica prima di esc_url: non dipende dall'implementazione di esc_url caricata.
        $probe = preg_replace('/[\x00-\x20\x7F]+/', '', $text) ?? '';
        $scheme = wp_parse_url($probe, PHP_URL_SCHEME);
        if (is_string($scheme) && !in_array(strtolower($scheme), wp_allowed_protocols(), true)) {
            return '';
        }

        return esc_url($text, wp_allowed_protocols());
    }

    /**
     * Parse, controllo dei tipi e confronto con il tipo atteso dalla destinazione.
     *
     * @return array{0: ?Node, 1: ?Type, 2: list<ExprError>}
     */
    private function analyse(string $source, Scope $scope, Destination $dest): array
    {
        try {
            $node = (new Parser())->parse($source);
        } catch (ExprException $e) {
            return [null, null, [$e->error]];
        }

        $result = (new TypeChecker())->check($node, $scope, $source);
        if ($result->errors !== []) {
            return [$node, null, $result->errors];
        }

        $mismatch = $this->mismatch($result->type, $source, $dest);

        return [$node, $result->type, $mismatch === null ? [] : [$mismatch]];
    }

    /** Errore expr_type se il tipo non è assegnabile alla destinazione; null se va bene. */
    private function mismatch(Type $type, string $source, Destination $dest): ?ExprError
    {
        $expected = self::expected($dest);
        if (Types::assignable($type, $expected)) {
            return null;
        }

        $fix = null;
        if ($dest->kind === 'boolean') {
            $fix = 'filled(' . $source . ')';
        } elseif ($type->isList() && in_array($dest->kind, ['text', 'html', 'url', 'lang', 'css'], true)) {
            $fix = 'join(' . $source . ')';
        }

        return new ExprError(
            'expr_type',
            sprintf('The expression gives %s, but %s expects %s', $type->name(), $dest->key, $expected->name()),
            0,
            strlen($source),
            $fix,
        );
    }

    private static function expected(Destination $dest): Type
    {
        return match ($dest->kind) {
            'html' => Type::of(TypeKind::Html),
            'url' => Type::of(TypeKind::Url),
            'boolean', 'where' => Type::of(TypeKind::Boolean),
            'order' => Type::of(TypeKind::Any),
            default => Type::of(TypeKind::Text),
        };
    }

    /** Errore di valutazione: niente output, e con WP_DEBUG una segnalazione per gli sviluppatori. */
    private function failed(\Throwable $e): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG && function_exists('_doing_it_wrong')) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- _doing_it_wrong fa l'escape del messaggio.
            _doing_it_wrong(self::class, $e->getMessage(), '');
        }
    }
}
