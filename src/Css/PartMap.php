<?php

declare(strict_types=1);

namespace Nucleo\Css;

defined('ABSPATH') || exit;

/**
 * Chiavi di stile per le parti interne dei blocchi interattivi. Ogni chiave scrive una variabile CSS sul nodo;
 * il CSS del blocco la legge sui suoi elementi, con un valore di riserva preso dai token del sito, e la azzera
 * sulla propria radice per non ereditare i valori di un blocco esterno. PropertyMap unisce queste costanti alle sue.
 *
 * Gruppi: controls (nc/collection, nc/search, nc/slider: pillole, tendine, campi, frecce, anello di fuoco), buttons (nc/collection,
 * nc/search: Applica con la sua icona, Chiudi, Mostra altri, Cerca), choices (nc/collection: stato attivo, pannello a comparsa, voci,
 * conteggio, badge, chip dei filtri attivi, viste e loro stato attivo),
 * carousel (nc/slider: misura delle frecce, punti, distanza dal bordo), link (nc/post-title),
 * results (nc/collection: colonne e spazio della griglia dei risultati, anche per breakpoint),
 * fields (nc/native-form: etichette, testi di aiuto, legend dei gruppi, segni obbligatorio e facoltativo, altezza dei campi),
 * overlay (nc/offcanvas: fondo, pulsante di chiusura, foglio).
 */
final class PartMap
{
    public const MAP = [
        'controlBackground' => ['controls', '--nc-control-bg'],
        'controlColor' => ['controls', '--nc-control-color'],
        'controlBorder' => ['controls', '--nc-control-border'],
        'controlRadius' => ['controls', '--nc-control-radius'],
        'controlPadding' => ['controls', '--nc-control-padding'],
        'controlFocus' => ['controls', '--nc-control-focus'],
        'focusWidth' => ['controls', '--nc-control-focus-width'],
        'focusOffset' => ['controls', '--nc-control-focus-offset'],
        'buttonBackground' => ['buttons', '--nc-control-button-bg'],
        'buttonColor' => ['buttons', '--nc-control-button-color'],
        'buttonBorder' => ['buttons', '--nc-control-button-border'],
        'buttonRadius' => ['buttons', '--nc-control-button-radius'],
        'buttonPadding' => ['buttons', '--nc-control-button-padding'],
        'controlBackgroundActive' => ['choices', '--nc-control-active-bg'],
        'controlColorActive' => ['choices', '--nc-control-active-color'],
        'controlBorderActive' => ['choices', '--nc-control-active-border'],
        'popoverBackground' => ['choices', '--nc-control-popover-bg'],
        'popoverRadius' => ['choices', '--nc-control-popover-radius'],
        'popoverPadding' => ['choices', '--nc-control-popover-padding'],
        'popoverWidth' => ['choices', '--nc-control-popover-width'],
        'popoverMaxHeight' => ['choices', '--nc-control-popover-max-height'],
        'popoverShadow' => ['choices', '--nc-control-popover-shadow'],
        'popoverOffset' => ['choices', '--nc-control-popover-offset'],
        'popoverBorder' => ['choices', '--nc-control-popover-border'],
        'optionPadding' => ['choices', '--nc-control-option-padding'],
        'optionRadius' => ['choices', '--nc-control-option-radius'],
        'optionBackgroundHover' => ['choices', '--nc-control-option-hover-bg'],
        'optionWeightSelected' => ['choices', '--nc-control-option-selected-weight'],
        'optionCheckSize' => ['choices', '--nc-control-option-check-size'],
        'optionCheckAccent' => ['choices', '--nc-control-option-check-accent'],
        'countColor' => ['choices', '--nc-control-count-color'],
        'countSize' => ['choices', '--nc-control-count-size'],
        'controlBackgroundOpen' => ['choices', '--nc-control-open-bg'],
        'controlColorOpen' => ['choices', '--nc-control-open-color'],
        'controlBorderOpen' => ['choices', '--nc-control-open-border'],
        'controlBackgroundSelected' => ['choices', '--nc-control-selected-bg'],
        'controlColorSelected' => ['choices', '--nc-control-selected-color'],
        'controlBorderSelected' => ['choices', '--nc-control-selected-border'],
        'badgeBackground' => ['choices', '--nc-control-badge-bg'],
        'badgeColor' => ['choices', '--nc-control-badge-color'],
        'chipBackground' => ['choices', '--nc-control-chip-bg'],
        'chipColor' => ['choices', '--nc-control-chip-color'],
        'chipRadius' => ['choices', '--nc-control-chip-radius'],
        'chipPadding' => ['choices', '--nc-control-chip-padding'],
        'viewsBackground' => ['choices', '--nc-control-views-bg'],
        'viewsPadding' => ['choices', '--nc-control-views-padding'],
        'viewsRadius' => ['choices', '--nc-control-views-radius'],
        'viewBackground' => ['choices', '--nc-control-view-bg'],
        'viewActiveBackground' => ['choices', '--nc-control-view-active-bg'],
        'viewActiveColor' => ['choices', '--nc-control-view-active-color'],
        'viewActiveShadow' => ['choices', '--nc-control-view-active-shadow'],
        'applyIconSize' => ['buttons', '--nc-control-apply-icon-size'],
        'applyIconBackground' => ['buttons', '--nc-control-apply-icon-bg'],
        'applyIconColor' => ['buttons', '--nc-control-apply-icon-color'],
        'controlSize' => ['carousel', '--nc-control-size'],
        'dotColor' => ['carousel', '--nc-control-dot'],
        'dotColorActive' => ['carousel', '--nc-control-dot-active'],
        'controlsInset' => ['carousel', '--nc-control-inset'],
        'linkColor' => ['link', '--nc-link-color'],
        'linkColorHover' => ['link', '--nc-link-color-hover'],
        'linkDecoration' => ['link', '--nc-link-decoration'],
        'linkDecorationHover' => ['link', '--nc-link-decoration-hover'],
        'resultsColumns' => ['results', '--nc-collection-columns'],
        'rowsColumns' => ['results', '--nc-collection-rows-columns'],
        'resultsGap' => ['results', '--nc-collection-gap'],
        'labelColor' => ['fields', '--nc-form-label-color'],
        'labelSize' => ['fields', '--nc-form-label-size'],
        'labelWeight' => ['fields', '--nc-form-label-weight'],
        'helpColor' => ['fields', '--nc-form-help-color'],
        'legendColor' => ['fields', '--nc-form-legend-color'],
        'legendSize' => ['fields', '--nc-form-legend-size'],
        'legendWeight' => ['fields', '--nc-form-legend-weight'],
        'legendLine' => ['fields', '--nc-form-legend-line'],
        'markColor' => ['fields', '--nc-form-mark-color'],
        'optionalColor' => ['fields', '--nc-form-optional-color'],
        'fieldGap' => ['fields', '--nc-form-field-gap'],
        'fieldMinHeight' => ['fields', '--nc-form-field-min-height'],
        'controlBorderHover' => ['fields', '--nc-form-control-border-hover'], // bordo completo, come controlBorder
        'optionalWeight' => ['fields', '--nc-form-optional-weight'],
        'optionalSize' => ['fields', '--nc-form-optional-size'],
        'numberSize' => ['fields', '--nc-form-number-size'],
        'numberBorder' => ['fields', '--nc-form-number-border'],
        'numberColor' => ['fields', '--nc-form-number-color'],
        'numberFont' => ['fields', '--nc-form-number-font'],
        'numberFontSize' => ['fields', '--nc-form-number-font-size'],
        'numberWeight' => ['fields', '--nc-form-number-weight'],
        'controlMinHeight' => ['fields', '--nc-form-control-min-height'],
        'placeholderColor' => ['fields', '--nc-form-placeholder-color'],
        'checkSize' => ['fields', '--nc-form-check-size'],
        'checkAccent' => ['fields', '--nc-form-check-accent'],
        'checkRadius' => ['fields', '--nc-form-check-radius'],
        'navJustify' => ['fields', '--nc-form-nav-justify'],
        'errorColor' => ['fields', '--nc-form-error-color'],
        'textareaMinHeight' => ['fields', '--nc-form-textarea-min-height'],
        'backdropColor' => ['overlay', '--nc-offcanvas-backdrop'],
        'closeSize' => ['overlay', '--nc-offcanvas-close-size'],
        'closeColor' => ['overlay', '--nc-offcanvas-close-color'],
        'closeBackground' => ['overlay', '--nc-offcanvas-close-bg'],
        'closeRadius' => ['overlay', '--nc-offcanvas-close-radius'],
        'sheetRadius' => ['overlay', '--nc-offcanvas-sheet-radius'],
    ];

    /** Chiavi con un elenco chiuso di valori. */
    public const ENUMS = [
        'linkDecoration' => ['none', 'underline', 'inherit'],
        'linkDecorationHover' => ['none', 'underline', 'inherit'],
        'navJustify' => ['flex-start', 'center', 'flex-end', 'space-between'],
    ];

    /** Gruppo di token per chiave (TokenMatcher): un valore uguale a un token va scritto come token. */
    public const TOKENS = [
        'color' => [
            'controlBackground', 'controlColor', 'controlFocus', 'buttonBackground', 'buttonColor',
            'controlBackgroundActive', 'controlColorActive', 'popoverBackground', 'dotColor', 'dotColorActive',
            'linkColor', 'linkColorHover', 'labelColor', 'helpColor', 'legendColor', 'legendLine', 'markColor', 'optionalColor',
            'numberColor', 'placeholderColor', 'checkAccent', 'errorColor',
            'controlBackgroundOpen', 'controlColorOpen', 'controlBackgroundSelected',
            'controlColorSelected', 'optionBackgroundHover', 'optionCheckAccent', 'countColor', 'badgeBackground',
            'badgeColor', 'backdropColor', 'closeColor', 'closeBackground',
            'chipBackground', 'chipColor', 'viewsBackground', 'viewBackground', 'viewActiveBackground', 'viewActiveColor',
            'applyIconBackground', 'applyIconColor',
        ],
        'space' => [
            'controlPadding', 'buttonPadding', 'controlsInset', 'resultsGap', 'fieldGap',
            'popoverPadding', 'popoverOffset', 'optionPadding', 'chipPadding', 'viewsPadding',
        ],
        'radius' => [
            'controlRadius', 'buttonRadius', 'checkRadius',
            'popoverRadius', 'optionRadius', 'closeRadius', 'sheetRadius', 'chipRadius', 'viewsRadius',
        ],
        'shadow' => ['popoverShadow', 'viewActiveShadow'],
        'font' => ['numberFont'],
    ];
}
