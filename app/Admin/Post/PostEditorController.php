<?php
declare(strict_types=1);

namespace Kalyx\Admin\Post;

use Kalyx\Admin\AuthenticateMiddleware;
use Kalyx\Admin\EditorResponses;
use Kalyx\Core\Application;
use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\I18n\Translator;
use Kalyx\Core\Security\Csrf;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Core\Security\Rbac;
use Kalyx\Core\View;
use Kalyx\Domain\Layout\LayoutDefaults;
use Kalyx\Domain\Layout\LayoutException;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\Layout\PageRenderer;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Layout\Style;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;
use Kalyx\Domain\Media\MediaService;
use Kalyx\Domain\Media\VideoUploadService;
use Kalyx\Domain\Post\PostException;
use Kalyx\Domain\Post\PostKind;
use Kalyx\Domain\Post\PostRepository;
use Kalyx\Domain\Post\PostService;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Editor visual del cuerpo de una entrada o noticia (v5, «modo artículo»): el mismo editor que las
 * páginas, trabajando solo sobre la columna de contenido. El cuerpo tiene la forma de una parte
 * ({version, style?, spaces}) y se guarda como revisión del borrador, con bloqueo optimista.
 *
 *   GET /admin/{módulo}/{id}/body   → 200 {revision_id, structure, widgets, style_schema} + ETag
 *   PUT /admin/{módulo}/{id}/body   (JSON, X-CSRF-Token, If-Match: "<revision>") body {structure, note?}
 */
abstract class PostEditorController
{
    use EditorResponses;

    private readonly View $templates;

    public function __construct(
        Application $app,
        private readonly PostRepository $posts,
        private readonly PostService $service,
        private readonly LayoutValidator $validator,
        private readonly PageRenderer $renderer,
        private readonly WidgetRegistry $widgets,
        private readonly RateLimiter $limiter,
        private readonly Csrf $csrf,
        private readonly SiteSettings $settings,
        private readonly Rbac $rbac,
        private readonly SiteLanguages $languages,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
        private readonly \Kalyx\Domain\Theme\ThemeService $themes,
    ) {
        $this->templates = new View($app->root() . '/app/Admin/templates/editor');
    }

    /** 'post' o 'news' */
    abstract protected function kind(): string;

    private function base(): string
    {
        return '/admin/' . PostKind::module($this->kind());
    }

    public function editor(Request $request): Response
    {
        $post = $this->target($request);
        $id = (int) $post['id'];
        $base = $this->base() . '/' . $id;
        return $this->html($this->templates->render('editor', [
            'nonce' => $this->nonce($request),
            'url' => static fn (string $path): string => $request->url($path),
            'title' => (string) $post['title'],
            'siteName' => $this->profile->name(),
            'config' => [
                'mode' => 'post',
                'postId' => $id,
                'region' => 'center_body',
                'title' => (string) $post['title'],
                'csrf' => $this->csrf->token(),
                'api' => $request->url($base . '/body'),
                'render' => $request->url($base . '/render'),
                'frame' => $request->url($base . '/editor/frame'),
                'preview' => $request->url($base . '/preview'),
                'translate' => null,
                'back' => $request->url($base . '/edit'),
                'partEditor' => null,
                'partsIndex' => null,
                'base' => rtrim($request->url('/'), '/') . '/',
                'parts' => [],
                'fonts' => $request->url('/assets/fonts/'),
                'typography' => $this->settings->typography(),
                'membership' => null,
                'media' => $this->rbac->can((int) ($this->actor($request)['id'] ?? 0), 'media.upload') ? [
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
            'themeCss' => $this->themes->css(),
            'url' => static fn (string $path): string => $request->url($path),
        ]));
    }

    public function render(Request $request): Response
    {
        $post = $this->target($request);
        if (($limited = $this->throttleRender($request, $this->limiter, \Kalyx\Admin\PageEditorController::RENDERS_PER_MINUTE)) !== null) {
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
        $errors = [];
        try {
            $this->validator->part($structure);
        } catch (LayoutException $e) {
            $errors = $e->errors();
        }
        $locale = (string) $post['locale'];
        $previous = Translator::current();
        Translator::use($this->languages->translator($locale));
        try {
            $rendered = $this->renderer->render(
                LayoutDefaults::partPreview($structure, 'center_body'),
                (new RenderContext($request->basePath(), true, true, $this->settings->typography()))->forPage(null, $this->languages->path($locale, null), $locale)
            );
        } finally {
            Translator::use($previous);
        }
        return self::json(['post_id' => (int) $post['id'], 'html' => $rendered->html, 'css' => $rendered->css, 'assets' => $rendered->assets, 'errors' => $errors]);
    }

    public function show(Request $request): Response
    {
        $post = $this->target($request);
        try {
            $draft = $this->service->draft((int) $post['id']);
        } catch (PostException $e) {
            return self::json(['error' => $e->getMessage()], $e->status());
        }
        return self::json([
            'revision_id' => $draft['revision_id'],
            'structure' => $draft['structure'],
            'widgets' => $this->widgets->catalog(),
            'style_schema' => Style::schema(),
        ])->withHeader('ETag', '"' . $draft['revision_id'] . '"');
    }

    public function update(Request $request): Response
    {
        $post = $this->target($request);
        if (!self::isJson($request)) {
            return self::json(['error' => t('Se esperaba Content-Type: application/json.')], 415);
        }
        $ifMatch = trim((string) $request->header('if-match'));
        if (!preg_match('/^(?:W\/)?"?(\d{1,18})"?$/', $ifMatch, $m)) {
            return self::json(['error' => t('Falta la cabecera If-Match con la revisión de partida (bloqueo optimista).')], 428);
        }
        try {
            $body = LayoutValidator::decode($request->body());
            if (!array_key_exists('structure', $body)) {
                throw new LayoutException([['path' => 'structure', 'message' => t('Falta "structure".')]]);
            }
            $note = isset($body['note']) && is_string($body['note']) ? $body['note'] : null;
            $result = $this->service->saveBody($this->actor($request), (int) $post['id'], $body['structure'], (int) $m[1], $note, $request->ip(), $request->userAgent());
        } catch (LayoutException $e) {
            return self::json(['error' => 'invalid', 'errors' => $e->errors()], $e->status());
        } catch (PostException $e) {
            if ($e->status() === 409 && $e->current() !== null) {
                return self::json(['error' => 'conflict', 'message' => $e->getMessage(), 'current_revision_id' => $e->current()], 409);
            }
            $errors = array_map(static fn (string|array $err): array => is_array($err) ? $err : ['path' => '', 'message' => $err], $e->errors());
            return self::json(['error' => $e->status() === 422 ? 'invalid' : 'rejected', 'errors' => $errors], $e->status());
        }
        return self::json($result)->withHeader('ETag', '"' . $result['revision_id'] . '"');
    }

    /** @return array<string, mixed> */
    private function target(Request $request): array
    {
        $id = (string) $request->attribute('id', '');
        $post = ctype_digit($id) && strlen($id) <= 18 ? $this->posts->find((int) $id) : null;
        if ($post === null || $post['kind'] !== $this->kind()) {
            throw new HttpException(404);
        }
        return $post;
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }
}
