<?php
declare(strict_types=1);

namespace Modules\Translation\Admin;

use Kalyx\Admin\AuthenticateMiddleware;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Domain\Page\PageException;
use Modules\Translation\Domain\TranslationService;

defined('KALYX_ENTRY') || exit;

/**
 * API JSON del editor para traducir una página (page.edit): con el proveedor configurado, o
 * pidiendo los textos y devolviéndolos traducidos por el navegador. Bloqueo optimista con la
 * revisión que tiene abierta el editor.
 */
final class TranslationPageController
{
    public function __construct(
        private readonly TranslationService $service,
        private readonly \Kalyx\Domain\Layout\LayoutPartRepository $parts,
    ) {
    }

    public function retranslate(Request $request): Response
    {
        return $this->guard($request, function (int $id, array $body) use ($request): Response {
            $this->service->retranslate($this->actor($request), $id, self::revision($body), $request->ip(), $request->userAgent());
            return self::json(['ok' => true]);
        });
    }

    public function block(Request $request): Response
    {
        return $this->guard($request, function (int $id, array $body) use ($request): Response {
            $str = static fn (string $k): string => is_string($body[$k] ?? null) ? $body[$k] : '';
            $props = $this->service->translateBlock($this->actor($request), $id, $body['node'] ?? null, $str('from'), $str('to'), $request->ip(), $request->userAgent(), $str('provider'));
            return self::json(['props' => $props]);
        });
    }

    /** «Traducir este bloque» en el editor de una parte (layout.manage). */
    public function partBlock(Request $request): Response
    {
        return $this->guard($request, function (int $id, array $body) use ($request): Response {
            if ($this->parts->findById($id) === null) {
                return self::json(['error' => t('La parte no existe.')], 404);
            }
            $str = static fn (string $k): string => is_string($body[$k] ?? null) ? $body[$k] : '';
            $props = $this->service->translateBlock($this->actor($request), $id, $body['node'] ?? null, $str('from'), $str('to'), $request->ip(), $request->userAgent(), $str('provider'), 'layout_part');
            return self::json(['props' => $props]);
        });
    }

    public function job(Request $request): Response
    {
        return $this->guard($request, fn (int $id, array $body): Response => self::json($this->service->browserJob($id, self::revision($body))));
    }

    public function apply(Request $request): Response
    {
        return $this->guard($request, function (int $id, array $body) use ($request): Response {
            $this->service->applyBrowser($this->actor($request), $id, self::revision($body), $body['texts'] ?? null, $request->ip(), $request->userAgent());
            return self::json(['ok' => true]);
        });
    }

    /** @param \Closure(int, array<string, mixed>): Response $fn */
    private function guard(Request $request, \Closure $fn): Response
    {
        $id = (string) $request->attribute('id', '');
        if (!ctype_digit($id) || strlen($id) > 9) {
            return self::json(['error' => t('La página no existe.')], 404);
        }
        if (!str_starts_with(strtolower((string) $request->header('content-type', '')), 'application/json') || strlen($request->body()) > 1_000_000) {
            return self::json(['error' => t('Se esperaba Content-Type: application/json.')], 415);
        }
        $body = json_decode($request->body(), true, 8);
        try {
            return $fn((int) $id, is_array($body) ? $body : []);
        } catch (PageException $e) {
            return self::json(['error' => implode(' ', $e->messages())], $e->status());
        }
    }

    /** @param array<string, mixed> $body */
    private static function revision(array $body): int
    {
        return is_int($body['revision'] ?? null) ? $body['revision'] : 0;
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data, int $status = 200): Response
    {
        return Response::json($data, $status)->withHeader('Cache-Control', 'no-store');
    }
}
