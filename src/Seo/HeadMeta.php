<?php

declare(strict_types=1);

namespace Nucleo\Seo;

defined('ABSPATH') || exit;

use Nucleo\Expr\Wp\RuntimeContext;
use Nucleo\Integrations\SeoBridge;

/**
 * Title e meta SEO del documento Nucleo sulle pagine singole. Lo chiama Frontend::boot solo se il runtime
 * ha meta.seo. Spento se Yoast o Rank Math sono attivi, perché stampano già i propri tag.
 * Il canonical lo lascia a WordPress.
 */
final class HeadMeta
{
    /** @var array<string,mixed> meta.seo del documento della richiesta corrente, compilato */
    private static array $seo = [];

    /** @var array<string,mixed> espressioni di meta.seo del layout della richiesta corrente */
    private static array $layout = [];

    /** @var array{title:string,description:string,image:string,schema:list<array<string,mixed>>}|null valori della richiesta, calcolati una volta */
    private static ?array $values = null;

    /**
     * @param array<string,mixed> $seo meta.seo compilato del documento
     * @param array<string,mixed> $layout espressioni del layout (SeoMeta::fromLayout)
     */
    public static function register(array $seo, array $layout = []): void
    {
        if (SeoBridge::active() !== null) {
            return;
        }

        self::$seo = $seo;
        self::$layout = $layout;
        self::$values = null;
        add_filter('pre_get_document_title', [self::class, 'documentTitle']);
        add_action('wp_head', [self::class, 'output'], 1);
    }

    /** Title del documento o del layout, altrimenti il valore ricevuto dal filtro. */
    public static function documentTitle(mixed $title): mixed
    {
        $seoTitle = self::values()['title'];
        if ($seoTitle === '') {
            return $title;
        }
        $page = is_singular() ? 0 : (int) get_query_var('paged');
        if ($page >= 2) {
            // Le pagine successive di un archivio non ripetono il title della prima, come in wp_get_document_title().
            // phpcs:ignore WordPress.WP.I18n.MissingArgDomain, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- testo e filtro di WordPress.
            $seoTitle .= ' ' . apply_filters('document_title_separator', '-') . ' ' . sprintf(__('Page %s'), $page);
        }

        // Il filtro salta l'escape di core: il title si ripulisce dai tag e si escapa qui.
        return esc_html(wp_strip_all_tags($seoTitle));
    }

    /** Tag SEO nel head della pagina. */
    public static function output(): void
    {
        $values = self::values();
        $target = self::target();
        $title = $values['title'] !== '' ? $values['title'] : $target['title'];
        $description = $values['description'];
        $image = $values['image'] !== '' ? $values['image'] : self::featuredImage();

        // Ogni valore si escapa nel momento in cui viene stampato.
        if ($description !== '') {
            printf('<meta name="description" content="%s">' . "\n", esc_attr($description));
        }
        printf('<meta property="og:title" content="%s">' . "\n", esc_attr($title));
        if ($description !== '') {
            printf('<meta property="og:description" content="%s">' . "\n", esc_attr($description));
        }
        // Sugli archivi l'indirizzo del canonical, con la pagina corrente.
        $canonical = is_singular() ? '' : Canonical::url();
        $url = $canonical !== '' ? $canonical : $target['url'];
        if ($url !== '') {
            printf('<meta property="og:url" content="%s">' . "\n", esc_url($url));
        }
        echo '<meta property="og:type" content="website">' . "\n";
        if (esc_url($image) !== '') {
            printf('<meta property="og:image" content="%s">' . "\n", esc_url($image));
        }
        if ((self::$seo['noindex'] ?? false) === true) {
            echo '<meta name="robots" content="noindex">' . "\n";
        }
    }

    /**
     * Nome e indirizzo di ciò che la richiesta mostra. Indirizzo vuoto dove non ce n'è uno stabile (ricerca, 404, date).
     *
     * @return array{title:string,url:string}
     */
    public static function target(): array
    {
        $object = get_queried_object();
        if ($object instanceof \WP_Post) {
            return ['title' => get_the_title($object), 'url' => (string) get_permalink($object)];
        }
        if ($object instanceof \WP_Term) {
            $url = get_term_link($object);

            return ['title' => $object->name, 'url' => is_string($url) ? $url : ''];
        }
        if ($object instanceof \WP_User) {
            return ['title' => $object->display_name, 'url' => get_author_posts_url($object->ID)];
        }
        if ($object instanceof \WP_Post_Type) {
            return ['title' => (string) $object->labels->name, 'url' => (string) get_post_type_archive_link($object->name)];
        }
        if (is_front_page()) {
            return ['title' => (string) get_bloginfo('name'), 'url' => home_url('/')];
        }

        return ['title' => wp_get_document_title(), 'url' => ''];
    }

    /** Immagine in evidenza del contenuto; vuota sugli archivi e sui contenuti protetti da password. */
    private static function featuredImage(): string
    {
        $post = is_singular() ? get_queried_object() : null;
        if (!$post instanceof \WP_Post || post_password_required($post)) {
            return '';
        }

        return (string) get_the_post_thumbnail_url($post, 'full');
    }

    /** @return array{title:string,description:string,image:string,schema:list<array<string,mixed>>} */
    private static function values(): array
    {
        return self::$values ??= SeoMeta::resolve(self::$seo, self::$layout, RuntimeContext::current());
    }
}
