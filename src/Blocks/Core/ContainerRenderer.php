<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;
use Nucleo\Blocks\NodeValidator;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Schema\ValidationError;

final class ContainerRenderer implements Renderer, NodeValidator
{
    /** Lunghezza massima del nome del link ricavato dal testo dei figli. */
    private const LABEL_MAX = 150;

    public function render(Node $node, RenderContext $ctx): string
    {
        $modifier = ($node->settings['layout'] ?? 'flex') === 'grid' ? 'grid' : 'flex';
        $children = $ctx->renderChildren($node);

        // Card cliccabile: serve un href sicuro e un nome accessibile (settings.label, o il testo statico dei figli).
        $cover = $this->cover($node, $children);

        $class = htmlspecialchars(
            $ctx->classes($node, 'nc-container--' . $modifier, ...($cover === '' ? [] : ['nc-container--linked'])),
            ENT_QUOTES,
            'UTF-8'
        );

        // Ancora per i link interni (#iscriviti): solo minuscole, cifre e trattini, altrimenti nessun id.
        $anchor = $node->settings['anchor'] ?? null;
        $id = is_string($anchor) && preg_match('/^[a-z][a-z0-9-]{0,63}$/', $anchor) === 1 ? ' id="' . $anchor . '"' : '';

        return '<div' . $id . ' class="' . $class . '">' . $cover . $children . '</div>';
    }

    /** Link che copre la card; stringa vuota senza nome accessibile o con href non sicuro. */
    private function cover(Node $node, string $children): string
    {
        $href = ButtonRenderer::safeHref($node->settings['href'] ?? null);
        if ($href === null) {
            return '';
        }
        $label = $node->settings['label'] ?? null;
        $label = is_string($label) && trim($label) !== '' ? trim($label) : self::textOf($children);
        if ($label === '') {
            return '';
        }

        return '<a class="nc-container__link" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8')
            . '" aria-label="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '"></a>';
    }

    /**
     * Testo statico dei figli, su una riga e accorciato. I valori collegati ai dati stanno negli slot, fuori dall'HTML
     * compilato: non entrano nel nome.
     */
    private static function textOf(string $html): string
    {
        // Commenti e token dei bind (__NCB1__) non sono testo: il valore arriva solo a runtime.
        $html = (string) preg_replace(['/<!--.*?-->/s', '/__NCB\d+__/'], ' ', $html);
        $text = html_entity_decode(wp_strip_all_tags((string) preg_replace('/<(br|\/p|\/h[1-6]|\/li|\/div)\b[^>]*>/i', ' $0', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > self::LABEL_MAX ? rtrim(mb_substr($text, 0, self::LABEL_MAX - 1)) . '…' : $text;
    }

    public function validateNode(array $node, string $path): array
    {
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $bind = is_array($node['bind'] ?? null) ? $node['bind'] : [];
        $href = (is_string($settings['href'] ?? null) && trim($settings['href']) !== '') || isset($bind['settings.href']);
        $label = (is_string($settings['label'] ?? null) && trim($settings['label']) !== '') || isset($bind['settings.label']);
        if (!$href || $label || self::hasStaticText($node['children'] ?? null)) {
            return [];
        }

        return [new ValidationError(
            "$path/settings/label",
            __('a container with href needs a label: without it the link has no name and is not printed', 'nucleo'),
            null,
            [],
            __('add settings.label, or bind it to the text of the card (bind settings.label)', 'nucleo'),
            'link_label_missing',
        )];
    }

    /** Vero se un discendente ha un testo scritto nel content e non collegato ai dati: diventa il nome del link. */
    private static function hasStaticText(mixed $children): bool
    {
        foreach (is_array($children) ? $children : [] as $child) {
            if (!is_array($child)) {
                continue;
            }
            $bind = is_array($child['bind'] ?? null) ? $child['bind'] : [];
            foreach (is_array($child['content'] ?? null) ? $child['content'] : [] as $key => $value) {
                if (
                    in_array((string) $key, ['text', 'html', 'label', 'title', 'caption'], true) && is_string($value)
                    && trim(wp_strip_all_tags($value)) !== '' && !isset($bind['content.' . $key])
                ) {
                    return true;
                }
            }
            if (self::hasStaticText($child['children'] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
