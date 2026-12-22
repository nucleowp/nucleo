<?php

declare(strict_types=1);

namespace Nucleo;

defined('ABSPATH') || exit;

use Nucleo\Content\ModelRegistrar;
use Nucleo\Runtime\Bootstrap;
use Nucleo\Seo\StructuredData;
use Nucleo\Support\Activation;
use Nucleo\Support\Context;
use Nucleo\Support\ContextDetector;
use Nucleo\Support\Requirements;

final class Plugin
{
    private static bool $booted = false;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;

        // Pacchetti del sito e Pro: registra la cartella delle traduzioni incluse (WordPress 6.7+ carica il .mo alla prima
        // stringa tradotta). Il pacchetto per WordPress.org non la contiene: le traduzioni arrivano da translate.wordpress.org.

        // Utenti in attesa (ADR-013): il rifiuto vale per ogni ingresso (wp-login.php, REST, XML-RPC, login di terzi).
        // Callable a stringhe: la classe si carica solo quando qualcuno si autentica.
        // Un solo aggancio per gli account non ancora attivi e per quelli in attesa (RuntimeBudgetTest).
        add_filter('authenticate', ['Nucleo\\Users\\PendingUsers', 'authenticate'], 99);

        // Abilities register when something reads the registry. Core always initialises
        // categories before abilities, so one hook is enough: the registrar adds the other.
        add_action('wp_abilities_api_categories_init', static function (): void {
            self::call('Nucleo\\Abilities\\AbilityRegistrar');
        });

        // REST-only modules load when WordPress starts the REST server. Priority 5: the modules add their own
        // rest_api_init callbacks at 10, which WordPress still runs; at the same priority it would skip them.
        add_action('rest_api_init', static function (): void {
            self::writers();
            self::call('Nucleo\\Admin\\Editor');
            self::call('Nucleo\\Mcp\\RestController');
            self::call('Nucleo\\OAuth\\RestRoutes');
            self::call('Nucleo\\Runtime\\Collection\\CollectionRest');
            self::call('Nucleo\\Forms\\FormRest');
            self::call('Nucleo\\Forms\\FormPreview');
            self::call('Nucleo\\Users\\EmailChange');
            self::call('Nucleo\\Users\\UserActivation');
            self::pendingRoles();
        }, 5);

        // OAuth bearer tokens: only when the request carries one (zero cost otherwise).
        $auth = sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '')));
        if (is_string($auth) && str_starts_with($auth, 'Bearer nca_')) {
            self::call('Nucleo\\OAuth\\BearerAuth');
        }

        // /.well-known/oauth-* discovery documents.
        $uri = sanitize_text_field(wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '')));
        if (is_string($uri) && str_contains($uri, '/.well-known/oauth-')) {
            self::call('Nucleo\\OAuth\\WellKnown');
        }

        // Background recompilation: WP-Cron, or Action Scheduler's runner (WP-Cron, admin-ajax loopback, WP-CLI).
        // Never on public pages: the runtime budget counts files and callbacks there.
        if (wp_doing_cron() || is_admin() || (defined('WP_CLI') && WP_CLI)) {
            self::call('Nucleo\\Compiler\\RebuildQueue');
        }

        // Asset audit loopback requests carry a signed capture token.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- carica la classe solo se c'è il parametro; il token firmato si verifica in Capture.
        if (isset($_GET['nucleo_capture'])) {
            self::call('Nucleo\\Assets\\Capture');
        }

        // Signed preview links for agents: only when the request carries one.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- carica la classe solo se c'è il parametro; il token firmato si verifica in Preview.
        if (isset($_GET['nucleo_preview'])) {
            self::call('Nucleo\\Abilities\\Preview');
        }

        $context = (new ContextDetector())->detect();

        // WP Rocket only: keeps Nucleo CSS out of Remove Unused CSS (its jobs also run on frontend requests).
        if (defined('WP_ROCKET_VERSION')) {
            self::call('Nucleo\\Integrations\\CacheCompat');
        }

        // Pagina di accesso nello stile del sito, solo su wp-login.php: con l'opzione spenta i filtri non cambiano nulla.
        if (($GLOBALS['pagenow'] ?? '') === 'wp-login.php') {
            self::call('Nucleo\\Site\\LoginBrand');
        }

        // Pagine utente del sito (users.pages): uscita e mail di WordPress con il link per la password.
        // Quelle mail partono da wp-login.php (recupero, registrazione) o dalla bacheca (nuovo utente, invio del link):
        // sulle pagine pubbliche niente filtri (RuntimeBudgetTest).
        if (is_admin() || ($GLOBALS['pagenow'] ?? '') === 'wp-login.php') {
            self::call('Nucleo\\Users\\UserPages');
        }

        if ($context === Context::Frontend) {
            self::frontend();

            return;
        }

        self::writers();
        self::pendingRoles();

        if ($context === Context::Cli) {
            self::call('Nucleo\\Cli\\Commands');
            self::call('Nucleo\\Cli\\SiteCommands');
            self::call('Nucleo\\Cli\\CsvCommands');
            self::call('Nucleo\\Cli\\DocsCommand');

            return;
        }

        if ($context === Context::Admin) {
            // Requirements are not checked outside admin: they cost I/O.
            $blocking = array_filter(
                Requirements::fromEnvironment()->check(),
                static fn ($r): bool => $r->blocking && !$r->ok,
            );
            if ($blocking !== []) {
                add_action('admin_notices', static function () use ($blocking): void {
                    $items = '';
                    foreach ($blocking as $r) {
                        $items .= '<li>' . esc_html($r->message) . '</li>';
                    }
                    echo wp_kses_post('<div class="notice notice-error"><p>'
                        . esc_html__('Nucleo cannot start:', 'nucleo')
                        . '</p><ul>' . $items . '</ul></div>');
                });
            }
            self::call('Nucleo\\OAuth\\Authorize');
            self::call('Nucleo\\Admin\\Editor');
            self::call('Nucleo\\Admin\\AgentsPage');
            self::call('Nucleo\\Admin\\Menu');
            self::call('Nucleo\\Admin\\AdminApp');
            self::call('Nucleo\\Admin\\Links');
            // Casella "utente di prova per le anteprime" nel profilo utente.
            self::call('Nucleo\\Admin\\PreviewPersonaField');
            self::call('Nucleo\\Users\\PendingUsers');
            // Notice when a minify or combine plugin rewrites Nucleo CSS.
            self::call('Nucleo\\Support\\Conflicts');
        }
    }

    /** Richieste del sito pubblico: runtime più tipi e tassonomie del modello (URL dei contenuti, archivi, collezioni). */
    public static function frontend(): void
    {
        add_action('init', [ModelRegistrar::class, 'registerAll']);
        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_URI'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo presenza della rotta: decide quali hook agganciare.
        $route = isset($_GET['rest_route']) && is_string($_GET['rest_route']) ? sanitize_text_field(wp_unslash($_GET['rest_route'])) : null;
        // WPML legge i page builder supportati a init, prima di rest_api_init. L'editor di traduzione consegna i job
        // in REST: senza il modulo già agganciato, WPML non avvisa Nucleo delle stringhe tradotte.
        if (ContextDetector::isRestPath($uri, $route, rest_get_url_prefix())) {
            self::call('Nucleo\\Integrations\\Wpml\\Packages');
        }
        Bootstrap::register();
        // Solo le richieste della sitemap: le altre pagine non caricano il modulo né il filtro.
        if (str_contains($uri, 'sitemap')) {
            StructuredData::registerSitemap();
            \Nucleo\Seo\Noindex::registerSitemap();
            \Nucleo\Seo\SitemapExclusions::register();
        }
    }

    /**
     * Modules that react to content changes. Not on plain frontend requests:
     * there they would cost callbacks and nothing writes content.
     */
    private static function writers(): void
    {
        // Admin, REST e CLI: tabelle aggiunte da una versione nuova. Una get_option autoload, mai sul frontend.
        Activation::maybeUpgrade();
        // Store di un'altra generazione o vuoto (reset o import del database): si sistema in admin, mai sul frontend.
        add_action('admin_init', [\Nucleo\Storage\StoreMaintenance::class, 'maintain']);
        self::call('Nucleo\\Layout\\PostTypes');
        // Formati AVIF e WebP accanto alle immagini caricate, se il sito li ha accesi (opzione imageFormats).
        self::call('Nucleo\\Media\\ImageFormats');
        self::call('Nucleo\\Layout\\LayoutPublisher');
        self::call('Nucleo\\Compiler\\Invalidator');
        self::call('Nucleo\\Assets\\AssetAudit');
        self::call('Nucleo\\Assets\\RulesPublisher');
        self::call('Nucleo\\Bindings\\MetaWatcher');
        self::call('Nucleo\\Runtime\\Collection\\ContentVersion');
        // Tipo privato degli invii dei moduli nativi.
        self::call('Nucleo\\Forms\\FormActions');
        // Esito degli invii email e, in local/development, registro delle email al posto dell'invio.
        self::call('Nucleo\\Forms\\DevMail');
        // File dei campi file dei moduli: pulizia dell'area temporanea (cron) e download protetto degli allegati.
        self::call('Nucleo\\Forms\\FormFiles');
        // File CSV caricati per l'import dei contenuti: pulizia giornaliera di quelli più vecchi di 24 ore (cron).
        self::call('Nucleo\\Content\\Csv\\CsvJobs');
        // Fonti remote: esecuzione pianificata (wp-cron) delle fonti definite in sources/.
        self::call('Nucleo\\Content\\Sources\\SourceSchedule');
        self::call('Nucleo\\Content\\FieldsMetaBox');
        // Impostazioni Nucleo della pagina (layout per area, titolo, larghezza) e passaggio tra editor Nucleo e WordPress.
        self::call('Nucleo\\Content\\PageSettings');
        self::call('Nucleo\\Content\\EditorMode');
        // Controllo di qualità anche sulla pubblicazione dall'editor di WordPress.
        self::call('Nucleo\\Content\\PublishGate');
        // Lacune degli agenti: nuovo invio di quelle che il server non ha accettato (cron).
        self::call('Nucleo\\Site\\GapSender');
    }

    /** Calls Class::register() when the module exists. */
    /** Un ruolo assegnato da wp-admin, REST o WP-CLI chiude l'attesa (ADR-013). Fuori dal front-end: lì non si assegnano ruoli. */
    private static function pendingRoles(): void
    {
        add_action('set_user_role', ['Nucleo\\Users\\PendingUsers', 'roleAssigned'], 10, 2);
    }

    private static function call(string $class): void
    {
        if (class_exists($class) && method_exists($class, 'register')) {
            $class::register();
        }
    }
}
