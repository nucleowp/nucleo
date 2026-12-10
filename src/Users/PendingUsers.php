<?php

declare(strict_types=1);

namespace Nucleo\Users;

use Nucleo\Forms\DevMail;

defined('ABSPATH') || exit;

/**
 * Utenti registrati con approvazione (ADR-013): nessun ruolo e il ruolo atteso nel meta META. L'accesso è rifiutato
 * dopo il controllo della password; si approva da Utenti in wp-admin.
 */
final class PendingUsers
{
    public const META = '_nucleo_pending_role';
    /** Testi e pagina di accesso della mail di approvazione, salvati alla registrazione dal modulo. */
    public const MAIL_META = '_nucleo_registration';
    /** Codice del WP_Error restituito al posto dell'utente in attesa. */
    public const ERROR = 'nucleo_pending';

    /**
     * Solo admin: azione di riga, vista «In attesa», admin-post e avviso. Il filtro authenticate e set_user_role
     * li aggancia Plugin::boot su ogni richiesta.
     */
    public static function register(): void
    {
        if (!is_admin()) {
            return;
        }
        add_filter('user_row_actions', [self::class, 'rowAction'], 10, 2);
        add_filter('views_users', [self::class, 'pendingView']);
        add_action('pre_get_users', [self::class, 'filterPending']);
        add_action('admin_post_nucleo_approve_user', [self::class, 'approveFromAdmin']);
        add_action('admin_notices', [self::class, 'approvalNotice']);
    }

    /** Filtro authenticate (priorità 99): un WP_User in attesa diventa WP_Error(ERROR). */
    public static function authenticate(mixed $user): mixed
    {
        // Prima l'attivazione: un account con password non ancora attivato non arriva all'approvazione.
        $user = UserActivation::authenticate($user);
        if ($user instanceof \WP_User && self::isPending($user->ID)) {
            return new \WP_Error(self::ERROR, __('Your account is waiting for approval.', 'nucleo'));
        }

        return $user;
    }

    /** Assegna il ruolo atteso (se ancora RolePolicy::allowed), toglie il meta e avvisa l'utente per email. */
    public static function approve(int $userId): bool
    {
        if (!self::isPending($userId)) {
            return false;
        }
        $role = (string) get_user_meta($userId, self::META, true);
        if (!RolePolicy::allowed($role)) {
            return false;
        }
        $user = get_userdata($userId);
        if (!$user instanceof \WP_User) {
            return false;
        }

        $user->set_role($role);
        delete_user_meta($userId, self::META);
        // Testi e pagina di accesso del modulo che ha registrato l'utente (ADR-014); senza, quelli di serie.
        $mail = get_user_meta($userId, self::MAIL_META, true);
        $mail = is_array($mail) ? $mail : [];
        delete_user_meta($userId, self::MAIL_META);
        $link = is_string($mail['loginUrl'] ?? null) && $mail['loginUrl'] !== '' ? $mail['loginUrl'] : wp_login_url();
        $subject = is_string($mail['subject'] ?? null) && $mail['subject'] !== '' ? $mail['subject'] : __('Your account has been approved', 'nucleo');
        $subject = MailText::render($subject, $userId);
        $body = is_string($mail['body'] ?? null) && $mail['body'] !== ''
            ? MailText::render($mail['body'], $userId, ['link' => $link])
            : sprintf(
                /* translators: %s: login page URL */
                __("Your account has been approved. You can now log in here: %s", 'nucleo'),
                $link
            );
        DevMail::send($user->user_email, $subject, $body, ['Content-Type: text/plain; charset=UTF-8']);

        return true;
    }

    public static function isPending(int $userId): bool
    {
        $role = get_user_meta($userId, self::META, true);

        return is_string($role) && $role !== '';
    }

    /** Azione «Approva» nella riga dell'utente, solo per chi è in attesa. */
    public static function rowAction(mixed $actions, mixed $user): mixed
    {
        if (!$user instanceof \WP_User || !is_array($actions)) {
            return $actions;
        }
        if (!self::isPending($user->ID) || !current_user_can('promote_user', $user->ID)) {
            return $actions;
        }
        $url = wp_nonce_url(
            add_query_arg(
                ['action' => 'nucleo_approve_user', 'user' => $user->ID],
                admin_url('admin-post.php')
            ),
            'nucleo_approve_user_' . $user->ID
        );
        $actions['nucleo_approve'] = sprintf(
            '<a href="%s">%s</a>',
            esc_url($url),
            esc_html__('Approve', 'nucleo')
        );

        return $actions;
    }

    /** Vista «In attesa» nell'elenco utenti, solo se ce ne sono. */
    public static function pendingView(mixed $views): mixed
    {
        if (!is_array($views)) {
            return $views;
        }
        $count = count(get_users([
            'fields' => 'ids',
            'meta_query' => [['key' => self::META, 'compare' => 'EXISTS']],
        ]));
        if ($count === 0) {
            return $views;
        }
        $views['nucleo_pending'] = sprintf(
            '<a href="%s">%s</a>',
            esc_url(admin_url('users.php?nucleo_pending=1')),
            esc_html(sprintf(
                /* translators: %d: number of users waiting for approval */
                __('Pending approval (%d)', 'nucleo'),
                $count
            ))
        );

        return $views;
    }

    /** Con nucleo_pending=1 nell'elenco utenti restano solo quelli in attesa. */
    public static function filterPending(mixed $query): void
    {
        // Solo un filtro dell'elenco, già protetto da list_users: nessun dato cambia.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($query instanceof \WP_User_Query && isset($_GET['nucleo_pending'])) {
            $query->set('meta_query', [['key' => self::META, 'compare' => 'EXISTS']]);
        }
    }

    /** Un ruolo assegnato a mano dall'amministratore chiude l'attesa. */
    public static function roleAssigned(mixed $userId, mixed $role): void
    {
        if (is_string($role) && $role !== '') {
            delete_user_meta((int) $userId, self::META);
        }
    }

    /** admin-post nucleo_approve_user: nonce e capacità, poi approvazione e ritorno all'elenco. */
    public static function approveFromAdmin(): void
    {
        $userId = absint($_GET['user'] ?? 0);
        $nonce = sanitize_text_field(wp_unslash((string) ($_GET['_wpnonce'] ?? '')));
        if (
            !wp_verify_nonce($nonce, 'nucleo_approve_user_' . $userId)
            || !current_user_can('promote_user', $userId)
        ) {
            wp_die(esc_html__('You are not allowed to approve this user.', 'nucleo'), '', ['response' => 403]);
        }
        $approved = self::approve($userId);
        wp_safe_redirect(add_query_arg('nucleo_approved', $approved ? '1' : '0', admin_url('users.php')));
        exit;
    }

    /** Avviso dopo admin-post: esito dell'approvazione (nucleo_approved=1 o 0). */
    public static function approvalNotice(): void
    {
        // Solo un avviso di esito, nessun dato cambia.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $result = isset($_GET['nucleo_approved']) ? sanitize_text_field(wp_unslash((string) $_GET['nucleo_approved'])) : '';
        if ($result === '1') {
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html__('The user has been approved.', 'nucleo')
            );
        } elseif ($result === '0') {
            printf(
                '<div class="notice notice-error is-dismissible"><p>%s</p></div>',
                esc_html__('The user could not be approved: the role waiting for them has capabilities beyond reading.', 'nucleo')
            );
        }
    }
}
