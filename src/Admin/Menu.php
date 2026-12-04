<?php

declare(strict_types=1);

namespace Nucleo\Admin;

defined('ABSPATH') || exit;

/**
 * Menu Nucleo di primo livello: una voce per pagina, con il contatore della qualità.
 * Le pagine React le monta AdminApp; Agenti e Licenza restano pagine PHP.
 */
final class Menu
{
    public const BADGE_TRANSIENT = 'nucleo_quality_badge';

    private const TOP = 'nucleo';
    private const POSITION = 61;

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'addPages'], 9);
        add_action('admin_enqueue_scripts', [self::class, 'menuStyles']);
    }

    /**
     * Le pagine del menu, nell'ordine di Registry: [slug, titolo, capability, pro].
     *
     * @return list<array{0: string, 1: string, 2: string, 3: bool}>
     */
    public static function pages(): array
    {
        $pages = [];
        foreach (Registry::items() as $slug => $rule) {
            $pages[] = [$slug, $rule['label'], $rule['cap'], $rule['edition'] === 'pro'];
        }

        return $pages;
    }

    public static function addPages(): void
    {
        add_menu_page(
            __('Nucleo AI', 'nucleo'),
            __('Nucleo AI', 'nucleo'),
            'edit_posts',
            self::TOP,
            [AdminApp::class, 'render'],
            self::icon(),
            self::POSITION
        );

        $quality = (int) get_transient(self::BADGE_TRANSIENT);
        $caps = array_map(static fn (array $rule): string => $rule['cap'], Registry::items());
        // Access::nav() ha già tolto le voci nascoste: WordPress mostra solo quelle consentite all'utente.
        foreach (Access::nav() as $item) {
            $slug = $item['slug'];
            $label = $item['label'];
            if ($slug === 'nucleo-quality' && $quality > 0 && current_user_can('edit_others_posts')) {
                $label .= ' <span class="nc-menu-badge">' . $quality . '</span>';
            }
            add_submenu_page(self::TOP, $item['label'], $label, $caps[$slug], $slug, self::callback($slug));
        }
    }

    /**
     * Stili delle etichette nel menu (contatore della qualità) e delle notice Nucleo fuori dal wrapper:
     * assets/admin/menu.css su ogni schermata di amministrazione, perché il menu e le notice compaiono ovunque.
     */
    public static function menuStyles(): void
    {
        $file = 'assets/admin/menu.css';
        wp_enqueue_style('nucleo-admin-menu', plugin_dir_url(NUCLEO_FILE) . $file, [], Editor::assetVersion($file));
    }

    private static function callback(string $slug): callable
    {
        if ($slug === 'nucleo-agents') {
            return [AgentsPage::class, 'render'];
        }

        return [AdminApp::class, 'render'];
    }

    /**
     * Icona monocromatica 20x20 per il menu, in data URI: il marchio a bolle (store/assets/icons/marchio),
     * con gli anelli resi come riempimenti pari-dispari. WordPress ricolora solo fill, non stroke.
     */
    private static function icon(): string
    {
        $ring = static fn (float $cx, float $cy, float $r): string => sprintf(
            '<path fill="currentColor" fill-rule="evenodd" d="M%1$s %2$sa%3$s %3$s 0 1 0 %4$s 0a%3$s %3$s 0 1 0 -%4$s 0Z'
            . 'M%5$s %2$sa%6$s %6$s 0 1 0 %7$s 0a%6$s %6$s 0 1 0 -%7$s 0Z"/>',
            $cx - $r - 1,
            $cy,
            $r + 1,
            2 * ($r + 1),
            $cx - $r + 1,
            $r - 1,
            2 * ($r - 1)
        );
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24">'
            . $ring(8.95, 13.75, 6.5) . $ring(17.55, 7.75, 4.0) . $ring(17.5, 16.85, 2.6) . '</svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
