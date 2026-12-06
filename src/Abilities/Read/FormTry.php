<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Read;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Compiler\ContentLocale;
use Nucleo\Forms\FormPreview;

/** nucleo/form-try: invio di prova di un nc/native-form reso in anteprima con viewAs, senza azioni. */
final class FormTry implements AbilityDefinition
{
    public function name(): string
    {
        return 'nucleo/form-try';
    }

    public function args(): array
    {
        return [
            'label' => __('Try form', 'nucleo'),
            'description' => 'Submits an nc/native-form rendered in a preview, without a browser: validation is the real one, but nothing is sent or saved, no action runs and no OTP code is emailed. Use the snapshot returned as formSnapshot by nucleo/doc-preview with viewAs. The result is the form response with a preview block (actions that would have run, code in OTP steps). The HTTP code is in httpStatus: a 4xx result is not a failure, it carries the field errors. Each call can consume an OTP code, so it is not idempotent. To see the page itself use nucleo/doc-preview.',
            'input_schema' => [
                'type' => 'object',
                'required' => ['snapshot', 'node'],
                'properties' => [
                    'snapshot' => ['type' => 'string', 'pattern' => '^[a-f0-9]{32}$', 'description' => 'formSnapshot returned by nucleo/doc-preview with viewAs. Valid for 30 minutes.'],
                    'node' => ['type' => 'string', 'pattern' => '^[a-z0-9_-]+$', 'description' => 'Id of the nc/native-form node to submit.'],
                    'values' => ['type' => 'object', 'description' => 'Field name to value, as the browser would send them. OTP steps: _nc_otp, _nc_ticket, _nc_code.', 'default' => []],
                    'otp' => ['type' => 'string', 'description' => 'OTP code received in preview (preview.code), sent as _nc_code.'],
                    'ticket' => ['type' => 'string', 'description' => 'Ticket returned by the previous OTP step, sent as _nc_ticket.'],
                    'proof' => ['type' => 'string', 'description' => 'Proof of a verified OTP step, sent as _nc_proof.'],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok', 'httpStatus'],
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'status' => ['type' => 'string', 'description' => 'Outcome of the form, for example done, code, verified or otp (only on success).'],
                    'httpStatus' => ['type' => 'integer', 'description' => 'HTTP code the form would have answered (200, 401, 403, 404, 410, 422, 429).'],
                    'message' => ['type' => 'string'],
                    'code' => ['type' => 'string'],
                    'errors' => ['type' => 'array', 'items' => ['type' => 'object']],
                    'ticket' => ['type' => 'string'],
                    'redirect' => ['type' => 'string'],
                    'preview' => ['type' => 'object', 'description' => 'What would have happened: simulated, viewAs, actions (each with ran: false), captcha, code, leavesPreview.'],
                ],
            ],
            'meta' => [
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => false],
            ],
        ];
    }

    public function execute(array $input): array|\WP_Error
    {
        $snapshot = $input['snapshot'] ?? null;
        $node = $input['node'] ?? null;
        $values = $input['values'] ?? [];
        if (!is_string($snapshot) || !is_string($node) || !is_array($values)) {
            return new \WP_Error('invalid_input', __('snapshot and node must be strings, values an object.', 'nucleo'));
        }

        // Gli stessi nomi che il browser invia: il codice OTP, il ticket e la prova del passo verificato.
        $params = $values;
        foreach (['otp' => '_nc_code', 'ticket' => '_nc_ticket', 'proof' => '_nc_proof'] as $key => $param) {
            if (isset($input[$key])) {
                $params[$param] = $input[$key];
            }
        }

        // Come FormPreview::handle: la lingua del documento del modulo. Un esito 4xx è una risposta normale:
        // il corpo resta com'è, con il codice HTTP in httpStatus.
        $requester = get_current_user_id();
        /** @var array{status:int, body:array<string,mixed>} $result */
        $result = ContentLocale::runForPost(
            FormPreview::docOf($snapshot, $node),
            static fn (): array => FormPreview::simulate($snapshot, $node, $params, $requester),
        );

        return $result['body'] + ['httpStatus' => $result['status']];
    }

    public function permitted(array $input): bool
    {
        return current_user_can('edit_posts');
    }
}
