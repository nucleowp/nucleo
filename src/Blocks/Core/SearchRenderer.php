<?php

declare(strict_types=1);

namespace Nucleo\Blocks\Core;

defined('ABSPATH') || exit;

use Nucleo\Blocks\DynamicRenderer;
use Nucleo\Blocks\IconSlot;
use Nucleo\Blocks\Node;
use Nucleo\Blocks\Renderer;
use Nucleo\Blocks\RenderContext;
use Nucleo\Messages\BlockMessages;
use Nucleo\Runtime\Collection\CollectionIndex;

final class SearchRenderer implements Renderer, DynamicRenderer
{
    /** I messages (label, button, clear) vanno nei dati della slot: la compilazione li legge dal documento. */
    public function render(Node $node, RenderContext $ctx): string
    {
        // Icone dei ruoli button, input e clear: risolte qui alla compilazione, con i nomi di sempre nei dati della slot.
        $button = IconSlot::resolve('nc/search', $node->settings, 'button');
        $input = IconSlot::resolve('nc/search', $node->settings, 'input');
        $clear = IconSlot::resolve('nc/search', $node->settings, 'clear');
        $data = [
            'class' => trim($ctx->classes($node)),
            'messages' => BlockMessages::forNode($node),
            // Solo i testi del documento: i predefiniti si traducono a ogni richiesta in renderSlot.
            'label' => self::text($node->content['label'] ?? null, ''),
            'button' => self::text($node->content['buttonLabel'] ?? null, ''),
            'placeholder' => self::text($node->content['placeholder'] ?? null, ''),
            'clearLabel' => self::text($node->content['clearLabel'] ?? null, ''),
            'hideLabel' => ($node->settings['hideLabel'] ?? false) === true,
            'target' => self::text($node->settings['target'] ?? null, ''),
            'buttonIcon' => $button['name'],
            'buttonIconOnly' => $button['only'],
            'inputIcon' => $input['name'],
            'inputIconPosition' => $input['position'],
            'clearButton' => ($node->settings['clearButton'] ?? false) === true,
            'navigate' => ($node->settings['navigate'] ?? false) === true,
            // Senza nome (impostazione vuota o icona non data) il pulsante di svuotamento resta con × come prima.
            'clearIcon' => $clear['name'] !== '' ? $clear['name'] : 'x',
        ];
        // resetFilters: il dato c'e' solo se attivo, gli slot compilati prima restano uguali.
        if (($node->settings['resetFilters'] ?? false) === true) {
            $data['resetFilters'] = true;
        }
        // focusRing: il dato c'e' solo se diverso da field, gli slot compilati prima restano uguali.
        $focusRing = $node->settings['focusRing'] ?? 'field';
        if (in_array($focusRing, ['control', 'block', 'none'], true)) {
            $data['focusRing'] = $focusRing;
        }
        // La posizione end del pulsante e' nuova: il dato c'e' solo con end, i dati di oggi restano uguali.
        if ($button['position'] === 'end') {
            $data['buttonIconPosition'] = 'end';
        }

        return $ctx->slot('nc/search', $data, '');
    }

    public function renderSlot(array $data): string
    {
        $class = is_string($data['class'] ?? null) ? $data['class'] : '';
        $messages = is_array($data['messages'] ?? null) ? $data['messages'] : [];
        $label = BlockMessages::pick($messages, 'label') ?? (is_string($data['label'] ?? null) && $data['label'] !== '' ? $data['label'] : __('Search', 'nucleo'));
        // Senza testo nel documento (o slot compilato prima di buttonLabel) il pulsante usa il testo tradotto.
        $button = BlockMessages::pick($messages, 'button') ?? (is_string($data['button'] ?? null) && $data['button'] !== '' ? $data['button'] : __('Search', 'nucleo'));
        $placeholder = is_string($data['placeholder'] ?? null) ? $data['placeholder'] : '';
        $labelClass = ($data['hideLabel'] ?? false) === true ? 'nc-search__label screen-reader-text' : 'nc-search__label';
        $id = wp_unique_id('nc-search-');
        $buttonIcon = IconSlot::span(is_string($data['buttonIcon'] ?? null) ? $data['buttonIcon'] : '', 'nc-search__button-icon');
        // Posizione end del pulsante: l'icona va dopo il testo. Senza icona non cambia nulla.
        $buttonEnd = ($data['buttonIconPosition'] ?? '') === 'end' && $buttonIcon !== '';
        $buttonIconBefore = $buttonEnd ? '' : $buttonIcon;
        $buttonIconAfter = $buttonEnd ? $buttonIcon : '';
        $inputIcon = IconSlot::span(is_string($data['inputIcon'] ?? null) ? $data['inputIcon'] : '', 'nc-search__input-icon');
        // Con inputIconPosition outside l'icona sta prima del controllo, nella riga del form; senza icona non cambia nulla.
        $outside = ($data['inputIconPosition'] ?? '') === 'outside' && $inputIcon !== '';
        $iconBefore = $outside ? $inputIcon : '';
        $iconInside = $outside ? '' : $inputIcon;

        // Target valido: il form resta sulla pagina corrente e il campo ha il nome del parametro della collezione.
        $target = is_string($data['target'] ?? null) ? $data['target'] : '';
        // Due forme: "<prefisso>_<chiave>" del filtro, o il nome condiviso filters[].urlParam (mai s, la ricerca del sito).
        $targeted = preg_match('/\A[a-z]{1,8}_[a-z0-9_-]{1,40}\z/', $target) === 1
            || ($target !== 's' && preg_match(\Nucleo\Runtime\Collection\CollectionConfig::URL_PARAM_RE, $target) === 1);
        $action = $targeted ? '' : ' action="' . esc_url(home_url('/')) . '"';
        $targetAttr = $targeted ? ' data-nc-target="' . esc_attr($target) . '"' . (($data['navigate'] ?? false) === true ? ' data-navigate' : '') : '';
        // Nomi dei filtri da togliere a ogni nuovo testo: li dà la richiesta, così valgono anche le collection non mostrate.
        if ($targeted && ($data['resetFilters'] ?? false) === true) {
            $targetAttr .= ' data-reset-filters="' . esc_attr(implode(' ', CollectionIndex::filterParamsOf($target))) . '"';
        }
        $name = $targeted ? $target : 's';
        if ($targeted) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- valore di ricerca solo da mostrare nel campo, senza modificare dati.
            $raw = isset($_GET[$target]) && is_string($_GET[$target]) ? sanitize_text_field(wp_unslash($_GET[$target])) : '';
            $value = mb_substr($raw, 0, 100);
        } else {
            $value = get_search_query();
        }

        // Ricerca del sito: il campo lingua di WPML (se presente) tiene la ricerca nella lingua corrente.
        $languageField = $targeted ? '' : (string) \Nucleo\Support\Optional::call('Nucleo\\Integrations\\Wpml\\Api', 'searchLanguageField');

        // Con un'icona il testo del pulsante resta solo per i lettori di schermo se buttonIconOnly; senza icona e' sempre visibile.
        $buttonText = esc_html($button);
        if ($buttonIcon !== '' && ($data['buttonIconOnly'] ?? false) === true) {
            $buttonText = '<span class="nc-search__button-text screen-reader-text">' . $buttonText . '</span>';
        }

        $input = '<input class="nc-search__field" type="search" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '"'
            . ($placeholder !== '' ? ' placeholder="' . esc_attr($placeholder) . '"' : '') . '>';

        // Pulsante di svuotamento: nascosto qui, lo mostra view.js quando il campo ha testo.
        $clearButton = ($data['clearButton'] ?? false) === true;
        $clear = '';
        if ($clearButton) {
            $clearLabel = BlockMessages::pick($messages, 'clear') ?? (is_string($data['clearLabel'] ?? null) && $data['clearLabel'] !== '' ? $data['clearLabel'] : __('Clear search', 'nucleo'));
            $clearIcon = is_string($data['clearIcon'] ?? null) ? $data['clearIcon'] : 'x';
            $clearSvg = $clearIcon !== '' ? IconRenderer::svg($clearIcon) : '';
            $clear = '<button class="nc-search__clear" type="button" aria-label="' . esc_attr($clearLabel) . '" hidden>'
                . ($clearSvg !== '' ? $clearSvg : '&times;') . '</button>';
        }

        // focusRing control: l'anello va sul contenitore del campo, che quindi c'e' sempre.
        $focusRing = in_array($data['focusRing'] ?? '', ['control', 'block', 'none'], true) ? (string) $data['focusRing'] : 'field';
        $field = $input;
        if ($inputIcon !== '' || $clearButton || $focusRing === 'control') {
            $field = '<span class="nc-search__control' . ($outside ? ' nc-search__control--outside' : '') . '">' . $iconInside . $input . $clear . '</span>';
        }
        $formClass = $outside ? trim($class . ' nc-search--icon-outside') : $class;
        if ($focusRing !== 'field') {
            $formClass = trim($formClass . ' nc-search--focus-' . $focusRing);
        }

        return '<form role="search" method="get"' . $action . $targetAttr . ' class="' . esc_attr($formClass) . '">'
            . '<label class="' . $labelClass . '" for="' . esc_attr($id) . '">' . esc_html($label) . '</label>'
            . $iconBefore
            . $field
            . '<button class="nc-search__button" type="submit">' . $buttonIconBefore . $buttonText . $buttonIconAfter . '</button>'
            . $languageField
            . '</form>';
    }

    private static function text(mixed $value, string $default): string
    {
        return is_string($value) && $value !== '' ? $value : $default;
    }
}
