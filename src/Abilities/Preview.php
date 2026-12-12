<?php

declare(strict_types=1);

namespace Nucleo\Abilities;

defined('ABSPATH') || exit;

use Nucleo\Compiler\ContentLocale;
use Nucleo\Forms\FormPreview;
use Nucleo\Runtime\Collection\CollectionIndex;
use Nucleo\Runtime\Persona;
use Nucleo\Runtime\SlotRenderer;
use Nucleo\Runtime\Slots;
use Nucleo\Runtime\Viewer;
use Nucleo\Schema\ValidationError;
use Nucleo\Services;
use Nucleo\Support\AllowedHtml;

/** Compila un documento senza salvarlo (usata da nucleo/doc-preview) e serve l'anteprima firmata. */
final class Preview
{
    private const QUERY_VAR = 'nucleo_preview';
    private const TRANSIENT_PREFIX = 'nucleo_preview_';

    /**
     * Normalizza, valida e compila. Non scrive nulla.
     * @param array<string,mixed> $doc
     * @param bool $markIds true per l'anteprima dell'editor (data-nc-id sui nodi)
     * @param int $postId post del documento: binding, link salvati e lingua come nel salvataggio; 0 senza contesto
     * @param int $contextPostId post su cui riempire gli slot dinamici (es. un prodotto per un layout); 0: slot vuoti
     * @param Persona|null $persona punto di vista: il rendering gira come quel visitatore; gli slot senza contextPostId si riempiono su $postId
     * @param array{s?:string, page?:int, get?:array<string,string>}|null $request contesto della richiesta (ricerca, pagina, parametri GET)
     * @return array{ok:true,html:string,css:string,errors?:list<array<string,mixed>>}|array{ok:false,error:array<string,mixed>}
     */
    public static function render(array $doc, bool $markIds = false, int $postId = 0, int $contextPostId = 0, ?Persona $persona = null, ?array $request = null): array
    {
        if ($request !== null) {
            // Contesto di una richiesta (ricerca, pagina, parametri GET): gli slot si riempiono come sulla pagina pubblica.
            return self::withRequest($request, static fn (): array => $persona === null
                ? self::build($doc, $markIds, $postId, $contextPostId, true)
                : self::render($doc, $markIds, $postId, $contextPostId, $persona));
        }
        if ($persona === null) {
            return self::build($doc, $markIds, $postId, $contextPostId);
        }

        FormPreview::startSnapshot();
        $slotPostId = $contextPostId > 0 ? $contextPostId : $postId;

        // Con un punto di vista gli slot si riempiono sempre, anche senza post: i moduli puntano all'invio di prova.
        $previous = Slots::document();
        Slots::setDocument($postId);
        try {
            return Viewer::run($persona, static fn (): array => self::build($doc, $markIds, $postId, $slotPostId, true));
        } finally {
            Slots::setDocument($previous);
        }
    }

    /**
     * Corpo di render: $slotPostId riempie gli slot dinamici (0: vuoti, salvo $fillWithoutPost).
     * @param array<string,mixed> $doc
     * @return array{ok:true,html:string,css:string,errors?:list<array<string,mixed>>}|array{ok:false,error:array<string,mixed>}
     */
    private static function build(array $doc, bool $markIds, int $postId, int $slotPostId, bool $fillWithoutPost = false): array
    {
        self::$lastScripts = [];
        $expansion = Services::documents()->prepare($doc, $postId);
        $doc = $expansion->doc;

        $errors = Services::documents()->check($expansion);
        // Anteprima dell'editor: i nodi non validi diventano segnaposto e il resto della pagina resta visibile.
        $invalid = $markIds && $errors !== [] ? self::invalidNodes($doc, $errors) : null;
        $bindings = $postId > 0 ? Services::documents()->bindingsFor($postId, $doc) : null;
        if ($invalid !== null) {
            try {
                $compiled = ContentLocale::runForPost($postId, static fn () => Services::compiler()->compile($doc, $bindings, true, $invalid));

                return ['ok' => true, 'html' => $compiled->html, 'css' => $compiled->css, 'errors' => array_map(static fn (ValidationError $e): array => $e->toArray(), $errors)];
            } catch (\Throwable) {
                $invalid = null;
            }
        }
        if ($errors !== []) {
            return [
                'ok' => false,
                'error' => [
                    'code' => 'invalid_document',
                    'message' => __('Invalid document.', 'nucleo'),
                    'errors' => array_map(static fn (ValidationError $e): array => $e->toArray(), $errors),
                ],
            ];
        }

        // Come la pagina salvata: etichette nella lingua del sito, non in quella di chi modifica.
        $compiled = ContentLocale::runForPost($postId, static fn () => Services::compiler()->compile($doc, $bindings, $markIds));
        self::$lastScripts = $compiled->assets['scripts'];
        $html = $compiled->html;
        if (($slotPostId > 0 || $fillWithoutPost) && $compiled->slots !== []) {
            CollectionIndex::reset();
            CollectionIndex::add($postId, $compiled->slots);
            $fill = static fn (): string => (new SlotRenderer())->fill(
                $compiled->html,
                $compiled->slots,
                static fn (string $block, array $data): string => Slots::render($block, $data),
            );
            $html = $slotPostId > 0 ? self::onPost($slotPostId, $fill) : $fill();
        }

        return ['ok' => true, 'html' => $html, 'css' => $compiled->css];
    }

    /**
     * Esegue $run come in una richiesta con quei parametri: $_GET con get, s e paged; con s o page la query principale
     * diventa quella ricerca o quella pagina. Poi ripristina $_GET, query e post globali.
     * @param array{s?:string, page?:int, get?:array<string,string>} $request
     * @template T
     * @param callable():T $run
     * @return T
     */
    private static function withRequest(array $request, callable $run): mixed
    {
        global $wp_query, $wp_the_query, $post;
        $saved = [$_GET, $wp_query, $wp_the_query, $post];
        $get = $request['get'] ?? [];
        $args = ['post_status' => 'publish'];
        if (isset($request['s'])) {
            $get['s'] = $request['s'];
            $args['s'] = $request['s'];
        }
        if (isset($request['page'])) {
            $get['paged'] = (string) $request['page'];
            $args['paged'] = $request['page'];
        }
        $_GET = array_map('wp_slash', $get);
        if (count($args) > 1) {
            $query = new \WP_Query($args);
            $wp_query = $query;
            $wp_the_query = $query;
        }
        try {
            return $run();
        } finally {
            [$_GET, $wp_query, $wp_the_query, $post] = $saved;
            wp_reset_postdata();
        }
    }

    /**
     * Esegue $fill con la query principale sul post, come nella sua pagina, poi ripristina query e post globali.
     * @param callable():string $fill
     */
    private static function onPost(int $postId, callable $fill): string
    {
        global $wp_query, $wp_the_query, $post;
        $saved = [$wp_query, $wp_the_query, $post];
        $type = get_post_type($postId);
        $query = new \WP_Query(['p' => $postId, 'post_type' => is_string($type) ? $type : 'any', 'post_status' => 'any']);
        $wp_query = $query;
        $wp_the_query = $query;
        try {
            if ($query->have_posts()) {
                $query->the_post();
            }

            return $fill();
        } finally {
            [$wp_query, $wp_the_query, $post] = $saved;
            wp_reset_postdata();
        }
    }

    /**
     * Nodi a cui appartengono gli errori (id => primo messaggio), dal percorso /root/children/N/....
     * Null se un errore non riguarda un nodo (es. campi del documento): allora l'anteprima non si compila.
     * @param array<string,mixed> $doc
     * @param list<ValidationError> $errors
     * @return array<string,string>|null
     */
    private static function invalidNodes(array $doc, array $errors): ?array
    {
        $out = [];
        foreach ($errors as $error) {
            $parts = explode('/', trim($error->path, '/'));
            if (($parts[0] ?? '') !== 'root') {
                return null;
            }
            $node = $doc['root'] ?? null;
            for ($i = 1; isset($parts[$i + 1]) && $parts[$i] === 'children' && ctype_digit($parts[$i + 1]); $i += 2) {
                $node = is_array($node) ? ($node['children'][(int) $parts[$i + 1]] ?? null) : null;
            }
            $id = is_array($node) ? ($node['id'] ?? null) : null;
            if (!is_string($id) || $id === '' || ($doc['root']['id'] ?? null) === $id) {
                return null;
            }
            $out[$id] ??= $error->message;
        }

        return $out;
    }

    /**
     * Token firmato: postId.userId.scadenza.nonce.firma (HMAC-SHA256 con il segreto), codificato in base64url.
     * Con un punto di vista (tokenPart, es. "a", "r:<slug>", "u:<id>") il payload ha un quinto campo prima della firma.
     * postId 0 indica un'anteprima senza post, salvata in transient. Funzione pura: il segreto è un parametro.
     */
    public static function token(int $postId, int $userId, int $expires, string $nonce, string $secret, string $persona = ''): string
    {
        $payload = "$postId.$userId.$expires.$nonce" . ($persona === '' ? '' : ".$persona");
        $mac = hash_hmac('sha256', $payload, $secret);

        return self::base64UrlEncode("$payload.$mac");
    }

    /**
     * Dati del token (postId, userId, nonce, punto di vista) se autentico e non scaduto a $now, altrimenti null.
     * Accetta i token a cinque campi (senza punto di vista: persona null) e a sei. Un punto di vista non valido invalida il token.
     * @return array{postId:int,userId:int,nonce:string,persona:?Persona}|null
     */
    public static function verify(string $token, string $secret, int $now): ?array
    {
        $decoded = self::base64UrlDecode($token);
        if ($decoded === null) {
            return null;
        }

        $parts = explode('.', $decoded);
        $count = count($parts);
        if (($count !== 5 && $count !== 6) || !ctype_digit($parts[0]) || !ctype_digit($parts[1]) || !ctype_digit($parts[2]) || !ctype_xdigit($parts[3])) {
            return null;
        }
        $postId = (int) $parts[0];
        $userId = (int) $parts[1];
        $expires = (int) $parts[2];
        $nonce = $parts[3];
        $personaPart = $count === 6 ? $parts[4] : '';
        $persona = null;
        if ($count === 6) {
            $persona = Persona::fromTokenPart($personaPart);
            if ($persona === null) {
                return null;
            }
        }
        if ($userId < 1 || $expires < $now) {
            return null;
        }

        // Confronto sul token ricodificato: qualunque byte in più o in meno lo invalida.
        if (!hash_equals(self::token($postId, $userId, $expires, $nonce, $secret, $personaPart), $token)) {
            return null;
        }

        return ['postId' => $postId, 'userId' => $userId, 'nonce' => $nonce, 'persona' => $persona];
    }

    /**
     * Token per l'utente (per default quello corrente), valido $ttl secondi, con il punto di vista se c'è.
     * Il nonce casuale rende unica ogni anteprima.
     */
    public static function issue(int $postId, int $ttl, ?Persona $persona = null, ?int $userId = null): string
    {
        return self::token($postId, $userId ?? get_current_user_id(), time() + $ttl, bin2hex(random_bytes(16)), self::secret(), $persona?->tokenPart() ?? '');
    }

    /** URL di anteprima con il token in query: il permalink del post, o la home se non c'è post (postId 0). */
    public static function signedUrl(string $token, int $postId): string
    {
        $permalink = $postId > 0 ? get_permalink($postId) : false;
        $base = is_string($permalink) && $permalink !== '' ? $permalink : home_url('/');

        return add_query_arg(self::QUERY_VAR, $token, $base);
    }

    /**
     * Script dei blocchi dell'ultimo render riuscito (percorsi assoluti e strategia), per la pagina dell'anteprima.
     * @var list<array{type:string,src:string,strategy:string}>
     */
    private static array $lastScripts = [];

    /** @return list<array{type:string,src:string,strategy:string}> */
    public static function lastScripts(): array
    {
        return self::$lastScripts;
    }

    /**
     * Salva html, css e script dei blocchi di un'anteprima senza post, legata al token, per $ttl secondi.
     * @param list<array{type:string,src:string,strategy:string}> $scripts
     */
    public static function store(string $token, string $html, string $css, int $ttl, array $scripts = []): void
    {
        set_transient(self::transientKey($token), ['html' => $html, 'css' => $css, 'scripts' => $scripts], $ttl);
    }

    /** Aggancia la gestione dell'anteprima firmata al frontend. */
    public static function register(): void
    {
        add_action('template_redirect', [self::class, 'serve']);
    }

    /**
     * Con un token valido mostra la versione corrente del documento, anche bozza, dentro il tema.
     * Il token porta l'utente richiedente: senza il permesso di modifica risponde 403.
     * Con un punto di vista nel token la pagina gira come quel visitatore; se il punto di vista non è più concesso risponde 403.
     * Con un token non valido o scaduto risponde 403.
     */
    public static function serve(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- link di anteprima con token firmato, verificato subito dopo.
        $raw = isset($_GET[self::QUERY_VAR]) && is_string($_GET[self::QUERY_VAR]) ? sanitize_text_field(wp_unslash($_GET[self::QUERY_VAR])) : null;
        if ($raw === null) {
            return;
        }

        header('X-Robots-Tag: noindex');
        header('Cache-Control: no-store');

        $claims = self::verify($raw, self::secret(), time());
        if ($claims === null) {
            wp_die(esc_html__('Preview is invalid or has expired.', 'nucleo'), esc_html__('Preview', 'nucleo'), ['response' => 403]);
        }

        $persona = $claims['persona'];
        if ($persona !== null) {
            // Un utente di prova non segnato più (o un ruolo rimosso) non si apre, anche con un token ancora valido.
            if (Viewer::allowed($persona, $claims['userId']) !== true) {
                wp_die(esc_html__('Preview is invalid or has expired.', 'nucleo'), esc_html__('Preview', 'nucleo'), ['response' => 403]);
            }
            Viewer::begin($persona, $claims['userId']);
            show_admin_bar(false);
            nocache_headers();
            header('X-LiteSpeed-Cache-Control: no-cache');
            if (!defined('DONOTCACHEPAGE')) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- costante convenzionale dei plugin di cache.
                define('DONOTCACHEPAGE', true);
            }
        }

        if ($claims['postId'] > 0) {
            if (!user_can($claims['userId'], 'edit_post', $claims['postId'])) {
                wp_die(esc_html__('Preview is invalid or has expired.', 'nucleo'), esc_html__('Preview', 'nucleo'), ['response' => 403]);
            }

            $found = Services::documents()->get($claims['postId']);
            $document = $found['document'] ?? null;
            if (!is_array($document)) {
                wp_die(esc_html__('Document not found.', 'nucleo'), esc_html__('Preview', 'nucleo'), ['response' => 404]);
            }

            $compiled = self::render($document, false, $claims['postId'], 0, $persona);
            if ($compiled['ok'] !== true) {
                wp_die(esc_html__('Document cannot be compiled.', 'nucleo'), esc_html__('Preview', 'nucleo'), ['response' => 422]);
            }
            $html = $compiled['html'];
            $css = $compiled['css'];
            $scripts = self::$lastScripts;
        } else {
            if (!user_can($claims['userId'], 'edit_posts')) {
                wp_die(esc_html__('Preview is invalid or has expired.', 'nucleo'), esc_html__('Preview', 'nucleo'), ['response' => 403]);
            }

            $stored = get_transient(self::transientKey($raw));
            if (!is_array($stored) || !is_string($stored['html'] ?? null) || !is_string($stored['css'] ?? null)) {
                wp_die(esc_html__('Preview not found.', 'nucleo'), esc_html__('Preview', 'nucleo'), ['response' => 404]);
            }
            $html = $stored['html'];
            $css = $stored['css'];
            $scripts = is_array($stored['scripts'] ?? null) ? $stored['scripts'] : [];
        }

        [$html, $iconCss] = self::liftIconStyles($html);
        $css .= $iconCss;

        status_header(200);
        // Il CSS compilato entra come stile inline di un handle senza file, stampato da wp_head; "</" non chiude il tag.
        wp_register_style(self::STYLE_HANDLE, false, [], NUCLEO_VERSION);
        wp_enqueue_style(self::STYLE_HANDLE);
        wp_add_inline_style(self::STYLE_HANDLE, str_replace('</', '<\/', $css));
        self::enqueueScripts($scripts);
        // Comportamenti e script del sito come nella pagina salvata: li dicono i marcatori compilati.
        preg_match_all('/\sdata-nc-script="([^"]+)"/', $html, $named);
        $behaviorRt = ['behaviors' => str_contains($html, 'data-nc-behaviors'), 'siteScripts' => $named[1]];
        if (\Nucleo\Runtime\Frontend::wantsBehaviors($behaviorRt)) {
            \Nucleo\Behaviors\PageAssets::enqueue($behaviorRt);
        }
        get_header();
        // L'anteprima non serve ai motori di ricerca: i dati strutturati (script ld+json) restano fuori.
        $html = (string) preg_replace('#<script type="application/ld\+json">.*?</script>#s', '', $html);
        [$html, $icsLinks] = self::liftCalendarLinks($html);
        $html = strtr(wp_kses($html, AllowedHtml::compiled()), $icsLinks);
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- filtrato da wp_kses; strtr rimette solo gli href text/calendar validati da ICS_HREF.
        echo $html;
        get_footer();
        exit;
    }

    private const STYLE_HANDLE = 'nucleo-preview';

    /** Link .ics di nc/calendar: data URI prodotto con rawurlencode, quindi senza virgolette né caratteri HTML. */
    private const ICS_HREF = '/href="(data:text\/calendar;charset=utf-8,[A-Za-z0-9%._~-]+)"/';

    /**
     * wp_kses toglie il protocollo data: dagli href, quindi il link .ics di nc/calendar si romperebbe.
     * Qui l'href diventa un segnaposto che kses lascia passare e che si rimette dopo; vale solo per i data URI
     * text/calendar scritti dal blocco.
     *
     * @return array{0:string,1:array<string,string>} HTML con i segnaposto e mappa segnaposto => href
     */
    private static function liftCalendarLinks(string $html): array
    {
        $map = [];
        $html = (string) preg_replace_callback(self::ICS_HREF, static function (array $m) use (&$map): string {
            $key = 'href="#nc-ics-' . count($map) . '"';
            $map[$key] = 'href="' . $m[1] . '"';

            return $key;
        }, $html);

        return [$html, $map];
    }

    /** Icona di un modulo nello style: data URI SVG prodotto con rawurlencode, quindi senza caratteri che chiudono la regola. */
    private const ICON_STYLE = '/(--nc-form-[a-z]+-icon):url\((?:"|&quot;)?(data:image\/svg\+xml,[A-Za-z0-9%._~-]+)(?:"|&quot;)?\);?/';

    /**
     * wp_kses toglie dallo style le proprietà con url(data:...), quindi le icone dei moduli (mask) sparirebbero.
     * Qui passano nel foglio di stile dell'anteprima, legate all'elemento con una classe.
     * @return array{0:string,1:string} HTML senza quelle dichiarazioni e CSS da aggiungere
     */
    private static function liftIconStyles(string $html): array
    {
        if (!str_contains($html, '-icon:url(')) {
            return [$html, ''];
        }
        $tags = new \WP_HTML_Tag_Processor($html);
        $css = '';
        $n = 0;
        while ($tags->next_tag()) {
            $style = $tags->get_attribute('style');
            if (!is_string($style) || preg_match_all(self::ICON_STYLE, $style, $found, PREG_SET_ORDER) === 0) {
                continue;
            }
            $class = 'nc-preview-icons-' . (++$n);
            $rules = '';
            foreach ($found as $m) {
                $rules .= $m[1] . ':url("' . $m[2] . '");';
            }
            $css .= '.' . $class . '{' . $rules . '}';
            $rest = trim((string) preg_replace(self::ICON_STYLE, '', $style));
            if ($rest === '') {
                $tags->remove_attribute('style');
            } else {
                $tags->set_attribute('style', $rest);
            }
            $tags->add_class($class);
        }

        return [$tags->get_updated_html(), $css];
    }

    /**
     * Script dei blocchi come nella pagina pubblicata (view.js dei moduli a passi, menu, slider): eager in coda, gli altri
     * al loader. L'URL viene dal file, quindi vale anche per i blocchi dei componenti.
     * @param array<mixed> $scripts
     */
    private static function enqueueScripts(array $scripts): void
    {
        $lazy = [];
        foreach ($scripts as $script) {
            $src = is_array($script) ? ($script['src'] ?? null) : null;
            if (!is_string($src) || !is_file($src)) {
                continue;
            }
            $url = plugins_url(basename($src), $src);
            $strategy = $script['strategy'] ?? null;
            if ($strategy === 'eager') {
                wp_enqueue_script('nucleo-preview-' . md5($url), $url, [], NUCLEO_VERSION, ['strategy' => 'defer', 'in_footer' => true]);
                continue;
            }
            $lazy[] = ['type' => is_string($script['type'] ?? null) ? $script['type'] : '', 'src' => $url, 'strategy' => $strategy];
        }
        \Nucleo\Runtime\Frontend::queueLazy(\Nucleo\Runtime\Frontend::lazyEntries($lazy));
    }

    private static function secret(): string
    {
        return wp_salt('nonce');
    }

    private static function transientKey(string $token): string
    {
        return self::TRANSIENT_PREFIX . hash('sha256', $token);
    }

    private static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $token): ?string
    {
        $b64 = strtr($token, '-_', '+/');
        $padded = str_pad($b64, strlen($b64) + (4 - strlen($b64) % 4) % 4, '=');
        $decoded = base64_decode($padded, true);

        return $decoded === false ? null : $decoded;
    }
}
