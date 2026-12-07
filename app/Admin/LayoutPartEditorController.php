<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Application;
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
use Kalyx\Domain\Layout\LayoutDefaults;
use Kalyx\Domain\Layout\LayoutException;
use Kalyx\Domain\Media\MediaService;
use Kalyx\Domain\Media\VideoUploadService;
use Kalyx\Domain\Layout\LayoutPartRepository;
use Kalyx\Domain\Layout\LayoutPartService;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\Layout\PageRenderer;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Layout\Style;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;
use Kalyx\Domain\Page\PageException;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Editor visual de partes reutilizables (L2c, E4 de docs/diseno/editor-visual.md).
 * Permiso de ruta: layout.manage. Es el mismo editor que el de páginas, en «modo parte».
 *
 *   GET /admin/layout/parts/{id}/editor           → aplicación del editor
 *   GET /admin/layout/parts/{id}/editor/frame     → marco del lienzo (sin scripts, ADR-0018)
 *   POST /admin/layout/parts/{id}/render          → vista previa sin guardar (CSRF, 256 KB, 120/min)
 *   GET /admin/layout/parts/{id}/structure        → 200 {structure_hash, structure, name, region, usage, widgets, style_schema} + ETag
 *   PUT /admin/layout/parts/{id}/structure        (application/json, X-CSRF-Token, If-Match: "<structure_hash>")
 *       body {structure} → 200 {structure_hash, unchanged, usage} · 409 · 413 · 415 · 422 · 428
 *
 * Las partes no tienen borrador (ADR-0014): guardar publica el cambio en todas las páginas que
 * la usan, y la respuesta dice cuántas son.
 */
final class LayoutPartEditorController
{
    use EditorResponses;

    private const REGION_LABELS = ['header' => /* @t */ 'Cabecera', 'footer' => /* @t */ 'Pie', 'sidebar' => /* @t */ 'Sidebar'];

    private readonly View $templates;

    public function __construct(
        Application $app,
        private readonly LayoutPartRepository $parts,
        private readonly LayoutPartService $service,
        private readonly LayoutValidator $validator,
        private readonly PageRenderer $renderer,
        private readonly WidgetRegistry $widgets,
        private readonly RateLimiter $limiter,
        private readonly SiteLanguages $languages,
        private readonly \Kalyx\Domain\Page\AutoTranslation $auto,
        private readonly Csrf $csrf,
        private readonly Config $config,
        private readonly SiteSettings $settings,
        private readonly Rbac $rbac,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
        private readonly \Kalyx\Domain\Theme\ThemeService $themes,
        private readonly \Kalyx\Domain\Layout\ContentAccessGate $access,
    ) {
        $this->templates = new View($app->root() . '/app/Admin/templates/editor');
    }

    public function editor(Request $request): Response
    {
        $part = $this->target($request);
        $id = (int) $part['id'];
        $title = t(self::REGION_LABELS[$part['region']]) . ' · ' . $part['name'];
        return $this->html($this->templates->render('editor', [
            'nonce' => $this->nonce($request),
            'url' => static fn (string $path): string => $request->url($path),
            'title' => $title,
            'siteName' => $this->profile->name(),
            'config' => [
                'mode' => 'part',
                'partId' => $id,
                // «Traducir este bloque» (traducción asistida): solo con el módulo activo.
                'translate' => $this->auto->get()?->partEditorConfig($part, static fn (string $path): string => $request->url($path)),
                'region' => (string) $part['region'],
                'title' => $title,
                'csrf' => $this->csrf->token(),
                'api' => $request->url("/admin/layout/parts/{$id}/structure"),
                'render' => $request->url("/admin/layout/parts/{$id}/render"),
                'frame' => $request->url("/admin/layout/parts/{$id}/editor/frame"),
                'preview' => null,
                'back' => $request->url("/admin/layout/parts/{$id}/edit"),
                'partEditor' => null,
                'partsIndex' => $request->url('/admin/layout'),
                'base' => rtrim($request->url('/'), '/') . '/',
                'parts' => [],
                'fonts' => $request->url('/assets/fonts/'),
                'typography' => $this->settings->typography(),
                // «Visible para» (C12) también en las partes (p. ej. un enlace solo para miembros en la cabecera).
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
        $part = $this->target($request);
        if (($limited = $this->throttleRender($request, $this->limiter, PageEditorController::RENDERS_PER_MINUTE)) !== null) {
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

        // Errores de la validación estricta de la parte (lo que impediría guardar), con ruta relativa a la parte.
        $errors = [];
        try {
            $this->validator->part($structure);
        } catch (LayoutException $e) {
            $errors = $e->errors();
        }
        // Una parte de otro idioma se ve en ese idioma (selector, menús, textos del sistema).
        $locale = (string) ($part['locale'] ?? '');
        $previous = Translator::current();
        Translator::use($this->languages->translator($locale));
        try {
            $rendered = $this->renderer->render(
                LayoutDefaults::partPreview($structure, (string) $part['region']),
                (new RenderContext($request->basePath(), true, true, $this->settings->typography()))->forPage(null, $this->languages->path($locale, null), $locale)
            );
        } finally {
            Translator::use($previous);
        }

        return self::json([
            'part_id' => (int) $part['id'],
            'html' => $rendered->html,
            'css' => $rendered->css,
            'assets' => $rendered->assets,
            'errors' => $errors,
        ]);
    }

    public function show(Request $request): Response
    {
        $part = $this->target($request);
        return self::json([
            'structure_hash' => (string) $part['structure_hash'],
            'structure' => $this->validator->tidy($part['structure'], true),
            'name' => (string) $part['name'],
            'region' => (string) $part['region'],
            'usage' => count($this->service->usage($part)),
            'is_default' => $part['is_default'] === true,
            'widgets' => $this->widgets->catalog(),
            'style_schema' => Style::schema(),
        ])->withHeader('ETag', '"' . $part['structure_hash'] . '"');
    }

    public function update(Request $request): Response
    {
        $part = $this->target($request);
        if (!self::isJson($request)) {
            return self::json(['error' => t('Se esperaba Content-Type: application/json.')], 415);
        }
        $ifMatch = trim((string) $request->header('if-match'));
        if (!preg_match('/^(?:W\/)?"?([a-f0-9]{64})"?$/', $ifMatch, $m)) {
            return self::json(['error' => t('Falta la cabecera If-Match con el hash de partida (bloqueo optimista).')], 428);
        }

        try {
            $body = LayoutValidator::decode($request->body());
            if (!array_key_exists('structure', $body)) {
                throw new LayoutException([['path' => 'structure', 'message' => t('Falta "structure".')]]);
            }
            // Desde el editor solo cambia la estructura: el nombre se conserva.
            $result = $this->service->update(
                (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE),
                (int) $part['id'], (string) $part['name'], $body['structure'], $m[1], $request->ip(), $request->userAgent()
            );
        } catch (LayoutException $e) {
            return self::json(['error' => 'invalid', 'errors' => $e->errors()], $e->status());
        } catch (PageException $e) {
            if ($e->status() === 409) {
                return self::json(['error' => 'conflict', 'message' => $e->getMessage(), 'current_hash' => $e->current()], 409);
            }
            $errors = array_map(static fn (string|array $err): array => is_array($err) ? $err : ['path' => '', 'message' => $err], $e->errors());
            return self::json(['error' => $e->status() === 422 ? 'invalid' : 'rejected', 'errors' => $errors], $e->status());
        }
        $fresh = $this->parts->findById((int) $part['id']) ?? $part;
        return self::json($result + ['usage' => count($this->service->usage($fresh))])
            ->withHeader('ETag', '"' . $result['structure_hash'] . '"');
    }

    private function canUseMedia(Request $request): bool
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        return $this->rbac->can((int) ($user['id'] ?? 0), 'media.upload');
    }

    /** @return array<string, mixed> */
    private function target(Request $request): array
    {
        $id = (string) $request->attribute('id', '');
        $part = ctype_digit($id) && strlen($id) <= 9 ? $this->parts->findById((int) $id) : null;
        return $part ?? throw new HttpException(404);
    }
}
