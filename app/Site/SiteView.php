<?php
declare(strict_types=1);

namespace Kalyx\Site;

use Kalyx\Core\Application;
use Kalyx\Core\Config;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Middleware\SecurityHeadersMiddleware;
use Kalyx\Core\Support\Logger;
use Kalyx\Core\View;
use Kalyx\Domain\Layout\PageRenderer;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Site\PrivacySettings;
use Kalyx\Domain\Site\SiteIdentity;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Convierte un AST de página en la respuesta HTML pública completa: <head> con SEO,
 * hoja base site.css, CSS de la página en un <style nonce> y recursos de los widgets.
 * Lo usan el sitio público y la vista previa del panel.
 */
final class SiteView
{
    private readonly View $view;

    public function __construct(
        Application $app,
        private readonly Config $config,
        private readonly PageRenderer $renderer,
        private readonly Logger $logger,
        private readonly SiteSettings $settings,
        private readonly PrivacySettings $privacy,
        private readonly SiteIdentity $identity,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
        private readonly \Kalyx\Domain\Layout\ContentAccessGate $access,
        private readonly \Kalyx\Domain\Customer\AccountMenu $accountMenu,
        private readonly \Kalyx\Domain\Theme\ThemeService $themes,
    ) {
        $this->view = new View($app->root() . '/app/Site/templates');
    }

    /**
     * @param array<string, mixed> $structure AST (se valida al renderizar)
     * @param array{title: string, description?: string, noindex?: bool, canonical?: string|null, alternates?: list<array{hreflang: string, href: string}>, page_id?: int|null, locale?: string, simulate?: string|null, typography?: array{body: string|null, headings: string|null}} $meta
     *        simulate: vista previa del panel con contenido reservado (C12): a quién se simula
     *        ('visitor' si no se indica; las opciones las da ContentAccessGate::simulations())
     *        typography: otras fuentes en lugar de las del sitio (muestra del editor de temas, V4-b)
     *        og: Open Graph propio (v5, V5-c): type ('website' por defecto, 'article'…), image (URL absoluta),
     *            published_time, modified_time (ISO 8601). Solo sale con canonical (URL absoluta).
     *        feeds: canales RSS de la página (V5-c), [título, URL absoluta]
     */
    public function page(Request $request, array $structure, array $meta, int $status = 200, bool $preview = false): Response
    {
        // Contenido reservado (C12): se pinta para quien lo pide (o, en la vista previa, para quien se simula).
        $simulations = $preview ? $this->access->simulations() : [];
        $simulate = $preview ? (string) ($meta['simulate'] ?? 'visitor') : null;
        if ($simulate !== null && !isset($simulations[$simulate])) {
            $simulate = 'visitor';
        }
        $rendered = $this->renderer->render($structure, (new RenderContext($request->basePath(), $preview, false, is_array($meta['typography'] ?? null) ? $meta['typography'] : $this->settings->typography()))
            ->forPage(isset($meta['page_id']) ? (int) $meta['page_id'] : null, $request->path(), (string) ($meta['locale'] ?? ''))
            ->withAccess($this->access->access($simulate)));
        if ($rendered->warnings !== []) {
            // Datos que no superan la validación (p. ej. manipulados en la BD o parte borrada): se omiten y se registran.
            $this->logger->warning('Nodos omitidos al renderizar', [
                'page_id' => $meta['page_id'] ?? null,
                'path' => $request->path(),
                'warnings' => array_slice($rendered->warnings, 0, 20),
            ]);
        }

        // Franja de la cuenta en todas las páginas (área de cliente activa): «Regístrate / Inicia
        // sesión» o «Nombre · Salir». Se apaga en Ajustes → Módulos; tampoco sale si la página ya tiene
        // el widget «Mi cuenta» (p. ej. en la cabecera).
        $accountBar = str_contains($rendered->html, 'data-k-account=') || !$this->accountMenu->barEnabled() ? ''
            : $this->accountMenu->html((string) ($meta['locale'] ?? ''), static fn (string $path): string => $request->url($path));

        $siteName = $this->profile->name();
        $title = $meta['title'] === '' ? $siteName : $meta['title'] . ' · ' . $siteName;
        $html = $this->view->render('page', [
            // Idioma de la página (ADR-0043, M4): el del traductor de la petición.
            'lang' => \Kalyx\Core\I18n\Translator::current()->locale(),
            'title' => $title,
            // Página entera reservada: tampoco su descripción, que podría adelantar el contenido (C12).
            'description' => $rendered->reserved ? '' : ($meta['description'] ?? ''),
            // Una página entera reservada no va a los buscadores (C12).
            'noindex' => ($meta['noindex'] ?? false) || $preview || $rendered->reserved,
            'canonical' => $preview || $rendered->reserved ? null : ($meta['canonical'] ?? null),
            'alternates' => $preview || $rendered->reserved ? [] : ($meta['alternates'] ?? []),
            'preview' => $preview,
            // Selector «Ver como…» de la vista previa, solo si la página tiene algo reservado.
            'simulation' => $preview && $rendered->personal && $simulations !== []
                ? ['current' => $simulate, 'options' => $simulations, 'keep' => array_filter(['revision' => (string) $request->query('revision', '')])]
                : null,
            'nonce' => (string) $request->attribute(SecurityHeadersMiddleware::NONCE_ATTRIBUTE, ''),
            'url' => static fn (string $path): string => $request->url($path),
            'rendered' => $rendered,
            // Variables del tema del sitio (V4-b; '' sin tema elegido): fichas validadas, sin CSS libre.
            'themeCss' => $this->themes->css(),
            // Claro u oscuro fijado por el visitante (V4-b2), solo si el tema tiene modo oscuro.
            'scheme' => $this->themes->scheme($request->cookie(\Kalyx\Domain\Theme\ThemeService::SCHEME_COOKIE)),
            'accountBar' => $accountBar,
            'accountScript' => \Kalyx\Domain\Customer\AccountMenu::SCRIPT,
            // Aviso de privacidad (ADR-0033): no en la vista previa del panel.
            'consent' => $preview ? null : $this->privacy->banner((string) ($meta['locale'] ?? '')),
            // Datos de contacto para los buscadores (ADR-0048, C2).
            'jsonLd' => $preview ? null : $this->profile->organizationJsonLd($this->identity->url()),
            // Datos estructurados de la propia página (p. ej. Product en la tienda), ya codificados.
            'jsonLdExtra' => $preview ? [] : array_values(array_filter((array) ($meta['json_ld'] ?? []), 'is_string')),
            // Open Graph (V5-c): para compartir en redes. Nunca en la vista previa ni si está reservada.
            'og' => $preview || $rendered->reserved || !is_string($meta['canonical'] ?? null) ? null
                : $this->openGraph($meta, $rendered->reserved ? '' : (string) ($meta['description'] ?? ''), $siteName, \Kalyx\Core\I18n\Translator::current()->locale()),
            'feeds' => $preview ? [] : array_values(array_filter((array) ($meta['feeds'] ?? []), static fn (mixed $f): bool => is_array($f) && is_string($f[0] ?? null) && is_string($f[1] ?? null))),
        ]);

        $response = Response::html($html, $status)->withHeader('Cache-Control', $preview ? 'no-store, max-age=0' : ($rendered->personal ? 'private, no-store' : 'no-cache'));
        if ($this->themes->hasDark()) {
            // La página cambia con la cookie del modo de color: que ninguna caché la comparta.
            $response = $response->withHeader('Vary', 'Cookie');
        }
        if ($rendered->frames !== []) {
            // Solo los orígenes de los incrustados de esta página (ADR-0028).
            $response = $response->withHeader(SecurityHeadersMiddleware::FRAME_SRC_HEADER, implode(' ', $rendered->frames));
        }
        if (($meta['noindex'] ?? false) || $preview || $status >= 400 || $rendered->reserved) {
            $response = $response->withHeader('X-Robots-Tag', 'noindex');
        }
        return $response;
    }

    /**
     * Página del sistema (área de cliente, carrito…) con la cabecera y el pie del sitio y un
     * contenido HTML propio, ya escapado por quien lo genera (plantillas de app/Site/templates).
     * No es contenido de usuario: no pasa por el saneado de los widgets. Siempre noindex y sin caché
     * compartida (puede llevar datos de la cuenta).
     *
     * @param array{locale?: string, index?: bool, description?: string, canonical?: string|null, json_ld?: list<string>, wide?: bool, alternates?: list<array{hreflang: string, href: string}>, typography?: array{body: string|null, headings: string|null}} $meta
     *        index: página pública indexable (catálogo); si no, noindex y sin caché compartida (cuenta)
     *        wide: sin el límite de 760 px (tienda, carrito, checkout)
     *        typography: otras fuentes (muestra del editor de temas)
     * @param list<string> $js scripts de public/ que necesita el contenido
     * @param list<array{0: string, 1: string|null}> $crumbs migas de pan [etiqueta, ruta o null para la actual]
     */
    public function system(Request $request, string $title, string $html, array $meta = [], int $status = 200, array $js = [], array $crumbs = []): Response
    {
        $slot = 'kxslot' . bin2hex(random_bytes(8));
        $crumbSlot = 'kxcrumb' . bin2hex(random_bytes(8));
        $structure = [
            'version' => \Kalyx\Domain\Layout\LayoutValidator::VERSION,
            'regions' => [
                'header' => ['part' => 'default'],
                'center_body' => ['style' => ['padding' => [40, 24, 48, 24]], 'spaces' => [[
                    'id' => 's_system01', 'type' => 'space',
                    'layout' => ['display' => 'flex', 'direction' => 'column', 'gap' => ['value' => 1, 'unit' => 'rem']],
                    // Formularios (cuenta): columna estrecha; tienda, carrito y checkout: todo el ancho.
                    ...(($meta['wide'] ?? false) === true ? [] : ['style' => ['max_width' => ['value' => 760, 'unit' => 'px']]]),
                    'children' => [
                        ...($crumbs !== [] ? [['id' => 'w_system00', 'type' => 'widget', 'widget' => 'text', 'props' => ['html' => '<p>' . $crumbSlot . '</p>']]] : []),
                        ['id' => 'w_system01', 'type' => 'widget', 'widget' => 'heading', 'props' => ['text' => mb_substr($title, 0, 200), 'level' => 1]],
                        ['id' => 'w_system02', 'type' => 'widget', 'widget' => 'text', 'props' => ['html' => '<p>' . $slot . '</p>']],
                    ],
                ]]],
                'footer' => ['part' => 'default'],
            ],
        ];
        $index = ($meta['index'] ?? false) === true;
        $response = $this->page($request, $structure, ['title' => $title, 'noindex' => !$index, 'locale' => (string) ($meta['locale'] ?? ''),
            'description' => (string) ($meta['description'] ?? ''), 'canonical' => $meta['canonical'] ?? null, 'json_ld' => $meta['json_ld'] ?? [], 'alternates' => $meta['alternates'] ?? [],
            'feeds' => $index ? ($meta['feeds'] ?? []) : [], 'og' => $meta['og'] ?? []]
            + (isset($meta['typography']) ? ['typography' => $meta['typography']] : []), $status);
        $body = $response->body();
        // Se sustituye el contenedor de texto entero (no solo el párrafo): las páginas del sistema no
        // heredan los estilos del texto enriquecido (p. ej. el color de los enlaces en los botones).
        $needle = '<div class="k-text"><p>' . $slot . '</p></div>';
        if (!str_contains($body, $needle)) {
            $needle = '<p>' . $slot . '</p>';
        }
        $pos = strpos($body, $needle);
        $body = $pos === false ? $body : substr_replace($body, '<div class="k-system">' . $html . '</div>', $pos, strlen($needle));
        $crumbNeedle = str_contains($body, '<div class="k-text"><p>' . $crumbSlot . '</p></div>') ? '<div class="k-text"><p>' . $crumbSlot . '</p></div>' : '<p>' . $crumbSlot . '</p>';
        if ($crumbs !== [] && ($cpos = strpos($body, $crumbNeedle)) !== false) {
            $esc = \Kalyx\Core\Security\Escaper::class;
            $items = '';
            foreach ($crumbs as [$label, $path]) {
                $items .= '<li>' . ($path !== null
                    ? '<a href="' . $esc::attr($request->url($path)) . '">' . $esc::html($label) . '</a>'
                    : '<span aria-current="page">' . $esc::html($label) . '</span>') . '</li>';
            }
            $nav = '<nav class="k-crumbs" aria-label="' . $esc::attr(t('Estás en')) . '"><ol>' . $items . '</ol></nav>';
            $body = substr_replace($body, $nav, $cpos, strlen($crumbNeedle));
        }
        $nonce = (string) $request->attribute(SecurityHeadersMiddleware::NONCE_ATTRIBUTE, '');
        $scripts = '';
        foreach ($js as $file) {
            $scripts .= '<script src="' . \Kalyx\Core\Security\Escaper::attr($request->url('/' . ltrim($file, '/'))) . '" defer nonce="' . \Kalyx\Core\Security\Escaper::attr($nonce) . '"></script>';
        }
        if ($scripts !== '') {
            $body = str_replace('</body>', $scripts . '</body>', $body);
        }
        $response = $response->withBody($body);
        return $index && $status < 400 ? $response : $response
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * Página con contenido de usuario (estructura validada) y huecos de HTML del sistema (v5, V5-b):
     * cada hueco es un widget de texto con un marcador (slot()) que se sustituye después por el
     * HTML dado, ya escapado por quien lo genera (migas, datos de una entrada, relacionadas…).
     *
     * @param array<string, mixed> $structure
     * @param array<string, mixed> $meta como page()
     * @param array<string, string> $slots marcador => HTML
     * @param list<string> $js scripts de public/ que necesita el HTML de los huecos
     */
    public function withSlots(Request $request, array $structure, array $meta, array $slots, int $status = 200, array $js = []): Response
    {
        $response = $this->page($request, $structure, $meta, $status);
        $body = $response->body();
        foreach ($slots as $slot => $html) {
            $body = self::fill($body, $slot, $html);
        }
        $nonce = (string) $request->attribute(SecurityHeadersMiddleware::NONCE_ATTRIBUTE, '');
        $scripts = '';
        foreach ($js as $file) {
            if (!str_contains($body, '/' . ltrim($file, '/') . '"')) {
                $scripts .= '<script src="' . \Kalyx\Core\Security\Escaper::attr($request->url('/' . ltrim($file, '/'))) . '" defer nonce="' . \Kalyx\Core\Security\Escaper::attr($nonce) . '"></script>';
            }
        }
        return $response->withBody($scripts === '' ? $body : str_replace('</body>', $scripts . '</body>', $body));
    }

    /** Marcador nuevo para un hueco de withSlots(). */
    public static function slot(): string
    {
        return 'kxslot' . bin2hex(random_bytes(8));
    }

    /** Widget de texto que reserva el hueco $slot en una estructura. @return array<string, mixed> */
    public static function slotWidget(string $slot): array
    {
        return \Kalyx\Domain\Layout\LayoutDefaults::widget('text', ['html' => '<p>' . $slot . '</p>']);
    }

    /** Sustituye el contenedor de texto del hueco (o, si no está, su párrafo) por $html. */
    private static function fill(string $body, string $slot, string $html): string
    {
        $needle = '<div class="k-text"><p>' . $slot . '</p></div>';
        if (!str_contains($body, $needle)) {
            $needle = '<p>' . $slot . '</p>';
        }
        $pos = strpos($body, $needle);
        return $pos === false ? $body : substr_replace($body, $html, $pos, strlen($needle));
    }

    /**
     * Etiquetas Open Graph de una página indexable (V5-c).
     *
     * @param array<string, mixed> $meta
     * @return array<string, string> propiedad => valor (sin escapar)
     */
    private function openGraph(array $meta, string $description, string $siteName, string $lang): array
    {
        $og = is_array($meta['og'] ?? null) ? $meta['og'] : [];
        $type = in_array($og['type'] ?? null, ['website', 'article'], true) ? $og['type'] : 'website';
        $out = ['og:type' => $type, 'og:title' => (string) ($meta['title'] !== '' ? $meta['title'] : $siteName), 'og:url' => (string) $meta['canonical'], 'og:site_name' => $siteName,
            'og:locale' => str_replace('-', '_', $lang)];
        if ($description !== '') {
            $out['og:description'] = mb_substr($description, 0, 300);
        }
        if (is_string($og['image'] ?? null) && preg_match('#^https?://#', $og['image']) === 1) {
            $out['og:image'] = $og['image'];
        }
        foreach (['published_time', 'modified_time'] as $k) {
            if ($type === 'article' && is_string($og[$k] ?? null) && $og[$k] !== '') {
                $out['article:' . $k] = $og[$k];
            }
        }
        $out['twitter:card'] = isset($out['og:image']) ? 'summary_large_image' : 'summary';
        return $out;
    }

    /**
     * Dirección absoluta del sitio para lo que la necesita siempre (RSS, sitemap, V5-c): la
     * configurada o, si no hay, la de la petición (esquema, host válido y carpeta).
     */
    public function baseUrl(Request $request): string
    {
        $base = $this->identity->url();
        if ($base !== null) {
            return $base;
        }
        $host = (string) $request->header('Host', '');
        if (preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/i', $host) !== 1) {
            $host = 'localhost';
        }
        return ($request->isSecure() ? 'https' : 'http') . '://' . strtolower($host) . $request->basePath();
    }

    /** URL canónica absoluta a partir de la dirección del sitio (null si no está configurada). */
    public function canonical(string $path): ?string
    {
        $base = $this->identity->url();
        return $base === null ? null : $base . $path;
    }
}
