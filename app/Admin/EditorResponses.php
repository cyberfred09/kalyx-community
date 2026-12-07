<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Middleware\SecurityHeadersMiddleware;
use Kalyx\Core\Security\RateLimiter;

defined('KALYX_ENTRY') || exit;

/**
 * Piezas comunes de los editores visuales de páginas y de partes (L2, ADR-0018):
 * respuestas sin caché, nonce de la CSP, límite de renderizados y lectura del cuerpo JSON.
 */
trait EditorResponses
{
    /** Límite compartido por los dos editores: 120 vistas previas por minuto y usuario. */
    private function throttleRender(Request $request, RateLimiter $limiter, int $perMinute): ?Response
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        $key = 'editor-render:' . (int) ($user['id'] ?? 0);
        if ($limiter->tooManyAttempts($key, $perMinute)) {
            return self::json(['error' => t('Demasiadas vistas previas seguidas. Espera unos segundos.')], 429)
                ->withHeader('Retry-After', (string) max(1, $limiter->availableIn($key)));
        }
        $limiter->hit($key, 60);
        return null;
    }

    private static function isJson(Request $request): bool
    {
        return str_starts_with(strtolower((string) $request->header('content-type')), 'application/json');
    }

    private function nonce(Request $request): string
    {
        return (string) $request->attribute(SecurityHeadersMiddleware::NONCE_ATTRIBUTE, '');
    }

    private function html(string $html): Response
    {
        return Response::html($html)
            ->withHeader('Cache-Control', 'no-store, max-age=0')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private static function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status)->withHeader('Cache-Control', 'no-store, max-age=0');
    }
}
