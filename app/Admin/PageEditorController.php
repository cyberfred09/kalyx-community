<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Config;
use Kalyx\Core\I18n\Translator;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\Csrf;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Core\Security\Rbac;
use Kalyx\Core\View;
use Kalyx\Core\Application;
use Kalyx\Domain\Layout\LayoutException;
use Kalyx\Domain\Media\MediaService;
use Kalyx\Domain\Media\VideoUploadService;
use Kalyx\Domain\Layout\LayoutPartRepository;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\Layout\PageRenderer;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Page\PageRepository;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Editor visual de páginas (L2, docs/diseno/editor-visual.md). Permiso de ruta: page.edit.
 *
 * - editor(): la aplicación del editor (HTML + módulos ES).
 * - frame(): el documento del lienzo; se carga en <iframe sandbox="allow-same-origin"> sin
 *   scripts y el editor le inyecta el HTML y el CSS renderizados (ADR-0018).
 * - render(): renderiza un AST en memoria sin guardar nada (ni BD ni auditoría) y devuelve
 *   también los errores de la validación estricta con su ruta JSON.
 */
final class PageEditorController
{
    use EditorResponses;

    public const RENDERS_PER_MINUTE = 120;

    private readonly View $templates;

    public function __construct(
        Application $app,
        private readonly PageRepository $pages,
        private readonly LayoutPartRepository $parts,
        private readonly LayoutValidator $validator,
        private readonly PageRenderer $renderer,
        private readonly RateLimiter $limiter,
        private readonly Csrf $csrf,
        private readonly Config $config,
        private readonly SiteSettings $settings,
        private readonly Rbac $rbac,
        private readonly SiteLanguages $languages,
        private readonly \Kalyx\Domain\Page\AutoTranslation $auto,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
        private readonly \Kalyx\Domain\Theme\ThemeService $themes,
        private readonly \Kalyx\Domain\Layout\ContentAccessGate $access,
    ) {
        $this->templates = new View($app->root() . '/app/Admin/templates/editor');
    }

    public function editor(Request $request): Response
    {
        $page = $this->target($request);
        $id = $page['id'];
        return $this->html($this->templates->render('editor', [
            'nonce' => $this->nonce($request),
            'url' => static fn (string $path): string => $request->url($path),
            'title' => (string) $page['title'],
            'siteName' => $this->profile->name(),
            'versions' => $this->versions($request, $page),
            'config' => [
                'mode' => 'page',
                'pageId' => $id,
                'title' => (string) $page['title'],
                'csrf' => $this->csrf->token(),
                'api' => $request->url("/admin/pages/{$id}/layout"),
                'render' => $request->url("/admin/pages/{$id}/render"),
                'frame' => $request->url("/admin/pages/{$id}/editor/frame"),
                'preview' => $request->url("/admin/pages/{$id}/preview"),
                // «Volver a traducir toda la página» (traducción asistida, A5–A6): solo con el módulo activo.
                'translate' => $this->auto->get()?->editorConfig($page, static fn (string $path): string => $request->url($path)),
                'back' => $request->url("/admin/pages/{$id}/edit"),
                // Las partes se editan en su propio editor (E4), solo con layout.manage.
                'partEditor' => $this->canManageLayout($request) ? $request->url('/admin/layout/parts/') : null,
                'partsIndex' => $this->canManageLayout($request) ? $request->url('/admin/layout') : null,
                'base' => rtrim($request->url('/'), '/') . '/',
                'parts' => $this->partsMap(),
                'fonts' => $request->url('/assets/fonts/'),
                'typography' => $this->settings->typography(),
                // «Visible para» (contenido reservado, C12): solo con el módulo de membresías activo.
                'membership' => $this->access->active() ? ['plans' => '/admin/membership/plans/options'] : null,
                // Biblioteca de medios (L3a): solo con media.upload se eligen y suben archivos.
                'media' => $this->canUseMedia($request) ? [
                    'list' => $request->url('/admin/media/list'),
                    'upload' => $request->url('/admin/media'),
                    'library' => $request->url('/admin/media'),
                    'maxBytes' => MediaService::MAX_IMAGE_BYTES,
                    'videoUpload' => $request->url('/admin/media/uploads'),
                    'videoMaxBytes' => VideoUploadService::MAX_BYTES,
                ] : null,
            ],
        ]));
    }

    public function frame(Request $request): Response
    {
        $this->target($request);
        return $this->html($this->templates->render('frame', [
            'nonce' => $this->nonce($request),
            // Tema del sitio (V4-b): el lienzo se ve con sus colores y formas.
            'themeCss' => $this->themes->css(),
            'url' => static fn (string $path): string => $request->url($path),
        ]));
    }

    public function render(Request $request): Response
    {
        $page = $this->target($request);
        if (($limited = $this->throttleRender($request, $this->limiter, self::RENDERS_PER_MINUTE)) !== null) {
            return $limited;
        }
        if (!self::isJson($request)) {
            return self::json(['error' => t('Se esperaba Content-Type: application/json.')], 415);
        }
        try {
            $body = LayoutValidator::decode($request->body());
        } catch (LayoutException $e) {
            return self::json(['error' => 'invalid', 'errors' => $e->errors()], $e->status());
        }
        $structure = $body['structure'] ?? null;
        if (!is_array($structure)) {
            return self::json(['error' => 'invalid', 'errors' => [['path' => 'structure', 'message' => t('Falta "structure".')]]], 422);
        }

        // Errores de la validación estricta (lo que impediría guardar), con su ruta JSON.
        $errors = [];
        try {
            $this->validator->page($structure, $this->parts->regionOf(...));
        } catch (LayoutException $e) {
            $errors = $e->errors();
        }
        // El renderizado es tolerante: lo inválido no se pinta, el resto sí.
        // El lienzo, como el sitio, en el idioma de la página (M4): botones de formularios, etc.
        $locale = (string) ($page['locale'] ?? '');
        $previous = Translator::current();
        Translator::use($this->languages->translator($locale));
        try {
            $rendered = $this->renderer->render($structure, (new RenderContext($request->basePath(), true, true, $this->settings->typography()))->forPage((int) $page['id'], $this->languages->path($locale, (string) $page['slug']), $locale));
        } finally {
            Translator::use($previous);
        }

        return self::json([
            'page_id' => $page['id'],
            'html' => $rendered->html,
            'css' => $rendered->css,
            'assets' => $rendered->assets,
            'errors' => $errors,
        ]);
    }

    /**
     * Idioma de la página y sus otras versiones, para la barra del editor (M9). Vacío con un
     * solo idioma.
     *
     * @param array<string, mixed> $page
     * @return list<array{name: string, code: string, status: string|null, url: string|null, current: bool}>
     */
    private function versions(Request $request, array $page): array
    {
        if (!$this->languages->isMultilingual()) {
            return [];
        }
        $current = (string) ($page['locale'] ?? '');
        $group = $this->pages->translations($page['translation_of'] ?? $page['id']);
        $out = [];
        foreach ($this->languages->all() as $locale => $code) {
            $version = $group[(string) $locale] ?? null;
            $out[] = [
                'name' => $this->languages->name((string) $locale),
                'code' => strtoupper($code),
                'status' => $version['status'] ?? null,
                'url' => $version !== null && (string) $locale !== $current ? $request->url('/admin/pages/' . $version['id'] . '/editor') : null,
                'current' => (string) $locale === $current,
            ];
        }
        return $out;
    }

    private function canUseMedia(Request $request): bool
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        return $this->rbac->can((int) ($user['id'] ?? 0), 'media.upload');
    }

    private function canManageLayout(Request $request): bool
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        return $this->rbac->can((int) ($user['id'] ?? 0), 'layout.manage');
    }

    /** @return array<int, array{name: string, region: string}> nombres de las partes para el árbol y el inspector */
    private function partsMap(): array
    {
        $map = [];
        foreach ($this->parts->all() as $part) {
            $map[(int) $part['id']] = ['name' => (string) $part['name'], 'region' => (string) $part['region']];
        }
        return $map;
    }

    /** @return array<string, mixed> */
    private function target(Request $request): array
    {
        $id = (string) $request->attribute('id', '');
        $page = ctype_digit($id) && strlen($id) <= 18 ? $this->pages->findById((int) $id) : null;
        return $page ?? throw new HttpException(404);
    }
}
