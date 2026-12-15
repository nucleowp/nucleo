<?php

declare(strict_types=1);

namespace Nucleo\Runtime;

defined('ABSPATH') || exit;

use Nucleo\Bindings\BindingResolver;
use Nucleo\Bindings\BindSlot;
use Nucleo\Bindings\BindTransform;
use Nucleo\Blocks\DynamicRenderer;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Expr\Wp\RuntimeContext;

/**
 * Slot nc/visibility: restituisce l'HTML del nodo solo se tutte le condizioni valgono per il visitatore.
 * Condizione sconosciuta = falsa; cache e crawler vedono il fallback vuoto.
 */
final class VisibilitySlot implements DynamicRenderer
{
    /** Valori salvati che contano come falso per una condizione uguale a true. */
    private const FALSY = ['', '0', 'false'];
    private const ROLE_PATTERN = '/^role:([a-z0-9_-]+)$/D';

    private const NOT_ROLE_PATTERN = '/^not_role:([a-z0-9_-]+)$/D';

    public function renderSlot(array $data): string
    {
        $html = $data['html'] ?? null;
        $when = $data['when'] ?? null;
        if (!is_string($html)) {
            return '';
        }
        // Condizione unica come espressione: vale se holds() è vero.
        if (is_array($when) && is_array($when['expr'] ?? null)) {
            return Expr::service()->holds($when['expr'], RuntimeContext::current()) ? $html : '';
        }
        if (!is_array($when) || $when === []) {
            return '';
        }

        foreach ($when as $condition) {
            $is = is_array($condition) ? ($condition['is'] ?? null) : null;
            if (!is_string($is) || !self::holds($is, is_array($condition) ? $condition : [])) {
                return '';
            }
        }

        return $html;
    }

    /** @param array<string,mixed> $condition */
    private static function holds(string $is, array $condition): bool
    {
        if ($is === 'logged_in') {
            return Viewer::loggedIn();
        }
        if ($is === 'logged_out') {
            return !Viewer::loggedIn();
        }
        if (isset($condition['via']) && in_array($is, ['filled', 'empty', 'equals', 'not_equals', 'in'], true)) {
            // Senza contenuto collegato il campo è vuoto: valgono empty e not_equals.
            return (bool) BindSlot::onRelated($condition, static fn (): bool => self::holds($is, array_diff_key($condition, ['via' => true])), $is === 'empty' || $is === 'not_equals');
        }
        if ($is === 'filled' || $is === 'empty') {
            if (!is_array($condition['parts'] ?? null) && (!is_string($condition['source'] ?? null) || !is_string($condition['field'] ?? null))) {
                return false;
            }

            return $is === 'filled' ? self::filled($condition) : !self::filled($condition);
        }
        if ($is === 'equals' || $is === 'not_equals' || $is === 'in') {
            return self::compare($is, $condition);
        }
        if (preg_match(self::ROLE_PATTERN, $is, $m) === 1) {
            return in_array($m[1], Viewer::roles(), true);
        }
        if (preg_match(self::NOT_ROLE_PATTERN, $is, $m) === 1) {
            // Anonimo: nessun ruolo, quindi la condizione vale.
            return !in_array($m[1], Viewer::roles(), true);
        }

        return false;
    }

    /**
     * equals, not_equals e in: confronta il valore di un campo con "value" (scalare, o lista per in).
     *
     * @param array<string,mixed> $condition
     */
    private static function compare(string $is, array $condition): bool
    {
        if (!is_string($condition['source'] ?? null) || !is_string($condition['field'] ?? null)) {
            return false;
        }
        $value = $condition['value'] ?? null;
        $stored = BindSlot::stored((string) $condition['source'], (string) $condition['field']);

        if ($is === 'in') {
            if (!is_array($value)) {
                return false;
            }
            $expected = [];
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $expected[] = self::text($item);
                }
            }

            return array_intersect($stored, $expected) !== [];
        }
        if (!is_scalar($value)) {
            return false;
        }
        // Uguale a true: il campo ha un valore e non è falso. Vale per un sì/no ("1") e per qualunque campo
        // pieno (immagine, testo), così un parametro booleano di sezione si collega anche a un campo non booleano.
        $held = $value === true
            ? array_diff($stored, self::FALSY) !== []
            : in_array(self::text($value), $stored, true);

        return $is === 'equals' ? $held : !$held;
    }

    /** Testo di un valore scalare: true è '1', false è vuoto. */
    private static function text(int|float|string|bool $v): string
    {
        return is_bool($v) ? BindTransform::text($v) : (string) $v;
    }

    /** @param array<string,mixed> $condition */
    private static function filled(array $condition): bool
    {
        // Condizione di un parametro con parts: piena se almeno una parte è piena.
        if (is_array($condition['parts'] ?? null)) {
            foreach ($condition['parts'] as $part) {
                if (
                    is_array($part) && isset($part['source'], $part['field'])
                    && BindSlot::onRelated($part, static fn (): bool => self::filled(array_diff_key($part, ['via' => true])), false)
                ) {
                    return true;
                }
            }

            return false;
        }
        $source = (string) $condition['source'];
        $field = (string) $condition['field'];
        if (BindSlot::read($source, $field) !== '') {
            return true;
        }
        // Sottoripetitore della riga corrente di nc/repeater: pieno se ha almeno una riga.
        if ($source === 'item') {
            $rows = Loop::item()[$field] ?? null;

            return is_array($rows) && array_filter($rows, 'is_array') !== [];
        }
        if ($source !== 'nucleo') {
            return false;
        }

        // Ripetitore, anche annidato (programma.0.relatori): pieno se ha almeno una riga. Campo non ripetitore (null) = vuoto.
        $postId = RuntimeContext::documentPostId();

        return (BindingResolver::rowCount($postId, $field) ?? 0) > 0;
    }
}
