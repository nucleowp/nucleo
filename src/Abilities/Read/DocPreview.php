<?php

declare(strict_types=1);

namespace Nucleo\Abilities\Read;

defined('ABSPATH') || exit;

use Nucleo\Abilities\AbilityDefinition;
use Nucleo\Abilities\Preview;
use Nucleo\Forms\FormPreview;
use Nucleo\Runtime\Persona;
use Nucleo\Runtime\Viewer;
use Nucleo\Services;
use Nucleo\Storage\AuditLog;

/** nucleo/doc-preview: compila un documento (o uno salvato) senza salvare. Restituisce html e css. */
final class DocPreview implements AbilityDefinition
{
    public function name(): string
    {
        return 'nucleo/doc-preview';
    }

    public function args(): array
    {
        return [
            'label' => __('Document preview', 'nucleo'),
            'description' => 'Compiles a document without saving it and returns HTML and CSS. Accepts document or postId. With contextPostId the dynamic slots (woo/*, bindings) are filled as on the page of that post: use it to see a product layout on a real product. With viewAs the page is compiled as that visitor (anonymous, role:<slug> or user:<id> of a test user marked by an administrator): the result adds viewAs and formSnapshot, and the preview link opens as that visitor. It does not check schema or quality: use nucleo/doc-validate before saving, nucleo/quality-check after.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'document' => ['type' => 'object', 'description' => 'Nucleo document to compile.'],
                    'postId' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Saved document to compile.'],
                    'contextPostId' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Post whose page fills the dynamic slots, for example a product id from content-list with type "product". Without it the slots stay empty.'],
                    'viewAs' => ['type' => 'string', 'pattern' => Persona::PATTERN, 'description' => 'Point of view: "anonymous", "role:<slug>" (a role without data) or "user:<id>" (a test user marked as such). Without it the preview is shown to the requester.'],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'required' => ['ok'],
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    'html' => ['type' => 'string'],
                    'css' => ['type' => 'string'],
                    'previewUrl' => ['type' => 'string', 'description' => 'Signed link, valid 30 minutes, to open the document in a browser (saved or passed as document).'],
                    'viewAs' => ['type' => 'object', 'description' => 'Point of view used for the preview (only with viewAs).'],
                    'formSnapshot' => ['type' => 'string', 'description' => 'Snapshot of the forms rendered for viewAs, for form tests (only with viewAs).'],
                    'error' => ['type' => 'object'],
                ],
            ],
            'meta' => [
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ];
    }

    public function execute(array $input): array|\WP_Error
    {
        $document = $input['document'] ?? null;
        $postId = $input['postId'] ?? null;
        if (($document === null) === ($postId === null)) {
            return new \WP_Error('invalid_input', __('Provide either document or postId.', 'nucleo'));
        }

        if ($postId !== null) {
            if (!is_int($postId)) {
                return new \WP_Error('invalid_input', __('postId must be an integer.', 'nucleo'));
            }
            $found = Services::documents()->get($postId);
            if ($found === null) {
                /* translators: %d: post ID of the requested document. */
                return ['ok' => false, 'error' => ['code' => 'not_found', 'message' => sprintf(__('Document not found: %d.', 'nucleo'), $postId)]];
            }
            $document = $found['document'];
        }

        if (!is_array($document)) {
            return new \WP_Error('invalid_input', __('The "document" field must be an object.', 'nucleo'));
        }
        $context = $input['contextPostId'] ?? 0;
        if (!is_int($context) || ($context !== 0 && get_post($context) === null)) {
            return new \WP_Error('invalid_input', __('contextPostId must be the id of an existing post.', 'nucleo'));
        }

        $persona = null;
        if (isset($input['viewAs'])) {
            $persona = is_string($input['viewAs']) ? Persona::parse($input['viewAs']) : null;
            if ($persona === null) {
                return new \WP_Error('invalid_input', __('viewAs must be "anonymous", "role:<slug>" or "user:<id>".', 'nucleo'));
            }
            $allowed = Viewer::allowed($persona, get_current_user_id());
            if ($allowed !== true) {
                /* translators: %s: error code, for example unknown_role or not_persona. */
                return new \WP_Error('nucleo_view_as_denied', sprintf(__('Preview as this visitor is not allowed (%s).', 'nucleo'), $allowed), ['status' => 403]);
            }
        }

        $doc = is_int($postId) ? $postId : 0;
        $result = Preview::render($document, false, $doc, $context, $persona);
        if ($persona !== null) {
            AuditLog::record('nucleo/doc-preview', $doc, ($result['ok'] ?? false) === true, 'viewAs ' . $persona->toString());
            $result['viewAs'] = $persona->describe();
            // Senza compilazione riuscita nessuno snapshot: il campo manca e resta l'errore vero.
            $snapshot = FormPreview::lastSnapshot();
            if ($snapshot !== null) {
                $result['formSnapshot'] = $snapshot;
            }
        }
        if (($result['ok'] ?? false) === true) {
            if (is_int($postId) && $context === 0) {
                $result['previewUrl'] = Preview::signedUrl(Preview::issue($postId, 1800, $persona), $postId);
            } else {
                // Senza post, o con gli slot riempiti su un altro post: html e css restano nel transient per 30 minuti.
                $token = Preview::issue(0, 1800, $persona);
                Preview::store($token, $result['html'], $result['css'], 1800, Preview::lastScripts());
                $result['previewUrl'] = Preview::signedUrl($token, 0);
            }
        }

        return $result;
    }

    public function permitted(array $input): bool
    {
        // Gli slot riempiti su contextPostId leggono i suoi campi, anche meta protetti e campi di post con password:
        // serve lo stesso permesso dell'anteprima di quel post.
        if (isset($input['contextPostId']) && (!is_int($input['contextPostId']) || !current_user_can('edit_post', $input['contextPostId']))) {
            return false;
        }
        if (isset($input['postId'])) {
            return is_int($input['postId']) && current_user_can('edit_post', $input['postId']);
        }

        return current_user_can('edit_posts');
    }
}
