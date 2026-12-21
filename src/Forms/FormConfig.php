<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

use Nucleo\Messages\BlockMessages;
use Nucleo\Messages\MessageTemplate;

/**
 * Configurazione di un nc/native-form (docs/15-dati-dinamici.md, livello 3), normalizzata.
 * Campo: {name, type, label, required, help, step, maxLength, min, max, decimals, placeholder, options, value, from, width, group},
 * per i file anche {accept, maxSize, multiple}.
 * Azione: {type, ...configurazione dell'azione}.
 */
final class FormConfig
{
    /** Tetti del codice di settings.resendAfter e settings.otpDailyLimit (policy otp.resendAfter, otp.dailyLimit). */
    private const RESEND_CEILING = 3600;
    private const OTP_DAILY_CEILING = 50;
    private const NAME_RE = '/^[a-z][a-z0-9_]{0,31}$/D';
    /** Ancora per i link interni (settings.anchor e groupAnchor): come nel contenitore. */
    private const ANCHOR_RE = '/^[a-z][a-z0-9-]{0,63}$/D';
    /** Nome di un'icona nc/icon (settings.submitIcon, errorIcon, selectIcon). */
    private const ICON_RE = '/^[a-z0-9-]{1,40}$/D';
    /** Modalità delle spunte: native (default) o custom (stile del modulo). */
    public const CHECKS = ['native', 'custom'];
    /** Quando si valida un campo: all'invio (submit) o all'uscita dal campo (blur). */
    public const VALIDATE_ON = ['submit', 'blur'];
    private const MAX_FIELDS = 40;
    private const TYPES = [
        'text', 'email', 'tel', 'url', 'textarea', 'number', 'date',
        'select', 'radio', 'checkboxes', 'checkbox', 'consent', 'hidden', 'context', 'password', 'note', 'file',
    ];
    /** Tipi con icona (campo icon). */
    private const ICON_TYPES = ['text', 'email', 'tel', 'url', 'number', 'date', 'password', 'select'];
    /** Chi può inviare il modulo: '' tutti, 'loggedIn' solo gli utenti collegati. */
    public const AUDIENCES = ['', 'loggedIn'];
    /** Tipi visibili che accettano prefill (user.<campo>). */
    /** prefill da un parametro dell'URL: param.<nome>. */
    public const PARAM_PREFILL_RE = '/^param\.[A-Za-z0-9_-]{1,64}$/';

    private const PREFILL_TYPES = ['text', 'email', 'tel', 'url', 'textarea', 'number', 'date', 'select', 'radio', 'checkbox'];
    /** Tipi visibili che partono da value. Non il consenso: lo dà solo chi compila. */
    public const INITIAL_TYPES = [...self::PREFILL_TYPES, 'checkboxes'];
    /** Valori di value che spuntano una casella singola. */
    private const CHECKED = ['1', 'true', 'yes', 'on'];
    private const CONTEXT_FROM = ['post.id', 'post.title', 'post.url'];
    private const ACTION_TYPES = ['otp', 'save', 'email', 'webhook', 'create-post', 'component', ...UserActions::TYPES];
    private const NUMBERINGS = ['none', 'letters', 'numbers', 'letters-box', 'numbers-box', 'marker'];
    /** Posizione dell'icona dei pulsanti: prima (start) o dopo (end) l'etichetta. */
    private const BUTTON_ICON_POSITIONS = ['start', 'end'];
    /** Stile delle legend dei gruppi e dei passaggi: bordo (border) o a capo come blocco (block). */
    private const LEGEND_LAYOUTS = ['border', 'block'];
    /** settings.focusRing: anello di focus sul campo (oggi), sul contenitore .nc-native-form__field, sull'intero modulo o affidato allo stile del sito. */
    private const FOCUS_RINGS = ['field', 'control', 'block', 'none'];
    /** Disposizione del modulo: a colonna (stack) o campi e pulsanti su una riga (inline). */
    private const LAYOUTS = ['stack', 'inline'];
    /** Chiave in content => chiave in labels. */
    private const LABEL_KEYS = [
        'submitLabel' => 'submit',
        'successMessage' => 'success',
        'errorMessage' => 'error',
        'codeLabel' => 'code',
        'nextLabel' => 'next',
        'backLabel' => 'back',
        'sentMessage' => 'sent',
        'sendCodeLabel' => 'sendCode',
        'verifyLabel' => 'verify',
        'otpFailedMessage' => 'otpFailed',
        'expiredMessage' => 'expired',
        'requiredMark' => 'requiredMark',
        'optionalMark' => 'optionalMark',
        'captchaMessage' => 'captcha',
        'successTitle' => 'successTitle',
        'errorTitle' => 'errorTitle',
        'resendLabel' => 'resend',
        'resendWaitLabel' => 'resendWait',
        'progressCodeLabel' => 'progressCode',
        'progressDoneLabel' => 'progressDone',
        'stepCounterLabel' => 'stepCounter',
        'codeBackLabel' => 'codeBack',
        'otpWrongMessage' => 'otpWrong',
        'otpLimitMessage' => 'otpLimit',
        'rateLimitMessage' => 'rateLimit',
        'loginFailedMessage' => 'loginFailed',
        'inactiveMessage' => 'inactive',
        'activationMailSubject' => 'activationMailSubject',
        'activationMailBody' => 'activationMailBody',
        'approvedMailSubject' => 'approvedMailSubject',
        'approvedMailBody' => 'approvedMailBody',
        'existingMailSubject' => 'existingMailSubject',
        'existingMailBody' => 'existingMailBody',
        'resetMailSubject' => 'resetMailSubject',
        'resetMailBody' => 'resetMailBody',
        'resetInvalidMessage' => 'resetInvalid',
        'pendingMessage' => 'pending',
        'loginBlockedMessage' => 'loginBlocked',
        'deniedMessage' => 'denied',
        'registerClosedMessage' => 'registerClosed',
    ];

    /**
     * @param list<array<string,mixed>> $fields
     * @param list<array{title:string,description?:string}> $steps
     * @param list<array<string,mixed>> $actions
     * @param array<string,string> $labels submit, success, error, code, next, back, sent, sendCode, verify, otpFailed, expired (risolte, con default), requiredMark e optionalMark se impostate
     * @param string $redirect settings.redirect: home, page:<slug>, URL; '' se assente
     * @param string $groupNumbering settings.groupNumbering: none, letters, numbers, letters-box, numbers-box
     * @param bool $captcha settings.captcha: false toglie il captcha del sito da questo modulo
     * @param string $anchor settings.anchor: id del modulo per i link interni; '' se assente o non valido
     * @param string $submitIcon settings.submitIcon: nome di un'icona prima dell'etichetta di invio; '' se assente
     * @param string $errorIcon settings.errorIcon: nome di un'icona per i messaggi di errore; '' se assente
     * @param string $selectIcon settings.selectIcon: nome di un'icona per la freccia dei select; '' se assente
     * @param string $checks settings.checks: native o custom
     * @param int $resendAfter settings.resendAfter: secondi prima di un nuovo invio del codice, 0..600
     * @param string $validateOn settings.validateOn: submit o blur
     * @param int $otpDailyLimit settings.otpDailyLimit: codici al giorno per indirizzo su questo modulo, 0 nessun tetto
     * @param string $nextIcon settings.nextIcon: nome di un'icona nel pulsante Avanti; '' se assente
     * @param string $backIcon settings.backIcon: nome di un'icona nel pulsante Indietro; '' se assente
     * @param string $buttonIconPosition settings.buttonIconPosition: start o end
     * @param string $legendLayout settings.legendLayout: border o block
     * @param string $layout settings.layout: stack o inline
     * @param string $submitIconPosition posizione dell'icona di invio (slot, settings.icons.submit): start o end
     * @param string $nextIconPosition posizione dell'icona di Avanti (slot, settings.icons.next): start o end
     * @param string $backIconPosition posizione dell'icona di Indietro (slot, settings.icons.back): start o end
     * @param bool $submitIconOnly icona di invio sola: l'etichetta resta per il lettore di schermo
     * @param bool $nextIconOnly icona di Avanti sola: l'etichetta resta per il lettore di schermo
     * @param bool $backIconOnly icona di Indietro sola: l'etichetta resta per il lettore di schermo
     * @param string $focusRing settings.focusRing: field, control, block o none
     */
    public function __construct(
        public readonly string $node,
        public readonly array $fields,
        public readonly array $steps,
        public readonly array $actions,
        public readonly array $labels,
        public readonly string $redirect = '',
        public readonly string $groupNumbering = 'none',
        public readonly bool $captcha = true,
        public readonly bool $progress = false,
        public readonly string $audience = '',
        public readonly string $anchor = '',
        public readonly string $submitIcon = '',
        public readonly string $errorIcon = '',
        public readonly string $selectIcon = '',
        public readonly string $checks = 'native',
        public readonly int $resendAfter = 0,
        public readonly string $validateOn = 'submit',
        public readonly int $otpDailyLimit = 0,
        public readonly string $nextIcon = '',
        public readonly string $backIcon = '',
        public readonly string $buttonIconPosition = 'start',
        public readonly string $legendLayout = 'border',
        public readonly string $layout = 'stack',
        public readonly string $submitIconPosition = 'start',
        public readonly string $nextIconPosition = 'start',
        public readonly string $backIconPosition = 'start',
        public readonly bool $submitIconOnly = false,
        public readonly bool $nextIconOnly = false,
        public readonly bool $backIconOnly = false,
        public readonly string $focusRing = 'field',
    ) {
    }

    /**
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $content
     */
    public static function fromNode(string $node, array $settings, array $content): self
    {
        $icons = self::slotIcons($settings);

        return new self(
            $node,
            self::normalizeFields($settings['fields'] ?? null),
            self::normalizeSteps($settings['steps'] ?? null),
            self::normalizeActions($settings['actions'] ?? null),
            self::withMessages(self::labelsFrom($content, true), $content),
            self::str($settings['redirect'] ?? null),
            self::numbering($settings['groupNumbering'] ?? null),
            ($settings['captcha'] ?? true) !== false,
            ($settings['progress'] ?? false) === true,
            self::audience($settings['audience'] ?? null),
            self::anchor($settings['anchor'] ?? null),
            $icons['submit']['name'],
            $icons['error']['name'],
            $icons['select']['name'],
            self::checks($settings['checks'] ?? null),
            self::resendAfter($settings['resendAfter'] ?? null),
            self::validateOn($settings['validateOn'] ?? null),
            self::otpDailyLimit($settings['otpDailyLimit'] ?? null),
            $icons['next']['name'],
            $icons['back']['name'],
            self::choice($settings['buttonIconPosition'] ?? null, self::BUTTON_ICON_POSITIONS, 'start'),
            self::choice($settings['legendLayout'] ?? null, self::LEGEND_LAYOUTS, 'border'),
            self::choice($settings['layout'] ?? null, self::LAYOUTS, 'stack'),
            $icons['submit']['position'],
            $icons['next']['position'],
            $icons['back']['position'],
            $icons['submit']['only'],
            $icons['next']['only'],
            $icons['back']['only'],
            self::choice($settings['focusRing'] ?? null, self::FOCUS_RINGS, 'field'),
        );
    }

    /**
     * Icone dei pulsanti (submit, next, back) e degli elementi error e select, risolte dallo slot del blocco (@slot).
     * Il nome passa da iconName; la posizione dei pulsanti parte da buttonIconPosition (preset dello slot).
     * @param array<string,mixed> $settings
     * @return array<string,array{name:string,position:string,only:bool}>
     */
    private static function slotIcons(array $settings): array
    {
        $icons = [];
        foreach (['submit', 'next', 'back', 'error', 'select'] as $role) {
            $icon = \Nucleo\Blocks\IconSlot::resolve('nc/native-form', $settings, $role);
            $icons[$role] = ['name' => self::iconName($icon['name']), 'position' => $icon['position'], 'only' => $icon['only']];
        }

        return $icons;
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): ?self
    {
        $node = $data['node'] ?? null;
        $fields = $data['fields'] ?? null;
        if (!is_string($node) || !is_array($fields) || !array_is_list($fields)) {
            return null;
        }
        $labels = $data['labels'] ?? null;
        $buttonPosition = self::choice($data['buttonIconPosition'] ?? null, self::BUTTON_ICON_POSITIONS, 'start');

        return new self(
            $node,
            self::normalizeFields($fields),
            self::normalizeSteps($data['steps'] ?? null),
            self::normalizeActions($data['actions'] ?? null),
            self::labelsFrom(is_array($labels) ? $labels : [], false),
            self::str($data['redirect'] ?? null),
            self::numbering($data['groupNumbering'] ?? null),
            ($data['captcha'] ?? true) !== false,
            ($data['progress'] ?? false) === true,
            self::audience($data['audience'] ?? null),
            self::anchor($data['anchor'] ?? null),
            self::iconName($data['submitIcon'] ?? null),
            self::iconName($data['errorIcon'] ?? null),
            self::iconName($data['selectIcon'] ?? null),
            self::checks($data['checks'] ?? null),
            self::resendAfter($data['resendAfter'] ?? null, true),
            self::validateOn($data['validateOn'] ?? null),
            self::otpDailyLimit($data['otpDailyLimit'] ?? null),
            self::iconName($data['nextIcon'] ?? null),
            self::iconName($data['backIcon'] ?? null),
            $buttonPosition,
            self::choice($data['legendLayout'] ?? null, self::LEGEND_LAYOUTS, 'border'),
            self::choice($data['layout'] ?? null, self::LAYOUTS, 'stack'),
            self::choice($data['submitIconPosition'] ?? null, self::BUTTON_ICON_POSITIONS, $buttonPosition),
            self::choice($data['nextIconPosition'] ?? null, self::BUTTON_ICON_POSITIONS, $buttonPosition),
            self::choice($data['backIconPosition'] ?? null, self::BUTTON_ICON_POSITIONS, $buttonPosition),
            ($data['submitIconOnly'] ?? false) === true,
            ($data['nextIconOnly'] ?? false) === true,
            ($data['backIconOnly'] ?? false) === true,
            self::choice($data['focusRing'] ?? null, self::FOCUS_RINGS, 'field'),
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $data = [
            'node' => $this->node,
            'fields' => $this->fields,
            'steps' => $this->steps,
            'actions' => $this->actions,
            'labels' => $this->labels,
        ];
        if ($this->redirect !== '') {
            $data['redirect'] = $this->redirect;
        }
        if ($this->audience !== '') {
            $data['audience'] = $this->audience;
        }
        if ($this->groupNumbering !== 'none') {
            $data['groupNumbering'] = $this->groupNumbering;
        }
        if (!$this->captcha) {
            $data['captcha'] = false;
        }
        if ($this->progress) {
            $data['progress'] = true;
        }
        if ($this->anchor !== '') {
            $data['anchor'] = $this->anchor;
        }
        if ($this->submitIcon !== '') {
            $data['submitIcon'] = $this->submitIcon;
        }
        if ($this->errorIcon !== '') {
            $data['errorIcon'] = $this->errorIcon;
        }
        if ($this->selectIcon !== '') {
            $data['selectIcon'] = $this->selectIcon;
        }
        if ($this->checks !== 'native') {
            $data['checks'] = $this->checks;
        }
        if ($this->resendAfter > 0) {
            $data['resendAfter'] = $this->resendAfter;
        }
        if ($this->validateOn !== 'submit') {
            $data['validateOn'] = $this->validateOn;
        }
        if ($this->otpDailyLimit > 0) {
            $data['otpDailyLimit'] = $this->otpDailyLimit;
        }
        if ($this->nextIcon !== '') {
            $data['nextIcon'] = $this->nextIcon;
        }
        if ($this->backIcon !== '') {
            $data['backIcon'] = $this->backIcon;
        }
        if ($this->buttonIconPosition !== 'start') {
            $data['buttonIconPosition'] = $this->buttonIconPosition;
        }
        if ($this->legendLayout !== 'border') {
            $data['legendLayout'] = $this->legendLayout;
        }
        if ($this->layout !== 'stack') {
            $data['layout'] = $this->layout;
        }
        if ($this->focusRing !== 'field') {
            $data['focusRing'] = $this->focusRing;
        }
        // Posizione e solo icona per pulsante: scritte solo se diverse da quelle che dà buttonIconPosition.
        foreach (['submit', 'next', 'back'] as $role) {
            $position = $this->{$role . 'IconPosition'};
            if ($position !== $this->buttonIconPosition) {
                $data[$role . 'IconPosition'] = $position;
            }
            if ($this->{$role . 'IconOnly'}) {
                $data[$role . 'IconOnly'] = true;
            }
        }

        return $data;
    }

    /** @return array<string,mixed>|null */
    public function field(string $name): ?array
    {
        foreach ($this->fields as $field) {
            if ($field['name'] === $name) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Azione otp, se è la prima.
     * @return array<string,mixed>|null
     */
    public function otp(): ?array
    {
        $first = $this->actions[0] ?? null;

        return is_array($first) && ($first['type'] ?? null) === 'otp' ? $first : null;
    }

    /**
     * Passo dopo il quale si verifica il codice (azione otp con "step"), prima dell'invio finale.
     * Null senza azione otp, senza step o con uno step che non lascia passi dopo di sé.
     */
    public function otpStep(): ?int
    {
        $step = $this->otp()['step'] ?? null;

        return is_int($step) && $step >= 0 && $step < count($this->steps) - 1 ? $step : null;
    }

    /**
     * Campi validi: nome valido e unico, tipo noto, al massimo MAX_FIELDS. I campi non validi vengono scartati.
     * Width "half" solo se dichiarato, altrimenti "full"; group è una stringa vuota se assente.
     * @return list<array<string,mixed>>
     */
    private static function normalizeFields(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $fields = [];
        $names = [];
        foreach ($raw as $item) {
            if (count($fields) >= self::MAX_FIELDS) {
                break;
            }
            if (!is_array($item)) {
                continue;
            }
            $name = $item['name'] ?? null;
            $type = $item['type'] ?? null;
            if (!is_string($name) || preg_match(self::NAME_RE, $name) !== 1 || isset($names[$name])) {
                continue;
            }
            if (!is_string($type) || !in_array($type, self::TYPES, true)) {
                continue;
            }
            $from = self::str($item['from'] ?? null);
            if ($type === 'context' && !self::contextFrom($from)) {
                continue;
            }
            $names[$name] = true;
            $field = [
                'name' => $name,
                'type' => $type,
                'label' => self::str($item['label'] ?? null),
                'required' => $type !== 'note' && ($item['required'] ?? false) === true,
                'help' => self::str($item['help'] ?? null),
                'step' => self::intMin($item['step'] ?? null, 0, 0),
                'maxLength' => self::intMin($item['maxLength'] ?? null, 1, $type === 'textarea' ? 2000 : 200),
                'min' => self::scalarStr($item['min'] ?? null),
                'max' => self::scalarStr($item['max'] ?? null),
                'decimals' => self::intMin($item['decimals'] ?? null, 0, 0),
                'placeholder' => self::str($item['placeholder'] ?? null),
                'options' => self::normalizeOptions($item['options'] ?? null),
                'value' => self::scalarStr($item['value'] ?? null),
                'from' => $type === 'context' ? $from : '',
                'width' => ($item['width'] ?? null) === 'half' ? 'half' : 'full',
                'group' => trim(self::str($item['group'] ?? null)),
                'boxed' => ($item['boxed'] ?? false) === true,
                'display' => self::display($item['display'] ?? null, $type),
                'icon' => in_array($type, self::ICON_TYPES, true) ? self::iconName($item['icon'] ?? null) : '',
            ];
            if ($type === 'password') {
                $field['minLength'] = self::intMin($item['minLength'] ?? null, 0, 0);
                $field['match'] = self::str($item['match'] ?? null);
            }
            // File: estensioni ammesse (lista chiusa), megabyte per file e più file.
            if ($type === 'file') {
                $field += FormFiles::normalize($item);
            }
            $prefill = self::str($item['prefill'] ?? null);
            if (
                (in_array($type, self::PREFILL_TYPES, true) && str_starts_with($prefill, 'user.') && self::contextFrom($prefill))
                || (in_array($type, [...self::PREFILL_TYPES, 'hidden'], true) && preg_match(self::PARAM_PREFILL_RE, $prefill) === 1)
            ) {
                $field['prefill'] = $prefill;
            }
            // optionsFrom: solo sui tipi a scelta; la spec è validata da OptionsSource.
            $optionsFrom = in_array($type, ['select', 'radio', 'checkboxes'], true) ? OptionsSource::normalize($item['optionsFrom'] ?? null) : null;
            if ($optionsFrom !== null) {
                $field['optionsFrom'] = $optionsFrom;
            }
            // Condizione vecchia normalizzata o condizione expr già compilata da NativeFormRenderer.
            $when = FormExpr::normalize($item['when'] ?? null);
            if ($when !== null) {
                $field['when'] = $when;
            }
            $groupAnchor = self::anchor($item['groupAnchor'] ?? null);
            if ($groupAnchor !== '') {
                $field['groupAnchor'] = $groupAnchor;
            }
            $fields[] = $field;
        }
        // match: il nome di un altro campo del modulo; altrimenti nessun confronto.
        foreach ($fields as $i => $field) {
            if (isset($field['match']) && ($field['match'] === $field['name'] || !isset($names[$field['match']]))) {
                $fields[$i]['match'] = '';
            }
        }

        return $fields;
    }

    /** Nome di icona valido, altrimenti ''. */
    private static function iconName(mixed $raw): string
    {
        $name = self::str($raw);

        return preg_match(self::ICON_RE, $name) === 1 ? $name : '';
    }

    /** Modalità delle spunte: custom solo se dichiarato, altrimenti native. */
    private static function checks(mixed $raw): string
    {
        return $raw === 'custom' ? 'custom' : 'native';
    }

    /**
     * Secondi di attesa per un nuovo invio del codice, da 0 al tetto del sito (policy otp.resendAfter); 0 se assente.
     * Dal risultato compilato ($compiled) il valore è già ricondotto: basta il tetto del codice, senza leggere il registro (P1).
     */
    private static function resendAfter(mixed $raw, bool $compiled = false): int
    {
        if (!is_int($raw)) {
            return 0;
        }

        return min(max($raw, 0), $compiled ? self::RESEND_CEILING : \Nucleo\Policy\Policies::get('otp.resendAfter'));
    }

    /** Codici al giorno per indirizzo e modulo, tra minimo e tetto di otp.dailyLimit; 0 se assente: vale il valore del sito (FormRest). */
    private static function otpDailyLimit(mixed $raw): int
    {
        return is_int($raw) ? min(max($raw, 0), self::OTP_DAILY_CEILING) : 0;
    }

    /** Validazione: blur solo se dichiarato, altrimenti submit. */
    private static function validateOn(mixed $raw): string
    {
        return $raw === 'blur' ? 'blur' : 'submit';
    }

    /**
     * Valore dell'elenco se è ammesso, altrimenti il default.
     * @param list<string> $allowed
     */
    private static function choice(mixed $raw, array $allowed, string $default): string
    {
        return is_string($raw) && in_array($raw, $allowed, true) ? $raw : $default;
    }

    /** Segmentato solo per radio e checkboxes, altrimenti ''. */
    private static function display(mixed $raw, string $type): string
    {
        return $raw === 'segmented' && in_array($type, ['radio', 'checkboxes'], true) ? 'segmented' : '';
    }

    /**
     * Valore iniziale di un campo visibile (value), '' se manca o se il tipo non lo usa. Casella singola: '1' se spuntata.
     * @param array<string,mixed> $field campo normalizzato
     */
    public static function initial(array $field): string
    {
        $value = self::scalarStr($field['value'] ?? null);
        if (!in_array($field['type'] ?? null, self::INITIAL_TYPES, true)) {
            return '';
        }

        return $field['type'] !== 'checkbox' ? $value : (in_array(strtolower($value), self::CHECKED, true) ? '1' : '');
    }

    /**
     * @return list<array{value:string,label:string}>
     */
    private static function normalizeOptions(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $options = [];
        foreach ($raw as $option) {
            if (!is_array($option)) {
                continue;
            }
            $value = self::scalarStr($option['value'] ?? null);
            if ($value === '') {
                continue;
            }
            $label = self::str($option['label'] ?? null);
            $options[] = ['value' => $value, 'label' => $label !== '' ? $label : $value];
        }

        return $options;
    }

    /** @return list<array{title:string,description?:string}> */
    private static function normalizeSteps(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $steps = [];
        foreach ($raw as $step) {
            if (is_array($step) && is_string($step['title'] ?? null)) {
                $entry = ['title' => $step['title']];
                $description = self::str($step['description'] ?? null);
                if ($description !== '') {
                    $entry['description'] = $description;
                }
                $back = trim(self::str($step['backLabel'] ?? null));
                if ($back !== '') {
                    $entry['backLabel'] = $back;
                }
                $steps[] = $entry;
            }
        }

        return $steps;
    }

    /**
     * Azioni con tipo noto, copiate così come sono.
     * @return list<array<string,mixed>>
     */
    private static function normalizeActions(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        /** @var list<array<string,mixed>> $actions */
        $actions = [];
        foreach ($raw as $action) {
            if (!is_array($action) || !is_string($action['type'] ?? null) || !in_array($action['type'], self::ACTION_TYPES, true)) {
                continue;
            }
            /** @var array<string,mixed> $copy */
            $copy = [];
            foreach ($action as $key => $value) {
                if (is_string($key)) {
                    $copy[$key] = $value;
                }
            }
            $actions[] = $copy;
        }

        return $actions;
    }

    /**
     * Messaggi del blocco (docs/contracts/messages.md) sopra le etichette: content.messages, alias, messaggi del sito.
     * Senza segnaposto il testo è già reso; con segnaposto è il modello per fill() e per lo script (forScript).
     * I testi con syntax form restano com'erano: li riempie FormSubmission::fill.
     * @param array<string,string> $labels
     * @param array<string,mixed> $content
     * @return array<string,string>
     */
    private static function withMessages(array $labels, array $content): array
    {
        $manifest = BlockMessages::manifest('nc/native-form');
        if ($manifest === null) {
            return $labels;
        }
        foreach (BlockMessages::compiled($manifest, $content) as $key => $segments) {
            $spec = $manifest->messages[$key];
            $text = match (true) {
                ($spec['syntax'] ?? '') === 'form' => implode('', array_filter($segments, 'is_string')),
                $spec['placeholders'] !== [] => MessageTemplate::forScript($segments),
                default => MessageTemplate::render($segments),
            };
            // Come labelsFrom: un testo vuoto lascia il predefinito, gli spazi ai bordi si tolgono.
            if (trim($text) !== '') {
                $labels[$key] = trim($text);
            }
        }

        return $labels;
    }

    /**
     * Testo di un'etichetta con segnaposto: il modello di oggi ({seconds}) o i segmenti in JSON di forScript.
     * @param array<string,string|int> $values
     */
    public static function fill(string $template, array $values): string
    {
        if (str_starts_with($template, '[')) {
            $segments = json_decode($template, true);
            if (is_array($segments) && array_is_list($segments)) {
                return MessageTemplate::render($segments, $values);
            }
        }
        $pairs = [];
        foreach ($values as $name => $value) {
            $pairs['{' . $name . '}'] = (string) $value;
        }

        return strtr($template, $pairs);
    }

    /**
     * Etichette con default. Da content usa le chiavi di LABEL_KEYS, da labels le chiavi corte.
     * @param array<string,mixed> $source
     * @return array<string,string>
     */
    private static function labelsFrom(array $source, bool $fromContent): array
    {
        $labels = [
            'submit' => __('Send', 'nucleo'),
            'success' => __('Thank you.', 'nucleo'),
            'error' => __('Something went wrong. Try again.', 'nucleo'),
            'code' => __('Verification code', 'nucleo'),
            'next' => __('Next', 'nucleo'),
            'back' => __('Back', 'nucleo'),
            'sent' => __('We sent a code to your email.', 'nucleo'),
            'sendCode' => __('Get the code', 'nucleo'),
            'verify' => __('Verify', 'nucleo'),
            'otpFailed' => __('We could not send the code by email. Try again later.', 'nucleo'),
            'expired' => __('The code has expired. Request a new code: your answers stay in the form.', 'nucleo'),
            'captcha' => __('Complete the anti-spam check and try again.', 'nucleo'),
            'successTitle' => '',
            'errorTitle' => '',
            'resend' => __('Send the code again', 'nucleo'),
            'resendWait' => __('You can send the code again in {seconds} seconds.', 'nucleo'),
            'progressCode' => '',
            'progressDone' => '',
            'stepCounter' => '',
            'codeBack' => '',
            'otpWrong' => __('The code is not correct. Check it and try again.', 'nucleo'),
            'otpLimit' => __('Too many codes were requested for this address. Try again later.', 'nucleo'),
            'rateLimit' => __('Too many attempts in a short time. Wait a minute and try again.', 'nucleo'),
            'loginFailed' => __('The email, the username or the password is not correct.', 'nucleo'),
            'inactive' => __('Your account is not active yet. Open the link in the email we sent you.', 'nucleo'),
            'activationMailSubject' => __('Activate your account', 'nucleo'),
            /* translators: {site} and {link} stay as they are: they become the site name and the activation link. */
            'activationMailBody' => __("Open this link to activate your account on {site}:\n\n{link}\n\nThe link expires in 48 hours. If you did not register, ignore this message.", 'nucleo'),
            'approvedMailSubject' => __('Your account has been approved', 'nucleo'),
            /* translators: {site} and {link} stay as they are: they become the site name and the login page. */
            'approvedMailBody' => __("Your account on {site} has been approved. You can now log in here: {link}", 'nucleo'),
            'pending' => __('Your account is waiting for approval. We will email you when it is active.', 'nucleo'),
            'loginBlocked' => __('This account cannot sign in from this form. Sign in from the site login page.', 'nucleo'),
            'registerClosed' => __('Registration is closed on this site.', 'nucleo'),
            'denied' => __('Your account cannot use this form.', 'nucleo'),
            /* translators: {site}, {login} and {lostpassword} stay as they are: they become the site name, the login page and the password reset page. */
            'existingMailSubject' => __('A registration was attempted with your email address', 'nucleo'),
            /* translators: {site}, {login} and {lostpassword} stay as they are: they become the site name, the login page and the password reset page. */
            'existingMailBody' => __('Someone tried to register on {site} with your email address. If it was you, log in at {login} or reset your password at {lostpassword}. If it was not you, ignore this message.', 'nucleo'),
            'resetMailSubject' => __('Set your password', 'nucleo'),
            /* translators: {site} and {link} stay as they are: they become the site name and the link to set the password. */
            'resetMailBody' => __("Open this link to set a new password for your account on {site}:\n\n{link}\n\nIf you did not ask for it, ignore this message: your password does not change.", 'nucleo'),
            'resetInvalid' => __('This link is not valid or has expired. Ask for a new one.', 'nucleo'),
        ];
        foreach (self::LABEL_KEYS as $contentKey => $key) {
            $value = trim(self::str($source[$fromContent ? $contentKey : $key] ?? null));
            if ($value !== '') {
                $labels[$key] = $value;
            }
        }

        return $labels;
    }

    /** Numerazione dei gruppi di campi: none, letters, numbers o le varianti -box; ogni altro valore è none. */
    private static function numbering(mixed $raw): string
    {
        return is_string($raw) && in_array($raw, self::NUMBERINGS, true) ? $raw : 'none';
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function scalarStr(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        return is_int($value) || is_float($value) ? (string) $value : '';
    }

    private static function intMin(mixed $value, int $min, int $default): int
    {
        return is_int($value) && $value >= $min ? $value : $default;
    }

    private static function audience(mixed $raw): string
    {
        return is_string($raw) && in_array($raw, self::AUDIENCES, true) ? $raw : '';
    }

    /** Ancora valida (minuscole, cifre, trattini) o '' se assente o non valida. */
    private static function anchor(mixed $raw): string
    {
        return is_string($raw) && preg_match(self::ANCHOR_RE, $raw) === 1 ? $raw : '';
    }

    /** Origine di un campo context: post.id, post.title, post.url o user.<campo> della sorgente user (letto all'invio). */
    public static function contextFrom(string $from): bool
    {
        if (in_array($from, self::CONTEXT_FROM, true)) {
            return true;
        }

        return str_starts_with($from, 'user.') && strlen($from) > 5 && \Nucleo\Schema\FieldCatalog::check('user', substr($from, 5)) === null;
    }
}
