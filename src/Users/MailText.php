<?php

declare(strict_types=1);

namespace Nucleo\Users;

defined('ABSPATH') || exit;

/**
 * Segnaposto delle mail dei user.*: {site}, {login}, {lostpassword}, {user.first_name}, {user.last_name},
 * {user.display_name}, {user.email}, {user.login} letti all'invio, e le chiavi di $vars (es. {link}). Il segnaposto
 * ignoto resta com'è; {field:<nome>} lo risolve FormSubmission::fill prima che il testo sia salvato.
 */
final class MailText
{
    /** @param array<string,string> $vars */
    public static function render(string $text, int $userId, array $vars = []): string
    {
        $user = get_userdata($userId);
        $user = $user instanceof \WP_User ? $user : null;
        $tokens = [
            'site' => (string) get_bloginfo('name'),
            'login' => UserPages::url('login') ?? wp_login_url(),
            'lostpassword' => UserPages::url('lostPassword') ?? wp_lostpassword_url(),
            'user.first_name' => (string) $user?->first_name,
            'user.last_name' => (string) $user?->last_name,
            'user.display_name' => (string) $user?->display_name,
            'user.email' => (string) $user?->user_email,
            'user.login' => (string) $user?->user_login,
        ];
        foreach ($vars as $key => $value) {
            $tokens[$key] = $value;
        }

        // Una sola passata: i valori inseriti non vengono riletti come segnaposto.
        return (string) preg_replace_callback(
            '/\{([^{}]+)\}/',
            static fn (array $match): string => $tokens[$match[1]] ?? $match[0],
            $text,
        );
    }
}
