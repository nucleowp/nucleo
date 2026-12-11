<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

use Nucleo\Content\FieldValues;
use Nucleo\Content\ModelRepository;
use Nucleo\Extend\ActionContext;
use Nucleo\Extend\Components;
use Nucleo\Extend\PreviewableAction;
use Nucleo\OAuth\UrlGuard;
use Nucleo\Schema\JsonSchemaValidator;
use Nucleo\Schema\ValidationError;
use Nucleo\Support\HostResolver;
use Nucleo\Support\PinnedHttp;

/** Esegue le azioni dichiarate (tranne otp) nell'ordine. Un errore ferma le successive. */
final class FormActions
{
    public const SUBMISSION_TYPE = 'nucleo_submission';

    /** Meta key di un invio salvato: chiave del modulo (<doc>:<node>), valori, id del post di contesto. */
    public const META_FORM = '_nucleo_form';
    public const META_DATA = '_nucleo_data';
    public const META_CONTEXT = '_nucleo_context';
    /** Prove di consenso (JSON): per campo consent accettato, testo dell'etichetta e data. */
    public const META_CONSENTS = '_nc_consents';
    /** Allegati dei campi file (campo => lista di id), sul post dell'invio salvato. */
    public const META_FILES = '_nucleo_files';

    /** Azioni gestite altrove: otp nel flusso del codice. */
    private const SKIPPED = ['otp'];
    private const POST_STATUSES = ['draft', 'pending'];

    /** Registra il tipo privato nucleo_submission. Idempotente. */
    public static function register(): void
    {
        if (did_action('init') > 0) {
            self::registerType();

            return;
        }
        add_action('init', static fn () => self::registerType());
    }

    /**
     * @return array{ok:bool, message:string, detail?:string, errors?:array<string,string>, public?:bool} message vuoto se ok; public: il messaggio viene dall'azione; detail (solo se non ok) è la causa dell'errore, per chi amministra;
     *         message non ok è il messaggio pubblico dell'azione component o l'etichetta di errore; errors sono i messaggi per campo
     */
    public static function run(FormSubmission $submission): array
    {
        $config = $submission->config;
        // Prima di ogni azione: un modulo che accede o registra non salva, non invia e non chiama nulla da un altro sito.
        $failure = UserActions::guard($config->actions);
        if ($failure !== null) {
            return self::failed($submission, 'user', $failure);
        }
        foreach ($config->actions as $action) {
            $type = (string) ($action['type'] ?? '');
            if (in_array($type, self::SKIPPED, true)) {
                continue;
            }
            $failure = match (true) {
                $type === 'component' => self::component($submission, $action),
                in_array($type, UserActions::TYPES, true) => UserActions::run($submission, $action),
                default => self::internal(self::execute($submission, $action)),
            };
            if ($failure !== null) {
                return self::failed($submission, $type, $failure);
            }
        }

        return ['ok' => true, 'message' => ''];
    }

    /**
     * Esito di run() per un'azione fallita, con il dettaglio nel log.
     * @param array{detail:string, message:string, errors:array<string,string>} $failure
     * @return array{ok:bool, message:string, detail:string, errors:array<string,string>, public:bool}
     */
    private static function failed(FormSubmission $submission, string $type, array $failure): array
    {
        $config = $submission->config;
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- dettaglio per l'amministratore, il visitatore vede un messaggio generico.
        error_log(sprintf('[nucleo] form %s, action %s: %s', $config->node, $type, $failure['detail']));

        return [
            'ok' => false,
            'message' => $failure['message'] !== '' ? $failure['message'] : $config->labels['error'],
            'detail' => $failure['detail'],
            'errors' => $failure['errors'],
            'public' => $failure['message'] !== '' || $failure['errors'] !== [],
        ];
    }

    /**
     * Anteprima di un invio: una voce per azione, nessuna eseguita (niente save, email, webhook, post, run()).
     * Come run() si ferma alla prima azione che fallirebbe. Vedi docs/22-anteprima-come-visitatore.md, sezione 3.
     * @return array{actions: list<array<string,mixed>>, message?: string, errors?: array<string,string>}
     */
    public static function preview(FormSubmission $submission, int $viewerId): array
    {
        $config = $submission->config;
        $actions = [];
        foreach ($config->actions as $action) {
            $type = (string) ($action['type'] ?? '');
            if (in_array($type, self::SKIPPED, true)) {
                continue;
            }
            $step = self::previewEntry($submission, $action, $viewerId);
            $actions[] = ['ran' => false] + $step['entry'];
            if ($step['failure'] !== null) {
                $preview = [
                    'actions' => $actions,
                    'message' => $step['failure']['message'] !== '' ? $step['failure']['message'] : $config->labels['error'],
                ];
                if ($step['failure']['errors'] !== []) {
                    $preview['errors'] = $step['failure']['errors'];
                }

                return $preview;
            }
        }

        return ['actions' => $actions];
    }

    /**
     * @param array<string,mixed> $action
     * @return array{entry: array<string,mixed>, failure: array{message: string, errors: array<string,string>}|null}
     */
    private static function previewEntry(FormSubmission $submission, array $action, int $viewerId): array
    {
        $type = (string) ($action['type'] ?? '');
        if (in_array($type, UserActions::TYPES, true)) {
            return self::previewOk(UserActions::preview($submission, $action));
        }

        return match ($type) {
            'save' => self::previewOk(['type' => 'save', 'values' => $submission->values, 'saved' => false]),
            'email' => self::previewEmail($submission, $action),
            'webhook' => self::previewOk([
                'type' => 'webhook',
                'url' => self::text($action, 'url'),
                'keys' => ['form', 'fields', 'context'],
                'sent' => false,
            ]),
            'create-post' => self::previewPost($submission, $action),
            'component' => self::previewComponent($submission, $action, $viewerId),
            default => self::previewFailed(['type' => (string) ($action['type'] ?? ''), 'ran' => false]),
        };
    }

    /**
     * @param array<string,mixed> $entry
     * @return array{entry: array<string,mixed>, failure: null}
     */
    private static function previewOk(array $entry): array
    {
        return ['entry' => $entry, 'failure' => null];
    }

    /**
     * Guasto: messaggio pubblico dell'azione, oppure '' per l'etichetta di errore del modulo.
     * @param array<string,mixed> $entry
     * @param array<string,string> $errors
     * @return array{entry: array<string,mixed>, failure: array{message: string, errors: array<string,string>}}
     */
    private static function previewFailed(array $entry, string $message = '', array $errors = []): array
    {
        return ['entry' => $entry, 'failure' => ['message' => $message, 'errors' => $errors]];
    }

    /**
     * @param array<string,mixed> $action
     * @return array{entry: array<string,mixed>, failure: array{message: string, errors: array<string,string>}|null}
     */
    private static function previewEmail(FormSubmission $submission, array $action): array
    {
        // Senza "to" il destinatario è l'amministratore del sito, come in email().
        $ref = self::text($action, 'to');
        $to = self::recipient($submission, $ref === '' ? 'admin' : $ref);
        $entry = [
            'type' => 'email',
            'to' => $to ?? '',
            'subject' => self::oneLine($submission->fill(self::text($action, 'subject'))),
            'body' => $submission->fill(self::text($action, 'body')),
            'sent' => false,
        ];

        return $to === null ? self::previewFailed($entry) : self::previewOk($entry);
    }

    /**
     * @param array<string,mixed> $action
     * @return array{entry: array<string,mixed>, failure: array{message: string, errors: array<string,string>}|null}
     */
    private static function previewPost(FormSubmission $submission, array $action): array
    {
        $postType = self::text($action, 'postType');
        $status = self::text($action, 'status');
        $meta = [];
        $fields = $action['fields'] ?? [];
        if (is_array($fields)) {
            foreach ($fields as $key => $template) {
                if (is_string($key) && is_string($template)) {
                    $meta[$key] = $submission->fill($template);
                }
            }
        }
        $entry = [
            'type' => 'create-post',
            'postType' => $postType,
            'status' => $status,
            'title' => $submission->fill(self::text($action, 'title')),
            'meta' => $meta,
            'created' => false,
        ];
        $valid = in_array($postType, self::modelPostTypes(), true) && in_array($status, self::POST_STATUSES, true);

        return $valid ? self::previewOk($entry) : self::previewFailed($entry);
    }

    /**
     * Azione component in anteprima: input come in un invio vero, validato contro inputSchema(); poi permitted() e
     * simulate() se l'azione è PreviewableAction. Le password nell'input riportato valgono "***".
     * @param array<string,mixed> $action
     * @return array{entry: array<string,mixed>, failure: array{message: string, errors: array<string,string>}|null}
     */
    private static function previewComponent(FormSubmission $submission, array $action, int $viewerId): array
    {
        $name = self::text($action, 'name');
        $component = Components::instance()->action($name);
        $input = self::componentInput($submission, $action);
        $entry = [
            'type' => 'component',
            'name' => $name,
            'input' => self::hiddenSecrets($submission, $input),
            'ran' => false,
            'schema' => 'ok',
        ];
        if ($component === null) {
            return self::previewFailed($entry);
        }

        $errors = (new JsonSchemaValidator())->validate($input, $component->inputSchema());
        if ($errors !== []) {
            $entry['schema'] = array_map(static function (ValidationError $e): array {
                $error = $e->toArray();
                // Il valore può essere una password: negli errori di anteprima non va riportato.
                unset($error['got']);

                return $error;
            }, $errors);

            return self::previewFailed($entry);
        }

        if (!$component instanceof PreviewableAction) {
            return self::previewOk($entry);
        }

        $context = new ActionContext(
            $submission->config->node,
            (int) $submission->doc,
            $submission->context === null ? 0 : $submission->context->ID,
            $submission->ip,
            $viewerId,
        );
        if (!$component->permitted($input, $context)) {
            return self::previewFailed($entry);
        }
        $result = $component->simulate($input, $context);
        $entry['simulate'] = ['ok' => $result->ok, 'message' => $result->message];
        if ($result->ok) {
            return self::previewOk($entry);
        }

        return self::previewFailed($entry, $result->message, self::fieldErrors($submission, $result->fieldErrors));
    }

    /**
     * Le password non escono nell'anteprima: dove compaiono nell'input riportato valgono "***".
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private static function hiddenSecrets(FormSubmission $submission, array $input): array
    {
        foreach (array_keys($submission->secrets) as $name) {
            if (array_key_exists($name, $input)) {
                $input[$name] = '***';
            }
        }

        return $input;
    }

    /**
     * Guasto interno: nessun messaggio per il visitatore, solo il dettaglio.
     * @return array{detail:string, message:string, errors:array<string,string>}|null
     */
    private static function internal(?string $error): ?array
    {
        return $error === null ? null : ['detail' => $error, 'message' => '', 'errors' => []];
    }

    private static function registerType(): void
    {
        if (post_type_exists(self::SUBMISSION_TYPE)) {
            return;
        }
        register_post_type(self::SUBMISSION_TYPE, [
            'labels' => [
                'name' => __('Form submissions', 'nucleo'),
                'singular_name' => __('Form submission', 'nucleo'),
            ],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => false,
            'supports' => ['title'],
            'map_meta_cap' => true,
            'capabilities' => [
                'create_posts' => 'manage_options',
                'edit_posts' => 'manage_options',
                'edit_others_posts' => 'manage_options',
                'publish_posts' => 'manage_options',
                'read_private_posts' => 'manage_options',
                'delete_posts' => 'manage_options',
            ],
            'rewrite' => false,
            'query_var' => false,
            'has_archive' => false,
            'exclude_from_search' => true,
        ]);
    }

    /**
     * @param array<string,mixed> $action
     * @return string|null dettaglio dell'errore, null se l'azione è riuscita
     */
    private static function execute(FormSubmission $submission, array $action): ?string
    {
        return match ($action['type'] ?? null) {
            'save' => self::save($submission),
            'email' => self::email($submission, $action),
            'webhook' => self::webhook($submission, $action),
            'create-post' => self::createPost($submission, $action),
            default => 'unknown action type',
        };
    }

    /**
     * Azione component (livello 4): input validato contro inputSchema(), poi permitted(), poi run().
     * @param array<string,mixed> $action
     * @return array{detail:string, message:string, errors:array<string,string>}|null null se l'azione è riuscita
     */
    private static function component(FormSubmission $submission, array $action): ?array
    {
        $name = self::text($action, 'name');
        $component = Components::instance()->action($name);
        if ($component === null) {
            return self::internal('component action not registered');
        }

        $input = self::componentInput($submission, $action);
        $errors = (new JsonSchemaValidator())->validate($input, $component->inputSchema());
        if ($errors !== []) {
            // L'errore finisce nel log e nel dettaglio per gli amministratori: il valore di una password non va mostrato.
            $secret = array_map(static fn (string $name): string => '/' . $name, array_keys($submission->secrets));

            return self::internal((string) wp_json_encode(array_map(static function (ValidationError $e) use ($secret): array {
                $error = $e->toArray();
                $path = (string) ($error['path'] ?? '');
                foreach ($secret as $prefix) {
                    if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                        unset($error['got']);
                    }
                }

                return $error;
            }, $errors)));
        }

        $context = new ActionContext(
            $submission->config->node,
            (int) $submission->doc,
            $submission->context === null ? 0 : $submission->context->ID,
            $submission->ip,
            get_current_user_id(),
        );
        if (!$component->permitted($input, $context)) {
            return self::internal('component action not permitted');
        }
        $result = $component->run($input, $context);
        if ($result->ok) {
            return null;
        }

        // Il messaggio e gli errori per campo sono per il visitatore; il dettaglio resta per chi amministra.
        return [
            'detail' => $result->message !== '' ? $result->message : 'component action failed',
            'message' => $result->message,
            'errors' => self::fieldErrors($submission, $result->fieldErrors),
        ];
    }

    /**
     * Errori per campo dell'azione che riguardano solo i campi visibili del modulo (non hidden né context), con messaggio di testo.
     * @param array<string,mixed> $errors
     * @return array<string,string>
     */
    private static function fieldErrors(FormSubmission $submission, array $errors): array
    {
        $visible = [];
        foreach ($submission->config->fields as $field) {
            if (!in_array($field['type'], ['hidden', 'context'], true)) {
                $visible[(string) $field['name']] = true;
            }
        }
        $kept = [];
        foreach ($errors as $name => $message) {
            if (is_string($message) && isset($visible[(string) $name])) {
                $kept[(string) $name] = $message;
            }
        }

        return $kept;
    }

    /**
     * Con action.input: le stringhe passano da fill(). Senza input: tutti i valori dei campi e le password.
     * @param array<string,mixed> $action
     * @return array<string,mixed>
     */
    private static function componentInput(FormSubmission $submission, array $action): array
    {
        if (!isset($action['input']) || !is_array($action['input'])) {
            return array_merge($submission->values, $submission->secrets);
        }
        $input = [];
        foreach ($action['input'] as $key => $template) {
            $input[(string) $key] = is_string($template) ? $submission->fill($template) : $template;
        }

        return $input;
    }

    private static function save(FormSubmission $submission): ?string
    {
        $meta = [
            self::META_FORM => self::formKey($submission),
            self::META_DATA => $submission->values,
            self::META_CONTEXT => $submission->context === null ? 0 : $submission->context->ID,
        ];
        if ($submission->consents !== []) {
            $meta[self::META_CONSENTS] = (string) wp_json_encode($submission->consents);
        }
        $id = wp_insert_post([
            'post_type' => self::SUBMISSION_TYPE,
            'post_status' => 'private',
            'post_title' => $submission->config->node . ' – ' . current_time('Y-m-d H:i:s'),
            'meta_input' => $meta,
        ], true);
        if (is_wp_error($id)) {
            return $id->get_error_message();
        }
        if ($submission->files === []) {
            return null;
        }
        // File allegati all'invio privato: senza tutti gli allegati l'invio non resta.
        $attached = FormFiles::attach($submission->files, $id);
        if ($attached === null) {
            wp_delete_post($id, true);

            return 'form files not attached';
        }
        update_post_meta($id, self::META_FILES, $attached);

        return null;
    }

    /** @param array<string,mixed> $action */
    private static function email(FormSubmission $submission, array $action): ?string
    {
        // Senza "to" il destinatario è l'amministratore del sito.
        $ref = self::text($action, 'to');
        $to = self::recipient($submission, $ref === '' ? 'admin' : $ref);
        if ($to === null) {
            return 'invalid recipient';
        }
        $headers = ['Content-Type: text/plain; charset=UTF-8'];
        // I file vanno solo a destinatari scelti da chi configura il modulo, mai a un indirizzo scritto dal visitatore
        // (field:<nome>): il modulo non diventa un modo per spedire allegati a chiunque. attachFiles false li toglie.
        $attachments = !str_starts_with($ref, 'field:') && ($action['attachFiles'] ?? true) !== false
            ? FormFiles::paths($submission->files)
            : [];
        $replyTo = self::fieldEmail($submission, self::text($action, 'replyTo'));
        if ($replyTo !== null) {
            $headers[] = 'Reply-To: ' . $replyTo;
        }
        $sent = DevMail::send(
            $to,
            self::oneLine($submission->fill(self::text($action, 'subject'))),
            $submission->fill(self::text($action, 'body')),
            $headers,
            $attachments,
        );

        return $sent ? null : 'wp_mail did not send the message';
    }

    /** @param array<string,mixed> $action */
    private static function webhook(FormSubmission $submission, array $action): ?string
    {
        $url = self::text($action, 'url');
        $guard = new UrlGuard([HostResolver::class, 'resolve']);
        if (!$guard->isSafePublicUrl($url)) {
            return 'unsafe webhook URL';
        }
        // IP fissato e nessun redirect: il webhook arriva solo all'host verificato.
        $response = PinnedHttp::request('POST', $url, [
            'timeout' => 5,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => (string) wp_json_encode([
                'form' => self::formKey($submission),
                'fields' => $submission->values,
                'context' => $submission->context === null ? null : $submission->context->ID,
            ]),
        ], $guard);
        if (is_wp_error($response)) {
            return $response->get_error_message();
        }
        $code = (int) wp_remote_retrieve_response_code($response);

        return $code >= 400 ? 'HTTP status ' . $code : null;
    }

    /** @param array<string,mixed> $action */
    private static function createPost(FormSubmission $submission, array $action): ?string
    {
        $postType = self::text($action, 'postType');
        $status = self::text($action, 'status');
        if (!in_array($postType, self::modelPostTypes(), true)) {
            return 'post type not in the model';
        }
        if (!in_array($status, self::POST_STATUSES, true)) {
            return 'status not allowed';
        }
        $id = wp_insert_post([
            'post_type' => $postType,
            'post_status' => $status,
            'post_title' => $submission->fill(self::text($action, 'title')),
        ], true);
        if (is_wp_error($id)) {
            return $id->get_error_message();
        }

        // File allegati al post creato; {file:<campo>} nei campi del modello diventa l'id (o gli id, separati da virgola).
        $tokens = [];
        if ($submission->files !== []) {
            $attached = FormFiles::attach($submission->files, $id);
            if ($attached === null) {
                wp_delete_post($id, true);

                return 'form files not attached';
            }
            foreach ($attached as $name => $ids) {
                $tokens['file:' . $name] = implode(',', $ids);
            }
        }

        $values = [];
        $fields = $action['fields'] ?? [];
        if (is_array($fields)) {
            foreach ($fields as $key => $template) {
                if (is_string($key) && is_string($template)) {
                    $values[$key] = $submission->fill($template, $tokens);
                }
            }
        }
        if ($values === []) {
            return null;
        }
        $result = FieldValues::set('post', $id, $values);
        if ($result['ok']) {
            return null;
        }
        // Campi non validi: niente contenuto a metà, allegati compresi.
        foreach (get_children(['post_parent' => $id, 'post_type' => 'attachment', 'fields' => 'ids']) as $child) {
            wp_delete_attachment((int) $child, true);
        }
        wp_delete_post($id, true);

        return (string) wp_json_encode($result['errors'] ?? []);
    }

    /** Destinatario: admin, field:<nome> (email valida del campo) o indirizzo letterale. */
    private static function recipient(FormSubmission $submission, string $to): ?string
    {
        if ($to === '') {
            return null;
        }
        if ($to === 'admin') {
            $admin = (string) get_option('admin_email');

            return is_email($admin) !== false ? $admin : null;
        }
        if (str_starts_with($to, 'field:')) {
            return self::fieldEmail($submission, $to);
        }

        return is_email($to) !== false ? $to : null;
    }

    /** Valore di un campo "field:<nome>" se è un'email valida, altrimenti null. */
    private static function fieldEmail(FormSubmission $submission, string $ref): ?string
    {
        if (!str_starts_with($ref, 'field:')) {
            return null;
        }
        $value = $submission->values[substr($ref, 6)] ?? null;

        return is_string($value) && is_email($value) !== false ? $value : null;
    }

    /** @return list<string> */
    private static function modelPostTypes(): array
    {
        return array_column(ModelRepository::model()['postTypes'], 'slug');
    }

    /** @param array<string,mixed> $action */
    private static function text(array $action, string $key): string
    {
        $value = $action[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    private static function formKey(FormSubmission $submission): string
    {
        return $submission->doc . ':' . $submission->config->node;
    }

    /** Oggetto della mail su una riga sola. */
    private static function oneLine(string $text): string
    {
        return trim(str_replace(["\r", "\n"], ' ', $text));
    }
}
