<?php

declare(strict_types=1);

namespace Nucleo\Users;

defined('ABSPATH') || exit;

/**
 * Dove si apre la registrazione (ADR-014), impostazione users.registration di nucleo/settings-set:
 * il valore di serie (MODES[0]) segue users_can_register, "form" apre user.register anche con users_can_register spento.
 */
final class Registration
{
    public const OPTION = 'nucleo_users';
    // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- valore dell'impostazione, non il nome del prodotto.
    public const MODES = ['wordpress', 'form'];

    public static function mode(): string
    {
        $stored = get_option(self::OPTION, []);
        $mode = is_array($stored) ? ($stored['registration'] ?? null) : null;

        return in_array($mode, self::MODES, true) ? $mode : self::MODES[0];
    }

    /** user.register può creare account: mai su multisite. */
    public static function open(): bool
    {
        return !is_multisite() && (self::mode() === 'form' || (bool) get_option('users_can_register'));
    }

    public static function save(string $mode): void
    {
        update_option(self::OPTION, ['registration' => $mode], false);
    }
}
