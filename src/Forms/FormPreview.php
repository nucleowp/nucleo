<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

use Nucleo\Abilities\Preview;
use Nucleo\Abilities\RateLimiter;
use Nucleo\Compiler\ContentLocale;
use Nucleo\Runtime\Persona;
use Nucleo\Runtime\Viewer;
use Nucleo\Support\ClientIp;

/**
 * Invio di prova dei moduli nc/native-form resi in anteprima con un punto di vista (Runtime\Viewer).
 * Nessuna azione eseguita: la risposta dice cosa avrebbe fatto. Vedi docs/22-anteprima-come-visitatore.md, sezione 3.
 */
final class FormPreview
{
    public const ROUTE = '/form-preview/(?P<snap>[a-f0-9]{32})/(?P<node>[a-z0-9_-]+)';
    public const TRANSIENT_PREFIX = 'nucleo_form_preview_';
    public const TTL = 1800;

    private const REST_NAMESPACE = 'nucleo/v1';
    private const LIMIT = 30;
    private const WINDOW = 60;
    /** Tentativi di verifica del codice per ticket. */
    private const ATTEMPTS = 5;

    private static ?string $snapshot = null;

    /** Registra il route POST dell'invio di prova. */
    public static function register(): void
    {
        register_rest_route(self::REST_NAMESPACE, self::ROUTE, [
            'methods' => 'POST',
            'callback' => [self::class, 'handle'],
            'permission_callback' => [FormRest::class, 'publicFormEndpoint'],
        ]);
    }

    /**
     * Mette il modulo nell'istantanea della richiesta corrente (una per richiesta, creata al primo modulo) e
     * restituisce l'URL dell'azione di prova: rest_url('nucleo/v1/form-preview/<snap>/<node>').
     */
    public static function actionUrl(FormConfig $config, int $doc, int $contextId): string
    {
        $snap = self::$snapshot ?? bin2hex(random_bytes(16));
        self::$snapshot = $snap;

        $state = self::load($snap) ?? [
            'persona' => (Viewer::persona() ?? Persona::anonymous())->tokenPart(),
            'requester' => Viewer::requesterId(),
            'forms' => [],
            'codes' => [],
        ];
        $state['forms'][$config->node] = [
            'doc' => $doc,
            'context' => $contextId,
            'config' => $config->toArray(),
        ];
        self::save($snap, $state);

        return rest_url(self::REST_NAMESPACE . '/form-preview/' . $snap . '/' . $config->node);
    }

    /** La prossima chiamata ad actionUrl apre una nuova istantanea (inizio di un rendering con punto di vista). */
    public static function startSnapshot(): void
    {
        self::$snapshot = null;
    }

    /** Id dell'istantanea aperta in questa richiesta; null se nessun modulo è stato reso. */
    public static function lastSnapshot(): ?string
    {
        return self::$snapshot;
    }

    /**
     * Invio di prova senza richiesta HTTP (ability nucleo/form-try e route POST).
     * @param array<string,mixed> $params parametri del modulo come li invia il browser
     * @param int|null $requesterId null dal route (vale il richiedente dell'istantanea); con un id deve coincidere con quello dell'istantanea
     * @return array{status:int, body:array<string,mixed>} body come la risposta JSON di FormRest più il blocco "preview"
     */
    public static function simulate(string $snap, string $node, array $params, ?int $requesterId = null): array
    {
        $state = preg_match('/\A[a-f0-9]{32}\z/', $snap) === 1 ? self::load($snap) : null;
        $form = $state['forms'][$node] ?? null;
        $config = is_array($form) && is_array($form['config'] ?? null) ? FormConfig::fromArray($form['config']) : null;
        $persona = $state === null ? null : Persona::fromTokenPart((string) $state['persona']);
        if ($state === null || $config === null || $persona === null) {
            return ['status' => 404, 'body' => ['ok' => false, 'code' => 'nucleo_preview_expired', 'message' => 'Preview expired.']];
        }

        $requester = (int) $state['requester'];
        if ($requesterId !== null && $requesterId !== $requester) {
            return ['status' => 403, 'body' => ['ok' => false, 'code' => 'forbidden', 'message' => 'Forbidden.']];
        }
        $doc = (int) $form['doc'];
        $allowed = $doc > 0 ? user_can($requester, 'edit_post', $doc) : user_can($requester, 'edit_posts');
        // Il punto di vista si ricontrolla a ogni invio, come nella pagina firmata: togliere il segno lo revoca.
        if (!$allowed || Viewer::allowed($persona, $requester) !== true) {
            return ['status' => 403, 'body' => ['ok' => false, 'code' => 'forbidden', 'message' => 'Forbidden.']];
        }

        $ip = ClientIp::get();
        if (!RateLimiter::hit('form-preview|' . $snap . '|' . $ip, self::LIMIT, self::WINDOW)) {
            return ['status' => 429, 'body' => ['ok' => false, 'code' => 'rate_limited', 'message' => 'Too many requests.']];
        }

        return Viewer::run($persona, static fn (): array => self::pipeline($snap, $state, $config, $params, $persona, $requester, $ip));
    }

    /** Route POST: JSON, oppure 303 a _nc_back senza JS (come FormRest). */
    public static function handle(\WP_REST_Request $request): \WP_REST_Response
    {
        $snap = (string) $request->get_param('snap');
        $node = (string) $request->get_param('node');
        $params = self::bodyParams($request);

        $result = ContentLocale::runForPost(
            self::docOf($snap, $node),
            static fn (): array => self::simulate($snap, $node, $params),
        );

        if ($request->get_header('X-Nucleo-Form') === '1') {
            return new \WP_REST_Response($result['body'], $result['status']);
        }

        $ok = ($result['body']['ok'] ?? false) === true;
        $ncStatus = $ok ? (string) ($result['body']['status'] ?? 'done') : 'error';
        $back = wp_validate_redirect(is_string($params['_nc_back'] ?? null) ? $params['_nc_back'] : '', home_url('/'));

        $response = new \WP_REST_Response(null, 303);
        $response->header('Location', add_query_arg(['nc_form' => $node, 'nc_status' => $ncStatus, 'nc_preview' => '1'], $back));

        return $response;
    }

    /** @internal Documento del modulo nell'istantanea; 0 se sconosciuto. */
    public static function docOf(string $snap, string $node): int
    {
        $state = preg_match('/\A[a-f0-9]{32}\z/', $snap) === 1 ? self::load($snap) : null;

        return (int) ($state['forms'][$node]['doc'] ?? 0);
    }

    /**
     * Pipeline dell'invio di prova: stessi controlli di FormRest (audience, OTP a passi e classico, validazione), senza azioni.
     * @param array<string,mixed> $state
     * @param array<string,mixed> $params
     * @return array{status:int, body:array<string,mixed>}
     */
    private static function pipeline(string $snap, array $state, FormConfig $config, array $params, Persona $persona, int $requester, string $ip): array
    {
        $node = $config->node;
        $form = $state['forms'][$node];
        $context = FormRest::publicPost((int) $form['context']);
        $contextId = $context === null ? 0 : $context->ID;

        $preview = [
            'simulated' => true,
            'viewAs' => $persona->toString(),
            'actions' => [],
            'captcha' => 'skipped',
            'leavesPreview' => false,
        ];

        // Honeypot: come il route reale, nessuna azione.
        if (self::str($params, '_nc_hp') !== '') {
            return self::result(200, FormRest::done($config), $preview);
        }

        if ($config->audience === 'loggedIn' && !Viewer::loggedIn()) {
            return self::result(401, ['ok' => false, 'code' => 'login_required', 'message' => $config->labels['error']], $preview);
        }

        $step = $config->otpStep();
        $otp = $config->otp();
        $otpMode = self::str($params, '_nc_otp');
        if (!in_array($otpMode, ['', 'send', 'verify'], true)) {
            return self::result(400, ['ok' => false, 'code' => 'invalid', 'message' => $config->labels['error']], $preview);
        }
        if ($otp !== null && FormRest::hasPassword($config)) {
            return self::result(422, ['ok' => false, 'code' => 'invalid', 'message' => 'Password fields cannot be used with an OTP step.'], $preview);
        }

        if ($step !== null && $otp !== null && $otpMode === 'send') {
            return self::sendStep($snap, $state, $config, $otp, $params, $contextId, $preview);
        }
        if ($step !== null && $otpMode === 'verify') {
            return self::verifyStep($snap, $state, $config, $params, $preview);
        }

        // Secondo invio del codice classico (senza passi): valori e contesto del primo invio, dal ticket.
        $ticket = self::str($params, '_nc_ticket');
        $proof = self::str($params, '_nc_proof');
        if ($step === null && $ticket !== '' && $proof === '') {
            return self::verifyClassic($snap, $state, $config, $ticket, $params, $persona, $requester, $ip, $preview);
        }

        $checked = FormValidator::validate($config, $params, $contextId);
        if ($checked['errors'] !== []) {
            return self::result(422, [
                'ok' => false,
                'code' => 'invalid',
                'errors' => $checked['errors'],
                'message' => $config->labels['error'],
            ], $preview);
        }

        // Primo invio del codice classico: nessuna email, il codice torna nel blocco preview.
        if ($otp !== null && $step === null) {
            return self::sendClassic($snap, $state, $config, $otp, $checked['values'], $contextId, $preview);
        }

        if ($otp !== null) {
            // Invio finale: la prova del passo verificato vale una volta sola e per questo indirizzo.
            $field = is_string($otp['field'] ?? null) ? $otp['field'] : '';
            $address = is_string($checked['values'][$field] ?? null) ? $checked['values'][$field] : '';
            $entry = $proof === '' ? null : ($state['codes'][$proof] ?? null);
            if (!is_array($entry) || $entry['verified'] !== true || $entry['address'] !== $address) {
                return self::result(410, ['ok' => false, 'code' => 'otp_expired', 'message' => $config->labels['expired']], $preview);
            }
            unset($state['codes'][$proof]);
            self::save($snap, $state);
        }

        $submission = self::submission($state, $config, $checked['values'], $context, $ip);

        return self::finish($config, $persona, $requester, $preview, $submission);
    }

    /**
     * Primo passo OTP: valida i campi fino a quello del codice, poi genera un codice a sei cifre legato al ticket.
     * Il codice torna nel blocco preview, perché nessuna email parte.
     * @param array<string,mixed> $state
     * @param array<string,mixed> $otp
     * @param array<string,mixed> $params
     * @param array<string,mixed> $preview
     * @return array{status:int, body:array<string,mixed>}
     */
    private static function sendStep(string $snap, array $state, FormConfig $config, array $otp, array $params, int $contextId, array $preview): array
    {
        $field = is_string($otp['field'] ?? null) ? $otp['field'] : '';
        $last = max(0, count($config->steps) - 1);
        $upTo = (int) $config->otpStep();
        $before = array_values(array_filter(
            $config->fields,
            static fn (array $f): bool => $f['type'] !== 'context' && min((int) $f['step'], $last) <= $upTo,
        ));
        $checked = FormValidator::validate(new FormConfig($config->node, $before, [], [], $config->labels), $params, $contextId);
        if ($checked['errors'] !== []) {
            return self::result(422, [
                'ok' => false,
                'code' => 'invalid',
                'errors' => $checked['errors'],
                'message' => $config->labels['error'],
            ], $preview);
        }

        $address = is_string($checked['values'][$field] ?? null) ? $checked['values'][$field] : '';
        $code = (string) random_int(100000, 999999);
        $ticket = bin2hex(random_bytes(16));
        $state['codes'][$ticket] = ['node' => $config->node, 'address' => $address, 'code' => $code, 'verified' => false, 'attempts' => 0];
        self::save($snap, $state);

        $preview['code'] = $code;

        return self::result(200, [
            'ok' => true,
            'status' => 'code',
            'ticket' => $ticket,
            // {masked:email} e gli altri segnaposto con i campi validati fin qui, come l'invio reale.
            'message' => self::sentMessage($state, $config, $checked['values'], $contextId),
        ], $preview);
    }

    /**
     * Verifica del codice di un passo: segna il ticket come verificato, senza email.
     * @param array<string,mixed> $state
     * @param array<string,mixed> $params
     * @param array<string,mixed> $preview
     * @return array{status:int, body:array<string,mixed>}
     */
    private static function verifyStep(string $snap, array $state, FormConfig $config, array $params, array $preview): array
    {
        $ticket = self::str($params, '_nc_ticket');
        $entry = $ticket === '' ? null : ($state['codes'][$ticket] ?? null);
        if (!is_array($entry) || $entry['node'] !== $config->node || (int) $entry['attempts'] >= self::ATTEMPTS) {
            return self::result(410, ['ok' => false, 'code' => 'otp_expired', 'message' => $config->labels['expired']], $preview);
        }

        $state['codes'][$ticket]['attempts'] = (int) $entry['attempts'] + 1;
        if (!hash_equals((string) $entry['code'], self::str($params, '_nc_code'))) {
            self::save($snap, $state);

            return self::result(422, ['ok' => false, 'code' => 'otp_wrong', 'message' => $config->labels['otpWrong']], $preview);
        }

        $state['codes'][$ticket]['verified'] = true;
        self::save($snap, $state);

        return self::result(200, ['ok' => true, 'status' => 'verified'], $preview);
    }

    /**
     * Primo invio del codice classico: il codice, i valori validati e il contesto restano nell'istantanea, legati al ticket.
     * @param array<string,mixed> $state
     * @param array<string,mixed> $otp
     * @param array<string,string|list<string>> $values
     * @param array<string,mixed> $preview
     * @return array{status:int, body:array<string,mixed>}
     */
    private static function sendClassic(string $snap, array $state, FormConfig $config, array $otp, array $values, int $contextId, array $preview): array
    {
        $field = is_string($otp['field'] ?? null) ? $otp['field'] : '';
        $address = is_string($values[$field] ?? null) ? $values[$field] : '';
        $code = (string) random_int(100000, 999999);
        $ticket = bin2hex(random_bytes(16));
        $state['codes'][$ticket] = [
            'node' => $config->node,
            'address' => $address,
            'code' => $code,
            'verified' => false,
            'attempts' => 0,
            'values' => $values,
            'context' => $contextId,
        ];
        self::save($snap, $state);

        $preview['code'] = $code;

        return self::result(200, [
            'ok' => true,
            'status' => 'otp',
            'ticket' => $ticket,
            'message' => self::sentMessage($state, $config, $values, $contextId),
        ], $preview);
    }

    /**
     * Secondo invio del codice classico: verifica il codice (al massimo 5 tentativi), poi l'invio con i valori salvati.
     * @param array<string,mixed> $state
     * @param array<string,mixed> $params
     * @param array<string,mixed> $preview
     * @return array{status:int, body:array<string,mixed>}
     */
    private static function verifyClassic(string $snap, array $state, FormConfig $config, string $ticket, array $params, Persona $persona, int $requester, string $ip, array $preview): array
    {
        $entry = $state['codes'][$ticket] ?? null;
        if (!is_array($entry) || $entry['node'] !== $config->node || $entry['verified'] === true || (int) $entry['attempts'] >= self::ATTEMPTS) {
            return self::result(410, ['ok' => false, 'code' => 'otp_expired', 'message' => $config->labels['expired']], $preview);
        }

        $state['codes'][$ticket]['attempts'] = (int) $entry['attempts'] + 1;
        if (!hash_equals((string) $entry['code'], self::str($params, '_nc_code'))) {
            self::save($snap, $state);

            return self::result(422, ['ok' => false, 'code' => 'otp_wrong', 'message' => $config->labels['otpWrong']], $preview);
        }

        unset($state['codes'][$ticket]);
        self::save($snap, $state);

        $context = FormRest::publicPost((int) $entry['context']);
        $submission = self::submission($state, $config, $entry['values'], $context, $ip);

        return self::finish($config, $persona, $requester, $preview, $submission);
    }

    /**
     * Messaggio "codice inviato" con i segnaposto riempiti dai valori validati, come in FormRest.
     * @param array<string,mixed> $state
     * @param array<string,string|list<string>> $values
     */
    private static function sentMessage(array $state, FormConfig $config, array $values, int $contextId): string
    {
        $submission = self::submission($state, $config, $values, FormRest::publicPost($contextId), '');

        return wp_strip_all_tags($submission->fill($config->labels['sent']));
    }

    /**
     * Valori come li salva FormRest (campi context dal post, password a parte) e il FormSubmission dell'invio di prova.
     * @param array<string,mixed> $state
     * @param array<string,string|list<string>> $values
     */
    private static function submission(array $state, FormConfig $config, array $values, ?\WP_Post $context, string $ip): FormSubmission
    {
        $split = FormRest::splitValues($config, $values, $context);

        return new FormSubmission(
            (int) $state['forms'][$config->node]['doc'],
            $config,
            $split['values'],
            $context,
            $ip,
            FormRest::consents($config, $split['values']),
            $split['secrets'],
        );
    }

    /**
     * Esito dell'invio: anteprima delle azioni, errori come un invio vero, messaggio di successo e destinazione.
     * Un redirect verso un contenuto modificabile dal richiedente diventa un'anteprima firmata; altrimenti l'anteprima dice che si lascia.
     * @param array<string,mixed> $preview
     * @return array{status:int, body:array<string,mixed>}
     */
    private static function finish(FormConfig $config, Persona $persona, int $requester, array $preview, FormSubmission $submission): array
    {
        $actions = FormActions::preview($submission, Viewer::id());
        $preview['actions'] = $actions['actions'];
        if (isset($actions['errors']) || isset($actions['message'])) {
            $failure = ['ok' => false, 'code' => 'invalid', 'message' => $actions['message'] ?? $config->labels['error']];
            if (isset($actions['errors'])) {
                $failure['errors'] = $actions['errors'];
            }

            return self::result(422, $failure, $preview);
        }

        $body = FormRest::done($config);
        $url = $config->redirect === '' ? null : FormRest::redirectUrl($config->redirect);
        if ($url !== null) {
            $target = url_to_postid($url);
            if ($target > 0 && user_can($requester, 'edit_post', $target)) {
                $body['redirect'] = Preview::signedUrl(Preview::issue($target, self::TTL, $persona, $requester), $target);
            } else {
                $body['redirect'] = $url;
                $preview['leavesPreview'] = true;
            }
        }

        return self::result(200, $body, $preview);
    }

    /**
     * @param array<string,mixed> $body
     * @param array<string,mixed> $preview
     * @return array{status:int, body:array<string,mixed>}
     */
    private static function result(int $status, array $body, array $preview): array
    {
        $body['preview'] = $preview;

        return ['status' => $status, 'body' => $body];
    }

    /** @return array<string,mixed>|null */
    private static function load(string $snap): ?array
    {
        $data = get_transient(self::TRANSIENT_PREFIX . $snap);

        return is_array($data) ? $data : null;
    }

    /** @param array<string,mixed> $state */
    private static function save(string $snap, array $state): void
    {
        set_transient(self::TRANSIENT_PREFIX . $snap, $state, self::TTL);
    }

    /** @return array<string,mixed> */
    private static function bodyParams(\WP_REST_Request $request): array
    {
        $params = [];
        foreach ($request->get_body_params() as $key => $value) {
            $name = (string) $key;
            if (is_string($value) && str_starts_with($name, '_nc_')) {
                $value = $name === '_nc_back' ? sanitize_url(wp_unslash($value)) : sanitize_text_field(wp_unslash($value));
            } else {
                $value = wp_unslash($value);
            }
            $params[$name] = $value;
        }

        return $params;
    }

    /** @param array<string,mixed> $params */
    private static function str(array $params, string $key): string
    {
        return is_string($params[$key] ?? null) ? $params[$key] : '';
    }
}
