<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Core\IconRenderer;
use Nucleo\Runtime\Viewer;

/** Markup del modulo nativo. Dati dello slot: {node, config: FormConfig::toArray(), class, success, successClass, partsStart, partsEnd}. */
final class FormView
{
    /** Lunghezza massima della parte decimale per il passo dei campi number. */
    private const MAX_DECIMALS = 15;
    /** Tag ammessi nell'etichetta del consenso: un link alla privacy, grassetto e corsivo. */
    private const CONSENT_TAGS = [
        'a' => ['href' => true, 'target' => true, 'rel' => true],
        'strong' => [],
        'em' => [],
    ];
    /** Tag ammessi nell'aiuto di un campo: come il consenso, con a capo. Niente target: il link resta nella scheda. */
    private const HELP_TAGS = [
        'a' => ['href' => true, 'rel' => true],
        'strong' => [],
        'em' => [],
        'br' => [],
    ];
    /** Valori del checkbox prefill che significano spuntato. */
    private const TRUTHY = [1, '1', true, 'true', 'yes', 'on'];

    /**
     * @param array<string,mixed> $data
     * @param array{status:string, ticket:string} $result esito letto da $_GET (nc_status, nc_ticket) per l'invio senza script
     */
    public static function render(array $data, FormConfig $config, int $doc, int $contextId, array $result): string
    {
        $loggedIn = Viewer::loggedIn();
        if ($config->audience === 'loggedIn' && !$loggedIn) {
            return '';
        }
        $node = $config->node;
        $simulated = Viewer::simulated();
        // Con un punto di vista l'invio va all'anteprima firmata: l'istantanea sostituisce i nonce.
        $action = $simulated
            ? FormPreview::actionUrl($config, $doc, $contextId)
            : rest_url('nucleo/v1/form/' . $doc . '/' . $node);
        $status = is_string($result['status'] ?? null) ? $result['status'] : '';
        $ticket = is_string($result['ticket'] ?? null) ? $result['ticket'] : '';
        $otp = $config->otp();
        $otpStep = $config->otpStep();
        $otpState = $status === 'otp' && $otp !== null;
        $labels = $config->labels;
        $count = max(1, count($config->steps));
        $class = is_string($data['class'] ?? null) ? $data['class'] : '';
        // Esito del figlio nc/form-success (slot): testo e classi, già resi.
        $success = is_string($data['success'] ?? null) ? $data['success'] : '';
        $successClass = is_string($data['successClass'] ?? null) ? $data['successClass'] : '';
        // Figli nc/form-part, già resi: prima dei campi e dopo i pulsanti. Dopo l'invio riuscito non si stampano.
        $partsStart = is_string($data['partsStart'] ?? null) ? $data['partsStart'] : '';
        $partsEnd = is_string($data['partsEnd'] ?? null) ? $data['partsEnd'] : '';
        // Ritorno senza JS con errori: valori inviati ed errori per campo, letti una volta sola.
        $back = $status === 'error' ? self::fallback($doc, $node) : ['values' => [], 'errors' => [], 'message' => ''];
        $fill = ['values' => $back['values'], 'errors' => $back['errors']];
        $fill = self::prefilled($config, $fill, $loggedIn);
        // Dopo un errore senza script vale solo ciò che è stato inviato: una casella tolta non torna spuntata.
        if ($back === ['values' => [], 'errors' => [], 'message' => '']) {
            $fill = self::withInitial($config, $fill);
        }
        if ($loggedIn) {
            // Dati dell'utente e nonce nella pagina: niente cache.
            self::noCache();
        }

        $message = match (true) {
            $status === 'done' => $labels['success'],
            // Il messaggio dell'azione (se c'è) sostituisce l'etichetta generica di errore.
            $status === 'error' => $back['message'] !== '' ? $back['message'] : $labels['error'],
            $otpState => $labels['sent'],
            default => '',
        };
        // Tipo di esito del messaggio: classe modificatrice e titolo (solo per done ed error).
        $kind = match (true) {
            $status === 'done' => 'done',
            $status === 'error' => 'error',
            $otpState => 'sent',
            default => '',
        };
        $title = match ($kind) {
            'done' => $labels['successTitle'],
            'error' => $labels['errorTitle'],
            default => '',
        };
        $messageClass = $message !== '' && $kind !== '' ? ' nc-native-form__message--' . $kind : '';
        $titleHtml = $message !== '' && $title !== ''
            ? '<strong class="nc-native-form__message-title">' . esc_html($title) . '</strong> '
            : '';
        // Titoli per lo script: li usa quando mostra un esito senza ricaricare la pagina.
        $titleAttrs = ($labels['successTitle'] !== '' ? ' data-success-title="' . esc_attr($labels['successTitle']) . '"' : '')
            . ($labels['errorTitle'] !== '' ? ' data-error-title="' . esc_attr($labels['errorTitle']) . '"' : '');
        $anchor = $config->anchor !== '' ? ' id="' . esc_attr($config->anchor) . '"' : '';
        // Con validateOn blur lo script valida ogni campo all'uscita; con submit (default) solo all'invio.
        $validate = $config->validateOn === 'blur' ? ' data-validate-on="blur"' : '';

        // Con verifica a metà modulo lo script chiede il codice al passo indicato e riempie il campo della prova.
        $otpAttrs = $otpStep !== null && $otp !== null
            ? ' data-otp-step="' . esc_attr((string) $otpStep) . '"'
                . ' data-otp-field="' . esc_attr(is_string($otp['field'] ?? null) ? $otp['field'] : '') . '"'
                . ' data-send-label="' . esc_attr($labels['sendCode']) . '"'
                . ' data-verify-label="' . esc_attr($labels['verify']) . '"'
            : '';

        // Con groupNumbering il CSS numera le legend dei gruppi di campi.
        $numbering = $config->groupNumbering !== 'none'
            ? ' data-numbering="' . esc_attr($config->groupNumbering) . '"'
            : '';

        // Icone (nc/icon) e spunte personalizzate: classi e variabili CSS sulla radice; un nome sconosciuto non stampa nulla.
        $submitSvg = $config->submitIcon !== '' ? IconRenderer::svg($config->submitIcon) : '';
        $errorSvg = $config->errorIcon !== '' ? IconRenderer::svg($config->errorIcon) : '';
        $selectSvg = $config->selectIcon !== '' ? IconRenderer::svg($config->selectIcon) : '';
        $nextSvg = $config->nextIcon !== '' ? IconRenderer::svg($config->nextIcon) : '';
        $backSvg = $config->backIcon !== '' ? IconRenderer::svg($config->backIcon) : '';
        $rootClass = 'nc-native-form ' . $class;
        $rootStyle = '';
        if ($config->checks === 'custom') {
            $rootClass .= ' nc-native-form--custom-checks';
        }
        if ($config->legendLayout === 'block') {
            $rootClass .= ' nc-native-form--legend-block';
        }
        if ($config->layout === 'inline') {
            $rootClass .= ' nc-native-form--inline';
        }
        if ($config->focusRing !== 'field') {
            $rootClass .= ' nc-native-form--focus-' . $config->focusRing;
        }
        if ($errorSvg !== '') {
            $rootClass .= ' nc-native-form--error-icon';
            $rootStyle .= '--nc-form-error-icon:url("data:image/svg+xml,' . rawurlencode(self::standaloneSvg($errorSvg)) . '");';
        }
        if ($selectSvg !== '') {
            $rootClass .= ' nc-native-form--select-icon';
            $rootStyle .= '--nc-form-select-icon:url("data:image/svg+xml,' . rawurlencode(self::standaloneSvg($selectSvg)) . '");';
        }
        $styleAttr = $rootStyle === '' ? '' : ' style="' . esc_attr($rootStyle) . '"';
        $submit = '<button type="submit" class="nc-native-form__submit">' . self::buttonContent('submit', $labels['submit'], $submitSvg, $config->submitIconPosition === 'end', $config->submitIconOnly) . '</button>';

        // Il controllo del browser non sostituisce quello dello script: i messaggi sono nel modulo.
        $html = '<form class="' . esc_attr(trim($rootClass)) . '" method="post" novalidate'
            . $styleAttr
            . $anchor
            . ' action="' . esc_url($action) . '"'
            . ($simulated
                ? ' data-preview="1"'
                : ' data-nonce-url="' . esc_url($action . '/nonce') . '"')
            // Con un campo file il modulo si invia anche senza script come multipart.
            . (in_array('file', array_column($config->fields, 'type'), true) ? ' enctype="multipart/form-data"' : '')
            . ' data-steps="' . $count . '"'
            . ' data-error-label="' . esc_attr($labels['error']) . '"'
            . ' data-nc-messages="' . esc_attr((string) wp_json_encode(FormMessages::all())) . '"'
            . $titleAttrs
            . $validate
            . $numbering
            . $otpAttrs . '>';
        if ($status !== 'done') {
            $html .= $partsStart;
        }
        $html .= '<p class="nc-native-form__message' . $messageClass . '" role="status" aria-live="polite">'
            . $titleHtml . esc_html($message) . '</p>';
        $html .= self::success($success, $successClass);

        if ($status === 'done') {
            return $html . '</form>';
        }

        if (!$simulated) {
            $html .= '<input type="hidden" name="_nc_nonce" value="' . esc_attr(FormRest::nonce($doc, $node)) . '">';
        }
        $html .= '<input type="hidden" name="_nc_ctx" value="' . esc_attr((string) $contextId) . '">';
        $html .= '<input type="hidden" name="_nc_back" value="' . esc_url(self::backUrl()) . '">';
        if ($loggedIn && !$simulated) {
            $html .= '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('wp_rest')) . '">';
        }
        if ($otpStep !== null) {
            $html .= '<input type="hidden" name="_nc_proof" value="">';
        }
        $html .= self::honeypot($node);

        // Nello stato otp né campi né passaggi: solo il blocco del codice, il messaggio e l'invio.
        if (!$otpState) {
            $html .= self::progress($config, $count);
            $html .= self::counter($labels['stepCounter'], $count, self::progressTotal($config, $count));
            // Captcha e pulsanti: con il modello (layout) li mette il marcatore, senza restano in fondo ai passaggi.
            $actions = ($config->captcha ? Captcha::widget($node) : '')
                . self::nav($labels, $backSvg, $nextSvg, $config, $submit);
            $html .= is_string($data['layout'] ?? null)
                ? self::layout($data['layout'], $config, $contextId, $fill, $actions)
                : (self::steps($config, $count, false, $contextId, $fill) . $actions);
        } else {
            $html .= '<div class="nc-native-form__nav">' . $submit . '</div>';
        }

        if ($otp !== null) {
            $html .= self::otp($node, $labels, $otpState, $otpState ? $ticket : '', $config->resendAfter);
        }

        return $html . $partsEnd . '</form>';
    }

    /**
     * Precompila i campi con prefill user.<campo> dall'utente collegato e param.<nome> dall'URL. Un valore già nel
     * ritorno senza JS vince; altrimenti il dato non vuoto sostituisce il valore del campo, vuoto o assente lo lascia
     * com'è. Un parametro letto toglie la pagina dalla cache.
     * @param array{values: array<string,string|list<string>>, errors: array<string,string>} $fill
     * @return array{values: array<string,string|list<string>>, errors: array<string,string>}
     */
    private static function prefilled(FormConfig $config, array $fill, bool $loggedIn): array
    {
        foreach ($config->fields as $field) {
            $prefill = $field['prefill'] ?? '';
            if (!is_string($prefill) || $prefill === '' || self::valueOf($fill, (string) $field['name']) !== '') {
                continue;
            }
            if (str_starts_with($prefill, 'param.')) {
                $value = \Nucleo\Expr\Wp\WpDataReader::queryParam(substr($prefill, 6));
                if ($value !== null) {
                    self::noCache();
                }
            } elseif ($loggedIn && str_starts_with($prefill, 'user.')) {
                $value = \Nucleo\Bindings\BindingResolver::value('user', substr($prefill, 5), 0);
            } else {
                continue;
            }
            // Il checkbox è spuntato con un valore vero (1, true, 'yes'...): il valore inviato è '1'.
            if ($field['type'] === 'checkbox') {
                // Un dato presente ma falso (0, 'no') vince su value: la casella resta vuota.
                if ($value !== null && $value !== '' && !in_array($value, self::TRUTHY, true)) {
                    $fill['values'][(string) $field['name']] = '';
                }
                $value = in_array($value, self::TRUTHY, true) ? '1' : '';
            }
            if ($value !== null && $value !== '') {
                $fill['values'][(string) $field['name']] = $value;
            }
        }

        return $fill;
    }

    /**
     * Valore iniziale (value) dei campi visibili che non ne hanno già uno da prefill.
     * @param array{values: array<string,string|list<string>>, errors: array<string,string>} $fill
     * @return array{values: array<string,string|list<string>>, errors: array<string,string>}
     */
    private static function withInitial(FormConfig $config, array $fill): array
    {
        foreach ($config->fields as $field) {
            $initial = FormConfig::initial($field);
            if ($initial !== '') {
                $fill['values'][(string) $field['name']] ??= $initial;
            }
        }

        return $fill;
    }

    /** Pagina con dati dell'utente o con nonce: non va in cache (vedi BindSlot::read). */
    private static function noCache(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- costante convenzionale dei plugin di cache.
            define('DONOTCACHEPAGE', true);
        }
    }

    /**
     * Valori e errori del ritorno senza JS: nc_back in query, letto e cancellato da FormRest. Vuoti se il token
     * manca, non è valido, è scaduto o è di un altro modulo. Con dati letti il documento non va in cache.
     * @return array{values: array<string,string|list<string>>, errors: array<string,string>, message: string}
     */
    private static function fallback(int $doc, string $node): array
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- il token è legato a documento e nodo in FormRest.
        $token = isset($_GET['nc_back']) ? sanitize_text_field(wp_unslash((string) $_GET['nc_back'])) : '';
        // phpcs:enable

        $data = FormRest::takeFallback($doc, $node, $token);
        if ($data === null) {
            return ['values' => [], 'errors' => [], 'message' => ''];
        }
        if (!defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- costante convenzionale dei plugin di cache.
            define('DONOTCACHEPAGE', true);
        }

        return $data;
    }

    /** Campo di trappola per i bot: fuori schermo via CSS, non nascosto con display:none. */
    private static function honeypot(string $node): string
    {
        $id = 'nc-' . $node . '-_nc_hp';

        return '<div class="nc-native-form__hp" aria-hidden="true">'
            . '<label for="' . esc_attr($id) . '">' . esc_html(__('Leave this field empty', 'nucleo')) . '</label>'
            . '<input type="text" name="_nc_hp" id="' . esc_attr($id) . '" tabindex="-1" autocomplete="off" value="">'
            . '</div>';
    }

    /**
     * Esito del figlio nc/form-success: nascosto, lo script lo mostra dopo l'invio riuscito. Vuoto senza figlio.
     * Il testo è già reso dal renderer dei figli: va stampato così com'è.
     */
    private static function success(string $html, string $class): string
    {
        if ($html === '') {
            return '';
        }
        $classes = trim('nc-native-form__success ' . $class);

        return '<div class="' . esc_attr($classes) . '" hidden tabindex="-1">' . $html . '</div>';
    }

    /**
     * Passaggi: un fieldset per passo. Senza passaggi, un solo fieldset senza legend.
     * Un campo con passo oltre il numero dei passaggi va all'ultimo. Un campo con condizione sul contenuto
     * della pagina falsa non si stampa.
     * @param array{values: array<string,string|list<string>>, errors: array<string,string>} $fill
     */
    private static function steps(FormConfig $config, int $count, bool $hidden, int $contextId = 0, array $fill = ['values' => [], 'errors' => []]): string
    {
        $groups = array_fill(0, $count, []);
        foreach ($config->fields as $field) {
            if ($field['type'] === 'context' || self::omitted($field, $contextId)) {
                continue;
            }
            $index = min($field['step'], $count - 1);
            $groups[$index][] = $field;
        }

        if ($config->steps === []) {
            return self::step(0, null, '', $hidden, self::fields($groups[0], $config->node, $config->labels, $fill));
        }

        $html = '';
        foreach ($config->steps as $index => $step) {
            $text = is_string($step['description'] ?? null) ? $step['description'] : '';
            $html .= self::step($index, $step['title'], $text, $hidden, self::fields($groups[$index], $config->node, $config->labels, $fill), is_string($step['backLabel'] ?? null) ? $step['backLabel'] : '');
        }

        return $html;
    }

    /**
     * Pulsanti del passo: indietro e avanti (nascosti, li mostra lo script) e invio. Il nodo ha la classe nc-native-form__nav.
     * @param array<string,string> $labels
     */
    private static function nav(array $labels, string $backSvg, string $nextSvg, FormConfig $config, string $submit): string
    {
        return '<div class="nc-native-form__nav">'
            . '<button type="button" class="nc-native-form__back" data-action="back"'
            . ($labels['codeBack'] === '' ? '' : ' data-code-label="' . esc_attr($labels['codeBack']) . '"')
            . ' hidden>' . self::buttonContent('back', $labels['back'], $backSvg, $config->backIconPosition === 'end', $config->backIconOnly) . '</button>'
            . '<button type="button" class="nc-native-form__next" data-action="next" hidden>' . self::buttonContent('next', $labels['next'], $nextSvg, $config->nextIconPosition === 'end', $config->nextIconOnly) . '</button>'
            . $submit
            . '</div>';
    }

    /**
     * Modello del modulo (dato layout dello slot): il testo si copia com'è, i marcatori di FormPieces diventano
     * campi, passi e pulsanti. Un solo pulsante: vince il primo marcatore, gli altri si tolgono. Senza marcatore
     * dei pulsanti, $actions va in fondo.
     * @param array{values: array<string,string|list<string>>, errors: array<string,string>} $fill
     */
    private static function layout(string $template, FormConfig $config, int $contextId, array $fill, string $actions): string
    {
        $actionMarks = 0;
        $template = (string) preg_replace_callback(
            '/<!--nc:fa \|[a-zA-Z0-9_ -]*-->/',
            static function (array $match) use (&$actionMarks): string {
                return ++$actionMarks === 1 ? $match[0] : '';
            },
            $template,
        );
        $html = self::layoutRun($template, $config, $contextId, $fill, $actions);

        return $actionMarks === 0 ? $html . $actions : $html;
    }

    /**
     * Un modello di layout(): campi consecutivi senza testo tra loro in un solo fields(), così i gruppi restano
     * come prima. Il contenuto di un passo (tra apertura e chiusura) si elabora con le stesse regole.
     * @param array{values: array<string,string|list<string>>, errors: array<string,string>} $fill
     */
    private static function layoutRun(string $template, FormConfig $config, int $contextId, array $fill, string $actions): string
    {
        preg_match_all(FormPieces::MARK_RE, $template, $marks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $html = '';
        $run = [];
        $pos = 0;
        $i = 0;
        while ($i < count($marks)) {
            $mark = $marks[$i];
            $start = $mark[0][1];
            $end = $start + strlen($mark[0][0]);
            // Gruppi del marcatore: 1 tipo, 2 argomento, 3 classi. La chiusura del passo non ha gruppi: il tipo è vuoto.
            $type = $mark[1][0] ?? '';
            $arg = $mark[2][0] ?? '';
            $classes = trim($mark[3][0] ?? '');
            $text = substr($template, $pos, $start - $pos);
            if ($text !== '' || $type !== 'ff') {
                $html .= self::fields($run, $config->node, $config->labels, $fill);
                $run = [];
            }
            $html .= $text;
            $pos = $end;

            if ($type === 'ff') {
                foreach ($config->fields as $field) {
                    // Un campo sconosciuto, di contesto o con condizione sulla pagina falsa non si stampa.
                    if ($field['name'] === $arg && $field['type'] !== 'context' && !self::omitted($field, $contextId)) {
                        $run[] = $field + ['pieceClass' => $classes];
                        break;
                    }
                }
            } elseif ($type === 'fs') {
                // Chiusura del passo alla stessa profondità; senza chiusura il passo arriva in fondo.
                $depth = 0;
                $close = null;
                for ($j = $i + 1; $j < count($marks); $j++) {
                    $next = $marks[$j][1][0] ?? '';
                    if ($next === 'fs') {
                        $depth++;
                    } elseif ($next === '') {
                        if ($depth === 0) {
                            $close = $j;
                            break;
                        }
                        $depth--;
                    }
                }
                $innerEnd = $close === null ? strlen($template) : $marks[$close][0][1];
                $inner = substr($template, $end, $innerEnd - $end);
                $index = (int) $arg;
                $step = $config->steps[$index] ?? null;
                $html .= self::step(
                    $index,
                    $step === null ? null : $step['title'],
                    is_string($step['description'] ?? null) ? $step['description'] : '',
                    false,
                    self::layoutRun($inner, $config, $contextId, $fill, $actions),
                    is_string($step['backLabel'] ?? null) ? $step['backLabel'] : '',
                    $classes,
                );
                $pos = $close === null ? strlen($template) : $marks[$close][0][1] + strlen($marks[$close][0][0]);
                $i = $close ?? count($marks) - 1;
            } elseif ($type === 'fa') {
                $html .= $classes === ''
                    ? $actions
                    : str_replace('class="nc-native-form__nav"', 'class="nc-native-form__nav ' . esc_attr($classes) . '"', $actions);
            }
            $i++;
        }
        $html .= self::fields($run, $config->node, $config->labels, $fill);

        return $html . substr($template, $pos);
    }

    /**
     * Condizione sui dati della pagina (post: o expr senza form e var) con esito falso: il campo non si stampa.
     * @param array<string,mixed> $field
     */
    private static function omitted(array $field, int $contextId): bool
    {
        $when = FormExpr::normalize($field['when'] ?? null);

        return $when !== null && FormExpr::onPage($when) && !FormExpr::test($when, [], $contextId, []);
    }

    /**
     * Lista dei passaggi sopra il modulo (settings.progress): lo script segna il corrente e i completati.
     * Il codice (progressCode) va dopo il passo della verifica, o dopo l'ultimo con il codice all'invio;
     * il completato (progressDone) va in fondo. Ogni voce dice il suo tipo in data-progress.
     */
    private static function progress(FormConfig $config, int $count): string
    {
        if (!$config->progress || $count < 2) {
            return '';
        }
        $labels = $config->labels;
        // Indice del passo dopo il quale si mostra la voce del codice: -1 senza OTP.
        $codeAfter = $config->otp() === null ? -1 : ($config->otpStep() ?? $count - 1);
        $items = '';
        foreach (array_slice($config->steps, 0, $count) as $i => $step) {
            $current = $i === 0 ? ' aria-current="step"' : '';
            $items .= self::progressItem('step', (string) ($step['title'] ?? ''), $current);
            if ($i === $codeAfter && ($labels['progressCode'] ?? '') !== '') {
                $items .= self::progressItem('code', $labels['progressCode'], '');
            }
        }
        if (($labels['progressDone'] ?? '') !== '') {
            $items .= self::progressItem('done', $labels['progressDone'], '');
        }

        return '<ol class="nc-native-form__progress">' . $items . '</ol>';
    }

    /**
     * Contatore «Passo {current} di {total}»: solo con più passi e un testo; lo script lo aggiorna a ogni fase.
     * total sono le voci della barra quando c'è (codice e fine compresi), altrimenti i passaggi.
     */
    private static function counter(string $template, int $count, int $total): string
    {
        if ($template === '' || $count < 2) {
            return '';
        }

        return '<p class="nc-native-form__counter" data-template="' . esc_attr($template) . '" aria-live="polite">'
            . esc_html(FormConfig::fill($template, ['current' => 1, 'total' => $total])) . '</p>';
    }

    /** Voci della barra dei passaggi, come in progress(); i passaggi se la barra non c'è. */
    private static function progressTotal(FormConfig $config, int $count): int
    {
        if (!$config->progress || $count < 2) {
            return $count;
        }
        $hasCode = $config->otp() !== null && ($config->labels['progressCode'] ?? '') !== '';
        $hasDone = ($config->labels['progressDone'] ?? '') !== '';

        return $count + ($hasCode ? 1 : 0) + ($hasDone ? 1 : 0);
    }

    private static function progressItem(string $kind, string $title, string $current): string
    {
        return '<li class="nc-native-form__progress-item" data-progress="' . $kind . '"' . $current . '>'
            . esc_html($title) . '</li>';
    }

    /**
     * Etichetta di un pulsante in uno span, con l'icona prima o dopo (buttonIconPosition). Senza icona solo lo span.
     * Con $only e un'icona, l'etichetta resta per il lettore di schermo (screen-reader-text).
     */
    private static function buttonContent(string $kind, string $label, string $svg, bool $iconEnd, bool $only = false): string
    {
        $labelClass = $only && $svg !== '' ? 'nc-native-form__button-label screen-reader-text' : 'nc-native-form__button-label';
        $text = '<span class="' . $labelClass . '">' . esc_html($label) . '</span>';
        if ($svg === '') {
            return $text;
        }
        $icon = '<span class="nc-native-form__button-icon nc-native-form__' . $kind . '-icon" aria-hidden="true">' . $svg . '</span>';

        return $iconEnd ? $text . $icon : $icon . $text;
    }

    /** $classes: classi del marcatore di passo (FormPieces), in coda a nc-native-form__step. */
    private static function step(int $index, ?string $title, string $text, bool $hidden, string $fields, string $back = '', string $classes = ''): string
    {
        $legend = $title === null ? '' : '<legend>' . esc_html($title) . '</legend>';
        $description = $text === '' ? '' : '<p class="nc-native-form__step-text">' . esc_html($text) . '</p>';
        $backAttr = $back === '' ? '' : ' data-back-label="' . esc_attr($back) . '"';
        $extra = $classes === '' ? '' : ' ' . esc_attr($classes);

        return '<fieldset class="nc-native-form__step' . $extra . '" data-step="' . $index . '"' . $backAttr . ($hidden ? ' hidden' : '') . '>'
            . $legend . $description . $fields . '</fieldset>';
    }

    /**
     * Campi di un passo. Campi consecutivi con lo stesso group stanno in un fieldset con legend = group;
     * senza group nessun fieldset.
     * @param list<array<string,mixed>> $fields
     * @param array<string,string> $labels
     * @param array{values: array<string,string|list<string>>, errors: array<string,string>} $fill
     */
    private static function fields(array $fields, string $node, array $labels, array $fill): string
    {
        $html = '';
        $open = '';
        $inner = '';
        // groupAnchor: id del fieldset dato dal primo campo del gruppo che lo ha.
        $anchor = '';
        // Posizione del gruppo nel passo, da 1: data-group del fieldset quando il gruppo non ha ancora un anchor.
        $position = 0;
        foreach ($fields as $field) {
            if ($field['group'] !== $open) {
                $html .= $open === '' ? $inner : self::fieldGroup($open, $inner, $anchor, $position);
                $inner = '';
                $open = $field['group'];
                $anchor = '';
                if ($open !== '') {
                    $position++;
                }
            }
            if ($anchor === '' && is_string($field['groupAnchor'] ?? null)) {
                $anchor = $field['groupAnchor'];
            }
            $inner .= self::field($field, $node, $labels, $fill);
        }

        return $html . ($open === '' ? $inner : self::fieldGroup($open, $inner, $anchor, $position));
    }

    /**
     * data-group: l'anchor se c'è, altrimenti la posizione del gruppo nel passo (da 1). Serve alla part group:*.
     */
    private static function fieldGroup(string $group, string $fields, string $anchor, int $position): string
    {
        $id = $anchor !== '' ? ' id="' . esc_attr($anchor) . '"' : '';
        $key = $anchor !== '' ? $anchor : (string) $position;

        return '<fieldset class="nc-native-form__group"' . $id . ' data-group="' . esc_attr($key) . '"><legend>' . esc_html($group) . '</legend>' . $fields . '</fieldset>';
    }

    /**
     * @param array<string,mixed> $field
     * @param array<string,string> $labels
     * @param array{values: array<string,string|list<string>>, errors: array<string,string>} $fill
     */
    private static function field(array $field, string $node, array $labels, array $fill): string
    {
        $name = $field['name'];
        $type = $field['type'];
        // Classi del marcatore di campo (FormPieces) sull'elemento esterno: vuote senza modello di layout.
        $piece = is_string($field['pieceClass'] ?? null) ? $field['pieceClass'] : '';
        $extra = $piece === '' ? '' : ' ' . esc_attr($piece);
        if ($type === 'context') {
            return '';
        }
        if ($type === 'hidden') {
            return '<div class="nc-native-form__field' . $extra . '" data-field="' . esc_attr($name) . '"' . self::whenAttr($field) . '>'
                . '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr(self::valueOf($fill, $name) ?: (string) $field['value']) . '">'
                . '</div>';
        }
        // Testo solo da mostrare: niente controllo né valore inviato. Il modello {var:x} lo sostituisce lo script.
        if ($type === 'note') {
            // Larghezza e riquadro come gli altri campi.
            $noteClass = ($field['width'] === 'half' ? ' nc-native-form__field--half' : '') . ($field['boxed'] ? ' nc-native-form__field--boxed' : '');

            return '<div class="nc-native-form__field nc-native-form__note' . $noteClass . $extra . '" data-field="' . esc_attr($name) . '"' . self::whenAttr($field) . '>'
                . '<p class="nc-native-form__note-text" data-nc-template="' . esc_attr($field['label']) . '">'
                . esc_html($field['label']) . '</p>'
                . '</div>';
        }

        // optionsFrom: le scelte statiche, poi quelle dai post.
        if (isset($field['optionsFrom'])) {
            $field['options'] = [...$field['options'], ...OptionsSource::resolve($field['optionsFrom'])];
        }
        $id = 'nc-' . $node . '-' . $name;
        $errorId = $id . '-error';
        $message = self::errorText($fill, $name);
        $help = '';
        $describedBy = $errorId;
        if ($field['help'] !== '') {
            $helpId = $id . '-help';
            $help = '<p class="nc-native-form__help" id="' . esc_attr($helpId) . '">' . wp_kses($field['help'], self::HELP_TAGS) . '</p>';
            $describedBy = $helpId . ' ' . $errorId;
        }
        $error = '<p class="nc-native-form__error" id="' . esc_attr($errorId) . '"'
            . ($message === '' ? ' hidden></p>' : '>' . esc_html($message) . '</p>');
        $attrs = ' id="' . esc_attr($id) . '" name="' . esc_attr($name) . '"'
            . ' aria-describedby="' . esc_attr($describedBy) . '"'
            . ($field['required'] ? ' required' : '')
            . ($message === '' ? '' : ' aria-invalid="true"');
        // Il consenso può contenere un link alla privacy: il resto dell'etichetta è testo.
        $text = $type === 'consent' ? wp_kses($field['label'], self::CONSENT_TAGS) : esc_html($field['label']);
        $label = '<label for="' . esc_attr($id) . '">' . $text . self::mark($field, $labels) . '</label>';
        $placeholder = $field['placeholder'] !== '' ? ' placeholder="' . esc_attr($field['placeholder']) . '"' : '';
        $value = self::valueOf($fill, $name);
        $valueAttr = $value === '' ? '' : ' value="' . esc_attr($value) . '"';
        $chosen = self::chosen($fill, $name);

        $control = match ($type) {
            'text', 'email', 'tel', 'url' => $label . self::control($field, '<input type="' . $type . '"' . $attrs
                . ' maxlength="' . $field['maxLength'] . '"' . $placeholder . $valueAttr . '>'),
            'textarea' => $label . '<textarea' . $attrs . ' maxlength="' . $field['maxLength'] . '"'
                . $placeholder . '>' . esc_textarea($value) . '</textarea>',
            'number' => $label . self::control($field, '<input type="number"' . $attrs . self::range($field)
                . ' step="' . esc_attr(self::numberStep($field['decimals'])) . '"' . $placeholder . $valueAttr . '>'),
            'date' => $label . self::control($field, '<input type="date"' . $attrs . self::range($field) . $valueAttr . '>'),
            'select' => $label . self::control($field, '<span class="nc-native-form__select"><select' . $attrs . '><option value="">' . esc_html($field['placeholder']) . '</option>'
                . self::options($field['options'], $chosen) . '</select></span>'),
            // La password non stampa mai il valore; l'autocomplete segue la regola di scelta della password.
            'password' => $label . self::control($field, '<input type="password"' . $attrs . ' maxlength="' . $field['maxLength'] . '"'
                . $placeholder . ' autocomplete="' . ($field['minLength'] > 0 || $field['match'] !== '' ? 'new-password' : 'current-password') . '">'),
            // File: nessun valore stampato; accept e limiti servono allo script, il server li ricontrolla.
            'file' => $label . '<input type="file"'
                . ($field['multiple'] ? str_replace(' name="' . esc_attr($name) . '"', ' name="' . esc_attr($name) . '[]"', $attrs) . ' multiple' : $attrs)
                . ' accept="' . esc_attr(implode(',', array_map(static fn (string $ext): string => '.' . $ext, $field['accept']))) . '"'
                . ' data-max-size="' . FormFiles::maxBytes($field) . '"'
                . ' data-max-files="' . ($field['multiple'] ? $field['maxFiles'] : 1) . '">',
            'radio', 'checkboxes' => self::group($field, $node, $describedBy, $labels, $fill),
            'checkbox', 'consent' => '<div class="nc-native-form__check"><input type="checkbox"' . $attrs
                . ' value="1"' . (in_array('1', $chosen, true) ? ' checked' : '') . '>' . $label . '</div>',
            default => '',
        };

        $width = $field['width'] === 'half' ? ' nc-native-form__field--half' : '';
        $boxed = $field['boxed'] ? ' nc-native-form__field--boxed' : '';
        // Il campo parte da value: i dati ricevuti dopo la verifica del codice lo sostituiscono, se nessuno lo ha cambiato.
        $initial = FormConfig::initial($field);
        $initialAttr = $initial !== '' && $chosen === [$initial] ? ' data-nc-initial' : '';

        return '<div class="nc-native-form__field' . $width . $boxed . $extra . '" data-field="' . esc_attr($name) . '"' . $initialAttr . self::whenAttr($field) . '>'
            . $control . $help . $error . '</div>';
    }

    /**
     * Icona prima del controllo (settings icon del campo): dentro un involucro, con l'icona assoluta a sinistra.
     * Senza SVG (nome sconosciuto) il controllo esce com'è.
     * @param array<string,mixed> $field
     */
    private static function control(array $field, string $html): string
    {
        $svg = $field['icon'] !== '' ? IconRenderer::svg($field['icon']) : '';
        if ($svg === '') {
            return $html;
        }

        return '<span class="nc-native-form__control-wrap"><span class="nc-native-form__prefix" aria-hidden="true">'
            . $svg . '</span>' . $html . '</span>';
    }

    /**
     * Condizione su un altro campo: il JSON va in data-nc-when e view.js mostra o nasconde il campo.
     * Forma vecchia: la condizione com'è; forma expr: {ast, max}. Le condizioni sui dati della pagina le valuta il server e non si stampano.
     * @param array<string,mixed> $field
     */
    private static function whenAttr(array $field): string
    {
        $when = FormExpr::normalize($field['when'] ?? null);
        $data = $when === null ? null : FormExpr::attribute($when);
        if ($data === null) {
            return '';
        }

        return ' data-nc-when="' . esc_attr((string) wp_json_encode($data)) . '"';
    }

    /**
     * Marchio dopo l'etichetta: obbligatorio o facoltativo, dalle etichette. Vuoto se la marca non è impostata,
     * per i tipi hidden, note e context, e per checkbox e consent che non sono obbligatori.
     * @param array<string,mixed> $field
     * @param array<string,string> $labels
     */
    private static function mark(array $field, array $labels): string
    {
        if (in_array($field['type'], ['hidden', 'context', 'note'], true)) {
            return '';
        }
        if ($field['required']) {
            $mark = $labels['requiredMark'] ?? '';

            return $mark === '' ? '' : '<span class="nc-native-form__mark" aria-hidden="true">' . esc_html($mark) . '</span>';
        }
        if (in_array($field['type'], ['checkbox', 'consent'], true)) {
            return '';
        }
        $mark = $labels['optionalMark'] ?? '';

        return $mark === '' ? '' : '<span class="nc-native-form__optional">' . esc_html($mark) . '</span>';
    }

    /**
     * Gruppo di scelte in fieldset con legend. Il nome dei checkboxes è una lista (name[]).
     * Con display segmented le scelte sono pulsanti affiancati (classe modificatrice sul fieldset).
     * @param array<string,mixed> $field
     * @param array<string,string> $labels
     * @param array{values: array<string,string|list<string>>, errors: array<string,string>} $fill
     */
    private static function group(array $field, string $node, string $describedBy, array $labels, array $fill): string
    {
        $isRadio = $field['type'] === 'radio';
        $name = $field['name'] . ($isRadio ? '' : '[]');
        $base = 'nc-' . $node . '-' . $field['name'];
        $invalid = self::errorText($fill, (string) $field['name']) === '' ? '' : ' aria-invalid="true"';
        $chosen = self::chosen($fill, (string) $field['name']);
        $segmented = $field['display'] === 'segmented' ? ' nc-native-form__choice--segmented' : '';
        $html = '<fieldset class="nc-native-form__choice' . $segmented . '" aria-describedby="' . esc_attr($describedBy) . '"' . $invalid . '>'
            . '<legend>' . esc_html($field['label']) . self::mark($field, $labels) . '</legend>';
        foreach ($field['options'] as $i => $option) {
            $html .= '<label><input type="' . ($isRadio ? 'radio' : 'checkbox') . '"'
                . ' id="' . esc_attr($base . '-' . $i) . '"'
                . ' name="' . esc_attr($name) . '"'
                . ' value="' . esc_attr($option['value']) . '"'
                . ($isRadio && $field['required'] ? ' required' : '')
                . (in_array($option['value'], $chosen, true) ? ' checked' : '')
                . '> ' . esc_html($option['label']) . '</label>';
        }

        return $html . '</fieldset>';
    }

    /**
     * @param list<array{value:string,label:string}> $options
     * @param list<string> $chosen valori selezionati da riportare
     */
    private static function options(array $options, array $chosen): string
    {
        $html = '';
        foreach ($options as $option) {
            $html .= '<option value="' . esc_attr($option['value']) . '"'
                . (in_array($option['value'], $chosen, true) ? ' selected' : '') . '>' . esc_html($option['label']) . '</option>';
        }

        return $html;
    }

    /**
     * Messaggio di errore del campo dal ritorno senza JS; '' se non c'è.
     * @param array{values: array<string,string|list<string>>, errors: array<string,string>} $fill
     */
    private static function errorText(array $fill, string $name): string
    {
        $message = $fill['errors'][$name] ?? '';

        return is_string($message) ? $message : '';
    }

    /**
     * Valore testuale del campo dal ritorno senza JS; '' se non c'è o è una lista.
     * @param array{values: array<string,string|list<string>>, errors: array<string,string>} $fill
     */
    private static function valueOf(array $fill, string $name): string
    {
        $value = $fill['values'][$name] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * Valori scelti del campo dal ritorno senza JS: lista per checkboxes, valore singolo per radio e select.
     * @param array{values: array<string,string|list<string>>, errors: array<string,string>} $fill
     * @return list<string>
     */
    private static function chosen(array $fill, string $name): array
    {
        $value = $fill['values'][$name] ?? [];

        return is_array($value) ? $value : ($value === '' ? [] : [$value]);
    }

    /** @param array<string,mixed> $field */
    private static function range(array $field): string
    {
        return ($field['min'] !== '' ? ' min="' . esc_attr($field['min']) . '"' : '')
            . ($field['max'] !== '' ? ' max="' . esc_attr($field['max']) . '"' : '');
    }

    /** Passo del campo number: 1 con zero decimali, altrimenti 10^-decimals. */
    private static function numberStep(int $decimals): string
    {
        $decimals = min($decimals, self::MAX_DECIMALS);

        return $decimals <= 0 ? '1' : '0.' . str_repeat('0', $decimals - 1) . '1';
    }

    /**
     * Blocco del codice OTP: nascosto se non è lo stato otp, disabilitato per non inviare un codice vuoto.
     * Con resendAfter c'è il pulsante per inviare di nuovo il codice: nascosto, lo script lo mostra allo scadere dell'attesa.
     * @param array<string,string> $labels code, resend, resendWait
     */
    private static function otp(string $node, array $labels, bool $visible, string $ticket, int $resendAfter): string
    {
        $id = 'nc-' . $node . '-_nc_code';
        $resend = $resendAfter > 0
            ? '<button type="button" class="nc-native-form__resend" data-action="resend" data-after="' . $resendAfter . '"'
                . ' data-wait-label="' . esc_attr($labels['resendWait']) . '" hidden>' . esc_html($labels['resend']) . '</button>'
            : '';

        return '<div class="nc-native-form__otp"' . ($visible ? '' : ' hidden') . '>'
            . '<label for="' . esc_attr($id) . '">' . esc_html($labels['code']) . '</label>'
            . '<input type="text" name="_nc_code" id="' . esc_attr($id) . '"'
            . ' inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" required'
            . ($visible ? '' : ' disabled') . '>'
            . '<input type="hidden" name="_nc_ticket" value="' . esc_attr($ticket) . '">'
            . $resend
            . '</div>';
    }

    /** URL della pagina corrente senza i parametri di esito, per l'invio senza script. */
    private static function backUrl(): string
    {
        $uri = sanitize_text_field(wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '/')));

        // REQUEST_URI contiene già la sottocartella del sito: dall'URL di casa servono solo schema, host e porta.
        $home = wp_parse_url(home_url('/'));
        $origin = ($home['scheme'] ?? 'http') . '://' . ($home['host'] ?? '') . (isset($home['port']) ? ':' . $home['port'] : '');

        return esc_url_raw(remove_query_arg(['nc_form', 'nc_status', 'nc_ticket', 'nc_back'], $origin . '/' . ltrim($uri, '/')));
    }

    /** Un SVG usato come file (data URI della maschera) va mostrato solo con il namespace: in linea il browser lo deduce. */
    private static function standaloneSvg(string $svg): string
    {
        if (preg_match('/^<svg\b[^>]*\sxmlns=/', $svg) === 1) {
            return $svg;
        }

        return (string) preg_replace('/^<svg\b/', '<svg xmlns="http://www.w3.org/2000/svg"', $svg, 1);
    }
}
