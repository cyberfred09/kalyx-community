<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\Csrf;
use Kalyx\Domain\Menu\MenuException;
use Kalyx\Domain\Menu\MenuRepository;
use Kalyx\Domain\Menu\MenuService;
use Kalyx\Domain\Menu\MenuTree;
use Kalyx\Domain\Menu\MenuUsage;

defined('KALYX_ENTRY') || exit;

/**
 * Gestor de menús (L4a, docs/diseno/menus.md N4): listado con dónde se usa cada uno, crear,
 * editor del árbol (guardado por JSON con bloqueo optimista) y borrar si no se usa.
 * Todas las rutas exigen menu.manage.
 */
final class MenuController
{
    public function __construct(
        private readonly AdminView $view,
        private readonly MenuRepository $menus,
        private readonly MenuService $service,
        private readonly MenuUsage $usage,
        private readonly Connection $db,
        private readonly Csrf $csrf,
        private readonly \Kalyx\Domain\Site\SiteLanguages $languages,
        private readonly \Kalyx\Domain\Page\AutoTranslation $auto,
        private readonly \Kalyx\Site\Post\PostLinks $postLinks,
    ) {
    }

    public function index(Request $request): Response
    {
        $usage = $this->usage->all();
        $all = $this->menus->all();
        $names = array_column($all, 'name', 'id');
        // Idiomas que ya tiene el grupo de cada menú (original + versiones): solo se ofrecen los que faltan.
        $groupLocales = [];
        foreach ($all as $m) {
            $groupLocales[MenuRepository::groupOf($m)][$m['locale']] = true;
        }
        $rows = array_map(static fn (array $m): array => $m + ['count' => MenuTree::count($m['items']), 'usage' => $usage[$m['id']] ?? [],
            'original_name' => $m['translation_of'] !== null ? ($names[$m['translation_of']] ?? null) : null,
            'group_locales' => $groupLocales[MenuRepository::groupOf($m)] ?? []], $all);
        $originals = array_values(array_filter($all, static fn (array $m): bool => $m['locale'] === '' && $m['translation_of'] === null));
        $langs = [];
        if ($this->languages->isMultilingual()) {
            foreach (array_keys($this->languages->all()) as $locale) {
                $langs[(string) $locale] = $this->languages->name((string) $locale);
            }
        }
        return $this->view->page($request, 'menus/index', t('Menús'), ['menus' => $rows, 'max' => MenuService::MAX_MENUS, 'langs' => $langs, 'originals' => $originals,
            'autoTranslate' => $langs !== [] ? $this->auto->get()?->providerLabel() : null]);
    }

    /** «Crear versión en <idioma>» (ADR-0043, M8); idioma de la lista cerrada. */
    public function copyForLocale(Request $request): Response
    {
        $menu = $this->target($request);
        $input = (string) $request->input('locale', '');
        $locale = null;
        foreach (array_keys($this->languages->all()) as $pageLocale) {
            if ($input === (string) $pageLocale && $this->languages->isMultilingual()) {
                $locale = (string) $pageLocale;
            }
        }
        try {
            if ($locale === null) {
                throw new MenuException(['name' => t('Idioma no disponible.')]);
            }
            $id = $this->service->copyForLocale($this->actor($request), $menu['id'], $locale, $this->languages->name($locale), $request->ip(), $request->userAgent());
        } catch (MenuException $e) {
            return $this->back($request, $e);
        }
        // «Crear y traducir»: se traducen las etiquetas; si falla, la copia queda con las originales.
        $translator = $request->input('auto') === '1' ? $this->auto->get() : null;
        if ($translator !== null) {
            try {
                $copy = $this->menus->find($id) ?? throw new MenuException(['menu' => t('El menú no existe.')], 404);
                $labels = [];
                $collect = static function (array $items) use (&$collect, &$labels): void {
                    foreach ($items as $item) {
                        $labels[] = (string) $item['label'];
                        $collect($item['children'] ?? []);
                    }
                };
                $collect($copy['items']);
                $done = $translator->translateTexts($this->actor($request), $labels, $this->languages->languageOf((string) ($menu['locale'] ?? '')),
                    $this->languages->languageOf($locale), 'menu', $id, $request->ip(), $request->userAgent());
                $this->service->relabel($this->actor($request), $id, $done, $request->ip(), $request->userAgent());
                $this->view->flash('ok', t('Versión del menú creada y traducida con {proveedor}: revisa sus textos y colócala en la cabecera o el pie de ese idioma.', ['proveedor' => $translator->providerLabel()]));
            } catch (MenuException | \Kalyx\Domain\Page\PageException $e) {
                $this->view->flash('fail', t('La traducción automática no se pudo hacer: {motivo} El menú tiene los textos originales.', ['motivo' => $e instanceof MenuException ? implode(' ', $e->errors()) : implode(' ', $e->messages())]));
            }
            return Response::redirect($request->url("/admin/menus/{$id}/edit"));
        }
        $this->view->flash('ok', t('Versión del menú creada: traduce sus textos y colócala en la cabecera o el pie de ese idioma.'));
        return Response::redirect($request->url("/admin/menus/{$id}/edit"));
    }

    /** Opciones del selector del widget «Menú» (inspector del editor visual). */
    public function options(Request $request): Response
    {
        return self::json(['items' => array_map(static fn (array $m): array => ['id' => $m['id'], 'name' => $m['name']], $this->menus->all())]);
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->service->create($this->actor($request), (string) $request->input('name', ''), $request->ip(), $request->userAgent());
        } catch (MenuException $e) {
            return $this->back($request, $e);
        }
        $this->view->flash('ok', t('Menú creado. Añade páginas, enlaces o encabezados y guarda.'));
        return Response::redirect($request->url("/admin/menus/{$id}/edit"));
    }

    public function edit(Request $request): Response
    {
        $menu = $this->target($request);
        return $this->view->page($request, 'menus/edit', $menu['name'], [
            'menu' => $menu,
            'config' => [
                'save' => $request->url("/admin/menus/{$menu['id']}"),
                'csrf' => $this->csrf->token(),
                'menu' => ['name' => $menu['name'], 'items' => $menu['items'], 'revision' => MenuService::revision($menu)],
                // Con varios idiomas, cada página lleva su código para distinguir «About» de «About · EN».
                'pages' => array_map(fn (array $p): array => ['id' => (int) $p['id'],
                    'title' => (string) $p['title'] . ($this->languages->isMultilingual() ? ' · ' . strtoupper($this->languages->languageOf((string) $p['locale'])) : ''),
                    'slug' => ltrim($this->languages->path((string) $p['locale'], (string) $p['slug']), '/'), 'published' => $p['status'] === 'published'],
                    $this->db->select('SELECT id, title, slug, status, locale FROM pages ORDER BY title, id LIMIT 1000')),
                // Rutas del sitio que no son páginas (V5-b): archivo, categorías y entradas o noticias.
                'links' => $this->postLinks->suggestions(),
                'limits' => ['depth' => MenuTree::MAX_DEPTH, 'items' => MenuTree::MAX_ITEMS, 'label' => MenuTree::MAX_LABEL, 'url' => MenuTree::MAX_URL],
            ],
            'usage' => $this->usage->of($menu['id']),
        ]);
    }

    public function save(Request $request): Response
    {
        $menu = $this->target($request);
        $input = json_decode($request->body(), true);
        if (!is_array($input)) {
            return self::json(['error' => t('Petición no válida.')], 422);
        }
        try {
            $result = $this->service->save($this->actor($request), $menu['id'], $input, $request->ip(), $request->userAgent());
        } catch (MenuException $e) {
            return self::json(['error' => $e->getMessage(), 'errors' => (object) $e->errors()], $e->status());
        }
        return self::json(['ok' => true] + $result);
    }

    public function delete(Request $request): Response
    {
        $menu = $this->target($request);
        try {
            $this->service->delete($this->actor($request), $menu['id'], $request->ip(), $request->userAgent());
        } catch (MenuException $e) {
            return $this->back($request, $e);
        }
        $this->view->flash('ok', t('Menú «{nombre}» borrado.', ['nombre' => $menu['name']]));
        return Response::redirect($request->url('/admin/menus'));
    }

    /** @return array{id: int, name: string, items: list<array<string, mixed>>, updated_at: ?string} */
    private function target(Request $request): array
    {
        return $this->menus->find((int) $request->attribute('id')) ?? throw new \Kalyx\Core\Http\HttpException(404);
    }

    /** @return array<string, mixed> */
    /** Enlaza (o desenlaza) un menú de otro idioma como versión de un menú del idioma principal. */
    public function link(Request $request): Response
    {
        $menu = $this->target($request);
        $original = (int) $request->input('original', 0);
        try {
            $this->service->link($this->actor($request), $menu['id'], $original > 0 ? $original : null, $request->ip(), $request->userAgent());
        } catch (MenuException $e) {
            return $this->back($request, $e);
        }
        $this->view->flash('ok', $original > 0 ? t('Menú enlazado: en ese idioma, el widget «Menú» mostrará esta versión.') : t('Menú desenlazado.'));
        return Response::redirect($request->url('/admin/menus'));
    }

    private function actor(Request $request): array
    {
        return (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }

    private function back(Request $request, MenuException $e): Response
    {
        foreach ($e->errors() as $message) {
            $this->view->flash('fail', $message);
        }
        return Response::redirect($request->url('/admin/menus'));
    }

    private static function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status)->withHeader('Cache-Control', 'no-store, max-age=0');
    }
}
