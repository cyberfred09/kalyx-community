<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Application;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\View;
use Kalyx\Domain\Layout\Fonts;
use Kalyx\Domain\Theme\ThemeCatalog;
use Kalyx\Domain\Theme\ThemeCss;
use Kalyx\Domain\Theme\ThemeException;
use Kalyx\Domain\Theme\ThemeService;
use Kalyx\Domain\Theme\ThemeTokens;
use Kalyx\Site\SiteView;

defined('KALYX_ENTRY') || exit;

/**
 * Diseño → Tema (v4, V4-b; diseño B2): galería de temas, editor de fichas con vista previa en
 * vivo, temas personalizados, exportar e importar. Todo con layout.manage.
 */
final class ThemeController
{
    private readonly View $templates;

    public function __construct(
        Application $app,
        private readonly ThemeService $themes,
        private readonly AdminView $view,
        private readonly SiteView $site,
    ) {
        $this->templates = new View($app->root() . '/app/Admin/templates/theme');
    }

    public function index(Request $request): Response
    {
        $active = $this->themes->active();
        // Lo que se edita: ?from=clave o custom:{id}; por defecto, el tema activo.
        $from = (string) $request->query('from', '');
        $editing = ['key' => $active['key'], 'name' => $active['name'], 'base' => $active['base'], 'custom' => $active['custom'], 'tokens' => $active['tokens']];
        if (ThemeCatalog::exists($from)) {
            $t = ThemeCatalog::get($from);
            $editing = ['key' => $t['key'], 'name' => $t['name'], 'base' => $t['key'], 'custom' => null, 'tokens' => $t['tokens']];
        } elseif (preg_match('/^custom:(\d{1,18})$/D', $from, $m) && ($c = $this->themes->custom((int) $m[1])) !== null) {
            $editing = ['key' => $from, 'name' => $c['name'], 'base' => $c['base'], 'custom' => $c['id'], 'tokens' => $c['tokens']];
        }
        return $this->view->page($request, 'theme/index', t('Tema del sitio'), [
            'catalog' => ThemeCatalog::all(),
            'customs' => $this->themes->customs(),
            'active' => $active,
            'chosen' => $this->themes->chosen(),
            'editing' => $editing,
            'fonts' => Fonts::schema(),
            'categories' => array_map('t', Fonts::CATEGORIES),
        ]);
    }

    public function activate(Request $request): Response
    {
        try {
            $this->themes->activate($this->actor($request), (string) $request->input('theme', ''), $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Tema aplicado: ya se ve en todo el sitio. Las páginas no cambian, solo colores, formas y fuentes.'));
        } catch (ThemeException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
        }
        return Response::redirect($request->url('/admin/layout/theme'), 303);
    }

    public function save(Request $request): Response
    {
        $id = (string) $request->input('id', '');
        $asNew = $request->input('as_new') === '1';
        try {
            $tokens = ThemeTokens::fromForm($request->allInput());
            $saved = $this->themes->save($this->actor($request), $id !== '' && !$asNew ? (int) $id : null, (string) $request->input('name', ''),
                (string) $request->input('base', ''), $tokens, $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Tema guardado y aplicado en todo el sitio.'));
            return Response::redirect($request->url('/admin/layout/theme?from=custom:' . $saved . '#editor'), 303);
        } catch (ThemeException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
            return Response::redirect($request->url('/admin/layout/theme#editor'), 303);
        }
    }

    public function delete(Request $request): Response
    {
        $id = (string) $request->attribute('id', '');
        try {
            $this->themes->delete($this->actor($request), ctype_digit($id) && strlen($id) <= 18 ? (int) $id : 0, $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Tema borrado.'));
        } catch (ThemeException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
        }
        return Response::redirect($request->url('/admin/layout/theme'), 303);
    }

    /** Variables CSS de las fichas del formulario, para la vista previa en vivo (JSON). */
    public function variables(Request $request): Response
    {
        try {
            return Response::json(['ok' => true] + ThemeCss::variables(ThemeTokens::fromForm($request->allInput())));
        } catch (ThemeException $e) {
            return Response::json(['ok' => false, 'errors' => $e->messages()], 422);
        }
    }

    /** Página de muestra del sitio para la vista previa (con su cabecera y pie). */
    public function sample(Request $request): Response
    {
        $font = static fn (mixed $k): ?string => is_string($k) && Fonts::exists($k) ? $k : null;
        $typography = $request->query('font_body') !== null || $request->query('font_headings') !== null
            ? ['body' => $font($request->query('font_body')), 'headings' => $font($request->query('font_headings'))] : null;
        $html = $this->templates->render('sample');
        return $this->site->system($request, t('Así se verá tu sitio'), $html, $typography !== null ? ['typography' => $typography] : [])
            ->withHeader('Cache-Control', 'no-store, max-age=0');
    }

    public function export(Request $request): Response
    {
        $data = $this->themes->export();
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $data['name']) ?: 'tema')), '-') ?: 'tema';
        return Response::text((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n")
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="kalyx-tema-' . $slug . '.json"')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    public function import(Request $request): Response
    {
        $file = $request->files()['theme'] ?? null;
        $json = is_array($file) && ($file['error'] ?? 1) === UPLOAD_ERR_OK && is_file((string) $file['tmp_name']) && filesize((string) $file['tmp_name']) <= 20000
            ? (string) file_get_contents((string) $file['tmp_name']) : '';
        try {
            $id = $this->themes->import($this->actor($request), $json, $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Tema importado y aplicado.'));
            return Response::redirect($request->url('/admin/layout/theme?from=custom:' . $id . '#editor'), 303);
        } catch (ThemeException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
            return Response::redirect($request->url('/admin/layout/theme#importar'), 303);
        }
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }
}
