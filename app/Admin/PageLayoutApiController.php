<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Domain\Layout\LayoutException;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\Layout\Style;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;
use Kalyx\Domain\Page\PageException;
use Kalyx\Domain\Page\PageRepository;
use Kalyx\Domain\Page\PageService;

defined('KALYX_ENTRY') || exit;

/**
 * API JSON de la estructura de una página (docs/diseno/layout-engine.md §8).
 * Es el contrato del editor visual (L2). Permiso de ruta: page.edit.
 *
 *   GET /admin/pages/{id}/layout   → 200 {revision_id, structure, widgets, style_schema} + ETag
 *   PUT /admin/pages/{id}/layout   (application/json, X-CSRF-Token, If-Match: "<revision>")
 *       body {structure, note?} → 200 {revision_id, unchanged} · 409 · 413 · 415 · 422 · 428
 */
final class PageLayoutApiController
{
    public function __construct(
        private readonly PageRepository $pages,
        private readonly PageService $service,
        private readonly WidgetRegistry $widgets,
    ) {
    }

    public function show(Request $request): Response
    {
        $page = $this->target($request);
        try {
            $draft = $this->service->draft($page['id']);
        } catch (PageException $e) {
            return self::error($e->getMessage(), $e->status());
        }
        return self::json([
            'revision_id' => $draft['revision_id'],
            'structure' => $draft['structure'],
            'widgets' => $this->widgets->catalog(),
            'style_schema' => Style::schema(),
        ])
            ->withHeader('ETag', '"' . $draft['revision_id'] . '"');
    }

    public function update(Request $request): Response
    {
        $page = $this->target($request);
        if (!str_starts_with(strtolower((string) $request->header('content-type')), 'application/json')) {
            return self::error(t('Se esperaba Content-Type: application/json.'), 415);
        }
        $ifMatch = trim((string) $request->header('if-match'));
        if (!preg_match('/^(?:W\/)?"?(\d{1,18})"?$/', $ifMatch, $m)) {
            return self::error(t('Falta la cabecera If-Match con la revisión de partida (bloqueo optimista).'), 428);
        }

        try {
            $body = LayoutValidator::decode($request->body());
            if (!array_key_exists('structure', $body)) {
                throw new LayoutException([['path' => 'structure', 'message' => t('Falta "structure".')]]);
            }
            $note = isset($body['note']) && is_string($body['note']) ? $body['note'] : null;
            $result = $this->service->saveLayout(
                (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE),
                $page['id'], $body['structure'], (int) $m[1], $note, $request->ip(), $request->userAgent()
            );
        } catch (LayoutException $e) {
            return self::json(['error' => 'invalid', 'errors' => $e->errors()], $e->status());
        } catch (PageException $e) {
            if ($e->status() === 409) {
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
        $page = ctype_digit($id) && strlen($id) <= 18 ? $this->pages->findById((int) $id) : null;
        return $page ?? throw new HttpException(404);
    }

    private static function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status)->withHeader('Cache-Control', 'no-store, max-age=0');
    }

    private static function error(string $message, int $status): Response
    {
        return self::json(['error' => $message], $status);
    }
}
