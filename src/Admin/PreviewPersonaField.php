<?php

declare(strict_types=1);

namespace Nucleo\Admin;

defined('ABSPATH') || exit;

use Nucleo\Runtime\Viewer;

/**
 * Casella "utente di prova" nel profilo utente: segna l'utente come punto di vista per l'anteprima (Runtime\Viewer).
 * Solo chi può modificare gli utenti la vede e la salva; WordPress ha già verificato il nonce di aggiornamento.
 */
final class PreviewPersonaField
{
    public const FIELD = 'nucleo_preview_persona';

    public static function register(): void
    {
        add_action('show_user_profile', [self::class, 'render']);
        add_action('edit_user_profile', [self::class, 'render']);
        add_action('personal_options_update', [self::class, 'save']);
        add_action('edit_user_profile_update', [self::class, 'save']);
    }

    public static function render(\WP_User $user): void
    {
        if (!current_user_can('edit_users') || !current_user_can('edit_user', $user->ID)) {
            return;
        }
        $marked = get_user_meta($user->ID, Viewer::PERSONA_META, true) === '1';
        ?>
        <h2><?php esc_html_e('Nucleo: preview as visitor', 'nucleo'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Test user', 'nucleo'); ?></th>
                <td>
                    <label for="<?php echo esc_attr(self::FIELD); ?>">
                        <input type="checkbox" name="<?php echo esc_attr(self::FIELD); ?>" id="<?php echo esc_attr(self::FIELD); ?>" value="1" <?php checked($marked); ?>>
                        <?php esc_html_e('Allow previews as this user (roles, data and forms as them)', 'nucleo'); ?>
                    </label>
                </td>
            </tr>
        </table>
        <?php
    }

    public static function save(int $userId): void
    {
        if (!current_user_can('edit_users') || !current_user_can('edit_user', $userId)) {
            return;
        }
        // Nonce del modulo del profilo di WordPress (user-edit.php e profile.php).
        $nonce = isset($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (wp_verify_nonce($nonce, 'update-user_' . $userId) === false) {
            return;
        }
        $value = isset($_POST[self::FIELD]) && sanitize_text_field(wp_unslash($_POST[self::FIELD])) === '1';
        if ($value) {
            update_user_meta($userId, Viewer::PERSONA_META, '1');
        } else {
            delete_user_meta($userId, Viewer::PERSONA_META);
        }
    }
}
