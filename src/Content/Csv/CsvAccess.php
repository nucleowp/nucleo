<?php

declare(strict_types=1);

namespace Nucleo\Content\Csv;

use Nucleo\Content\ContentTypes;

defined('ABSPATH') || exit;

/**
 * Permessi di import ed export CSV per ability e WP-CLI: capability core (import, export) più edit_posts del tipo.
 * CsvJobs non controlla capability: questo controllo va fatto prima di creare un job.
 */
final class CsvAccess
{
    public const IMPORT = 'import';
    public const EXPORT = 'export';

    /** true se l'utente corrente può usare il tipo; altrimenti unknown_type (tipo non gestito da Nucleo) o forbidden. */
    public static function check(string $type, ?string $capability = null): true|\WP_Error
    {
        $object = get_post_type_object($type);
        if (!$object instanceof \WP_Post_Type || !ContentTypes::allowsType($type)) {
            return new \WP_Error('unknown_type', sprintf(
                /* translators: %s: post type slug */
                __('The content type %s is not registered or not managed by Nucleo.', 'nucleo'),
                $type,
            ));
        }
        if (($capability !== null && !current_user_can($capability)) || !current_user_can($object->cap->edit_posts)) {
            return new \WP_Error('forbidden', $capability === null
                ? sprintf(
                    /* translators: %s: post type slug */
                    __('You need permission to edit %s items.', 'nucleo'),
                    $type,
                )
                : sprintf(
                    /* translators: 1: WordPress capability (import or export), 2: post type slug */
                    __('You need the %1$s capability and permission to edit %2$s items.', 'nucleo'),
                    $capability,
                    $type,
                ));
        }

        return true;
    }

    /**
     * Per permission_callback. Un tipo sconosciuto passa se l'utente ha la capability (o edit_posts senza capability),
     * così execute risponde unknown_type invece di un generico permesso negato.
     */
    public static function permitted(mixed $type, ?string $capability = null): bool
    {
        if (!is_string($type) || $type === '') {
            return false;
        }
        $check = self::check($type, $capability);
        if ($check === true) {
            return true;
        }

        return $check->get_error_code() === 'unknown_type' && current_user_can($capability ?? 'edit_posts');
    }
}
