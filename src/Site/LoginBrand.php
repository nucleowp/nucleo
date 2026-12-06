<?php

declare(strict_types=1);

namespace Nucleo\Site;

defined('ABSPATH') || exit;

use InvalidArgumentException;
use Nucleo\Tokens\TokenSet;

/**
 * Pagina di accesso di WordPress nello stile del sito: logo (o icona) e colore primario dei token.
 * Opzione nucleo_login_brand. Senza opzione i filtri restituiscono il valore ricevuto e non si stampa nulla.
 */
final class LoginBrand
{
    private const OPTION = 'nucleo_login_brand';

    /** Colore CSS ammesso: esadecimale o funzione di colore. Il valore finisce dentro uno <style>. */
    private const COLOR_PATTERN = '/^(?:#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|(?:rgba?|hsla?|oklch|oklab)\([0-9.%, \/-]+\))$/i';

    /** URL del logo ammesso nel CSS: niente virgolette, parentesi o spazi che uscirebbero da url(). */
    private const URL_UNSAFE = '/["\'()\\\\<>\s]/';

    public static function register(): void
    {
        add_action('login_enqueue_scripts', [self::class, 'style']);
        add_filter('login_headerurl', [self::class, 'headerUrl']);
        add_filter('login_headertext', [self::class, 'headerText']);
    }

    public static function enabled(): bool
    {
        return (bool) get_option(self::OPTION, false);
    }

    public static function style(): void
    {
        if (!self::enabled()) {
            return;
        }

        $css = '';
        $logo = self::logoUrl();
        if ($logo !== '') {
            $css .= '.login h1 a{background-image:url("' . $logo . '");background-size:contain;background-position:center;background-repeat:no-repeat;width:auto;height:80px;max-width:100%;}';
        }
        $color = self::primaryColor();
        if ($color !== '') {
            $css .= '.login a{color:' . $color . ';}.login .button-primary{background:' . $color . ';border-color:' . $color . ';box-shadow:none;text-shadow:none;}';
        }
        if ($css === '') {
            return;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS costruito solo da URL e colori già controllati.
        echo '<style id="nucleo-login-brand">' . $css . '</style>';
    }

    public static function headerUrl(string $url): string
    {
        return self::enabled() ? home_url('/') : $url;
    }

    public static function headerText(string $text): string
    {
        // wp-login.php stampa il testo senza escape: il nome del sito passa da esc_html.
        return self::enabled() ? esc_html(get_bloginfo('name')) : $text;
    }

    /** Logo del tema (custom_logo), altrimenti l'icona del sito. Vuoto se non c'è o non è un URL sicuro. */
    private static function logoUrl(): string
    {
        $id = (int) get_theme_mod('custom_logo', 0);
        $url = $id > 0 ? wp_get_attachment_image_url($id, 'full') : false;
        if (!is_string($url) || $url === '') {
            $url = get_site_icon_url(512);
        }
        $url = esc_url($url);

        return $url !== '' && preg_match(self::URL_UNSAFE, $url) !== 1 ? $url : '';
    }

    /** Colore primario dei token, se è un colore CSS valido. Vuoto altrimenti. */
    private static function primaryColor(): string
    {
        $stored = get_option('nucleo_tokens', []);
        try {
            $tokens = TokenSet::fromArray(is_array($stored) ? $stored : []);
        } catch (InvalidArgumentException) {
            $tokens = TokenSet::defaults();
        }
        $color = $tokens->raw('$color.primary');

        return is_string($color) && preg_match(self::COLOR_PATTERN, $color) === 1 ? $color : '';
    }
}
