<?php

declare(strict_types=1);

namespace Nucleo\Media;

defined('ABSPATH') || exit;

/**
 * Salva un file nella libreria media: limite di dimensione, tipo reale del contenuto, testo alternativo.
 * Le immagini si riconoscono dal contenuto; i documenti dall'estensione, verificata da WordPress sul contenuto.
 */
final class ImageSaver
{
    /** Limite minimo e massimo: tra i due vale il limite di caricamento del sito (wp_max_upload_size). */
    private const MIN_BYTES = 10 * 1024 * 1024;

    /** MIME ammessi, con l'estensione del file da salvare. */
    public const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/avif' => 'avif',
    ];

    /** Estensioni dei documenti ammessi (campo file dei contenuti): WordPress ne verifica il tipo reale. */
    public const DOCUMENTS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'csv', 'txt', 'zip'];

    /** Estensione di documento ammessa dal nome del file, in minuscolo; null se non è un documento ammesso. */
    public static function documentExt(string $fileName): ?string
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return in_array($ext, self::DOCUMENTS, true) ? $ext : null;
    }

    /** Dimensione massima di un file: il limite di caricamento del sito, tra 10 MB e la policy media.maxSize (di serie 64 MB). */
    public static function maxBytes(): int
    {
        $site = function_exists('wp_max_upload_size') ? (int) wp_max_upload_size() : 0;

        return max(self::MIN_BYTES, min(\Nucleo\Policy\Policies::get('media.maxSize') * 1024 * 1024, $site));
    }

    /**
     * Salva il contenuto come allegato. $name è il nome senza estensione: per un'immagine l'estensione viene dal tipo reale.
     * $documentExt: estensione di documento (documentExt()) se il contenuto non è un'immagine.
     * @return array<string,mixed> ok, id, url, width e height (solo immagini) oppure error
     */
    public static function save(string $body, string $name, string $alt, ?string $title, ?string $documentExt = null): array
    {
        $prepared = self::prepare($body, $name, $documentExt);
        if ($prepared['ok'] !== true) {
            return $prepared;
        }
        ['tmp' => $tmp, 'fileName' => $fileName, 'info' => $info] = $prepared;
        $postData = $title !== null && $title !== '' ? ['post_title' => sanitize_text_field($title)] : [];

        $id = media_handle_sideload(['name' => $fileName, 'tmp_name' => $tmp], 0, null, $postData);
        wp_delete_file($tmp);
        if (is_wp_error($id)) {
            return self::failure('download_failed', sprintf(/* translators: %s: error message from the media library */ __('Saving to the media library failed: %s', 'nucleo'), $id->get_error_message()));
        }

        if (!is_array($info)) {
            return ['ok' => true, 'id' => $id, 'url' => (string) wp_get_attachment_url($id)];
        }

        update_post_meta($id, '_wp_attachment_image_alt', sanitize_text_field($alt));

        return [
            'ok' => true,
            'id' => $id,
            'url' => (string) wp_get_attachment_url($id),
            'width' => (int) $info[0],
            'height' => (int) $info[1],
        ];
    }

    /**
     * Gli stessi controlli di save() senza toccare la libreria: per il dry-run. Il file temporaneo si cancella subito.
     * @return array{ok:true,fileName:string}|array{ok:false,error:array{code:string,message:string}}
     */
    public static function check(string $body, string $name, ?string $documentExt = null): array
    {
        $prepared = self::prepare($body, $name, $documentExt);
        if ($prepared['ok'] !== true) {
            return $prepared;
        }
        wp_delete_file($prepared['tmp']);

        return ['ok' => true, 'fileName' => $prepared['fileName']];
    }

    /**
     * Parte comune di save() e check(): dimensione, tipo reale, estensione ammessa dal sito. Senza errori il contenuto
     * è in un file temporaneo che il chiamante cancella. info: dati di getimagesizefromstring, null per un documento.
     * @return array{ok:true,tmp:string,fileName:string,info:?array<int|string,mixed>}|array{ok:false,error:array{code:string,message:string}}
     */
    private static function prepare(string $body, string $name, ?string $documentExt): array
    {
        // Il limite di WordPress tronca in silenzio: un corpo che arriva al limite è considerato troppo grande.
        $max = self::maxBytes();
        if ($body === '' || strlen($body) >= $max) {
            /* translators: %d: maximum file size in MB. */
            return self::failure('download_failed', sprintf(__('File is empty or over %d MB.', 'nucleo'), intdiv($max, 1024 * 1024)));
        }

        // Si controlla il contenuto reale, non l'header Content-Type dichiarato dal server.
        $info = getimagesizefromstring($body);
        $mime = is_array($info) ? $info['mime'] : '';
        $image = is_array($info) && isset(self::TYPES[$mime]);
        $ext = $image ? self::TYPES[$mime] : ($documentExt !== null && in_array($documentExt, self::DOCUMENTS, true) ? $documentExt : null);
        if ($ext === null) {
            return self::failure('unsupported_type', self::unsupportedMessage());
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        $tmp = wp_tempnam('nucleo-media');
        if ($tmp === false || file_put_contents($tmp, $body) === false) {
            return self::failure('download_failed', __('Unable to save the temporary file.', 'nucleo'));
        }

        $base = sanitize_file_name($name);
        $fileName = ($base !== '' ? $base : ($image ? 'image' : 'file')) . '.' . $ext;
        // Documento: WordPress confronta il tipo reale del contenuto con l'estensione e con i tipi ammessi sul sito.
        if (!$image && wp_check_filetype_and_ext($tmp, $fileName)['ext'] === false) {
            wp_delete_file($tmp);

            return self::failure('unsupported_type', self::unsupportedMessage());
        }

        return ['ok' => true, 'tmp' => $tmp, 'fileName' => $fileName, 'info' => $image && is_array($info) ? $info : null];
    }

    public static function unsupportedMessage(): string
    {
        return sprintf(/* translators: %s: list of document extensions, e.g. pdf, docx. */ __('The content is not a jpeg, png, webp, gif or avif image, nor a document of an allowed type (%s) whose content matches its extension.', 'nucleo'), implode(', ', self::DOCUMENTS));
    }

    /** @return array{ok:false,error:array{code:string,message:string}} */
    private static function failure(string $code, string $message): array
    {
        return ['ok' => false, 'error' => ['code' => $code, 'message' => $message]];
    }
}
