<?php
declare(strict_types=1);

namespace Kalyx\Site;

use Kalyx\Core\Config;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\I18n\Translator;
use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\Page\PageRepository;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Sitio público: solo sirve la versión publicada de las páginas
 * (docs/diseno/layout-engine.md §5). Los borradores y las páginas en revisión dan 404.
 *
 * Sitio multilingüe (ADR-0043): el idioma principal va sin prefijo (/about) y los adicionales
 * con él (/en/about). Los textos del sistema salen en el idioma de la página (M4) y cada página
 * enlaza sus traducciones publicadas con hreflang (M5).
 */
final class SiteController
{
    public function __construct(
        private readonly PageRepository $pages,
        private readonly SiteSettings $settings,
        private readonly SiteView $view,
        private readonly Config $config,
        private readonly SiteLanguages $languages,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
        private readonly \Kalyx\Core\Modules\ModuleRegistry $modules,
        private readonly \Kalyx\Domain\Site\PublicRoutes $routes,
    ) {
    }

    public function home(Request $request): Response
    {
        $page = $this->homeIn('');
        if ($page === null) {
            return $this->view->page($request, $this->welcome(), ['title' => '', 'canonical' => $this->view->canonical('/')]);
        }
        return $this->render($request, $page);
    }

    /** /en: portada de un idioma adicional; si «en» no es un idioma activo, es un slug. */
    public function localeHome(Request $request): Response
    {
        $prefix = (string) $request->attribute('lang', '');
        $locale = $this->languages->fromPrefix($prefix);
        if ($locale === null) {
            return $this->showIn($request, '', $prefix);
        }
        $page = $this->homeIn($locale);
        return $page === null ? $this->notFound($request, $locale) : $this->render($request, $page);
    }

    public function localePage(Request $request): Response
    {
        $locale = $this->languages->fromPrefix((string) $request->attribute('lang', ''));
        if ($locale === null) {
            return $this->notFound($request);
        }
        return $this->showIn($request, $locale, (string) $request->attribute('slug', ''));
    }

    public function show(Request $request): Response
    {
        return $this->showIn($request, '', (string) $request->attribute('slug', ''));
    }

    public function notFound(Request $request, string $locale = ''): Response
    {
        $this->useLanguageOf($locale);
        $home = $request->url($this->languages->path($locale, null));
        return $this->view->page($request, self::message(t('Página no encontrada'),
            '<p>' . Escaper::html(t('La página que buscas no existe o ya no está publicada.')) . '</p><p><a href="' . Escaper::attr($home) . '">' . Escaper::html(t('Volver al inicio')) . '</a></p>'),
            ['title' => t('Página no encontrada'), 'noindex' => true, 'locale' => $this->languages->fromPrefix($locale) !== null ? $locale : ''], 404);
    }

    private function showIn(Request $request, string $locale, string $slug): Response
    {
        $page = $this->pages->findPublishedBySlug($slug, $locale);
        if ($page === null) {
            return $this->notFound($request, $locale);
        }
        // La portada de cada idioma solo tiene una URL: / o /en
        if ($this->isHome($page)) {
            return Response::redirect($request->url($this->languages->path($locale, null)), 301);
        }
        // La portada de la tienda (o su traducción) también: /tienda o /en/shop.
        if ($this->isShopHome($page)) {
            return Response::redirect($request->url($this->routes->path('shop', $locale)), 301);
        }
        return $this->render($request, $page);
    }

    /** @param array<string, mixed> $page */
    private function render(Request $request, array $page): Response
    {
        $locale = (string) $page['locale'];
        $this->useLanguageOf($locale);
        $seo = $page['meta_seo'];
        return $this->view->page($request, $page['structure'], [
            'title' => (string) ($seo['title'] ?? $page['title']),
            'description' => (string) ($seo['description'] ?? ''),
            'noindex' => ($seo['noindex'] ?? false) === true,
            'canonical' => $this->view->canonical($this->pathOf($page)),
            'alternates' => $this->alternates($page),
            'page_id' => $page['id'],
            'locale' => $locale,
        ]);
    }

    /** M4: los textos del sistema de la página, en su idioma. */
    private function useLanguageOf(string $locale): void
    {
        if ($locale !== '' && $this->languages->fromPrefix($locale) !== null) {
            Translator::use($this->languages->translator($locale));
        }
    }

    /**
     * M5: hreflang de cada versión publicada (incluida ella) y x-default hacia la del idioma
     * principal. Sin traducciones publicadas no se añade nada.
     *
     * @param array<string, mixed> $page
     * @return list<array{hreflang: string, href: string}>
     */
    private function alternates(array $page): array
    {
        if (!$this->languages->isMultilingual()) {
            return [];
        }
        $active = $this->languages->all();
        $versions = array_filter(
            $this->pages->translations($page['translation_of'] ?? $page['id']),
            static fn (array $v): bool => $v['published'] && array_key_exists($v['locale'], $active)
        );
        if (count($versions) < 2) {
            return [];
        }
        $out = [];
        foreach ($versions as $locale => $version) {
            $href = $this->view->canonical($this->pathOf($version));
            if ($href === null) {
                return []; // sin app.url no hay URLs absolutas: mejor nada que algo incorrecto
            }
            $out[] = ['hreflang' => $this->languages->languageOf((string) $locale), 'href' => $href];
            if ($locale === '') {
                $out[] = ['hreflang' => 'x-default', 'href' => $href];
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $page */
    private function pathOf(array $page): string
    {
        return $this->languages->path((string) $page['locale'], $this->isHome($page) ? null : (string) $page['slug']);
    }

    /** @return array<string, mixed>|null portada publicada de un idioma: la página de inicio o su traducción */
    private function homeIn(string $locale): ?array
    {
        $homeId = $this->settings->homePageId();
        if ($homeId === null) {
            return null;
        }
        if ($locale === '') {
            return $this->pages->findPublishedById($homeId);
        }
        $home = $this->pages->findById($homeId);
        $version = $home === null ? null : ($this->pages->translations($home['translation_of'] ?? $home['id'])[$locale] ?? null);
        return $version === null ? null : $this->pages->findPublishedById($version['id']);
    }

    /** @param array<string, mixed> $page ¿Es la página de inicio o una de sus traducciones? */
    private function isHome(array $page): bool
    {
        $homeId = $this->settings->homePageId();
        if ($homeId === null) {
            return false;
        }
        if ($page['id'] === $homeId) {
            return true;
        }
        $home = $this->pages->findById($homeId);
        $group = $home === null ? null : ($home['translation_of'] ?? $home['id']);
        return $group !== null && ($page['translation_of'] ?? $page['id']) === $group;
    }

    /** @param array<string, mixed> $page ¿Es la portada de la tienda (Tienda → Ajustes) o una de sus traducciones? */
    private function isShopHome(array $page): bool
    {
        $config = $this->settings->get('shop.config');
        $id = is_array($config) && is_int($config['home_page'] ?? null) ? $config['home_page'] : 0;
        if ($id <= 0 || !$this->modules->isActive('catalog')) {
            return false;
        }
        if ($page['id'] === $id) {
            return true;
        }
        $base = $this->pages->findById($id);
        $group = $base === null ? null : ($base['translation_of'] ?? $base['id']);
        return $group !== null && ($page['translation_of'] ?? $page['id']) === $group;
    }

    /** Portada provisional hasta que se elija una página de inicio. */
    private function welcome(): array
    {
        $name = $this->profile->name();
        return self::message($name, '<p>' . Escaper::html(t('El sitio está listo. Crea tu primera página en el panel y márcala como página de inicio.')) . '</p>'
            . '<p><a href="/admin">' . Escaper::html(t('Ir al panel de administración')) . '</a></p>');
    }

    /** @return array<string, mixed> página simple con la cabecera y el pie del sitio */
    private static function message(string $title, string $html): array
    {
        return [
            'version' => LayoutValidator::VERSION,
            'regions' => [
                'header' => ['part' => 'default'],
                'center_body' => ['style' => ['padding' => [48, 24, 48, 24]], 'spaces' => [[
                    'id' => 's_message1', 'type' => 'space',
                    'layout' => ['display' => 'flex', 'direction' => 'column', 'gap' => ['value' => 1, 'unit' => 'rem']],
                    'style' => ['max_width' => ['value' => 720, 'unit' => 'px']],
                    'children' => [
                        ['id' => 'w_message1', 'type' => 'widget', 'widget' => 'heading', 'props' => ['text' => mb_substr($title, 0, 200), 'level' => 1]],
                        ['id' => 'w_message2', 'type' => 'widget', 'widget' => 'text', 'props' => ['html' => $html]],
                    ],
                ]]],
                'footer' => ['part' => 'default'],
            ],
        ];
    }
}
