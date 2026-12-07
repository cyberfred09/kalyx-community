<?php
declare(strict_types=1);

namespace Kalyx\Core\Middleware;

use Kalyx\Core\Application;
use Kalyx\Core\Database\SchemaStatus;
use Kalyx\Core\Http\MiddlewareInterface;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\Escaper;

defined('KALYX_ENTRY') || exit;

/**
 * Mantenimiento mientras la base de datos no está al día con el código (ADR-0035).
 *
 * - Sitio público: 503 con Retry-After, sin ejecutar nada contra un esquema antiguo.
 * - Panel: solo entrar, salir y la pantalla «Actualizar la base de datos»; el resto lleva a ella.
 */
final class MaintenanceMiddleware implements MiddlewareInterface
{
    /** Rutas del panel que siguen disponibles con migraciones pendientes. */
    private const ADMIN_ALLOWED = ['/admin/login', '/admin/login/2fa', '/admin/logout', '/admin/update'];

    public function __construct(
        private readonly Application $app,
        private readonly SchemaStatus $schema,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        // Restaurando una copia (ADR-0050): todo en mantenimiento, también el panel.
        $restoring = $this->app->root() . '/storage/restoring.lock';
        if (is_file($restoring) && (int) @filemtime($restoring) > time() - 3600) {
            return $this->page($request);
        }
        if (!$this->app->isInstalled() || $this->schema->isCurrent()) {
            return $next($request);
        }
        $path = rtrim($request->path(), '/');
        if ($path === '/admin' || str_starts_with($path, '/admin/')) {
            if (in_array($path, self::ADMIN_ALLOWED, true)) {
                return $next($request);
            }
            return Response::redirect($request->url('/admin/update'));
        }
        return $this->page($request);
    }

    private function page(Request $request): Response
    {
        if (str_starts_with($request->path() . '/', '/api/') && class_exists(\Kalyx\Api\ApiProblem::class)) { // sin API en Community
            return \Kalyx\Api\ApiProblem::respond(503, t('Sitio en mantenimiento.'), [], ['Retry-After' => '300']);
        }
        if ($request->wantsJson()) {
            return Response::json(['error' => t('Sitio en mantenimiento.')], 503)->withHeader('Retry-After', '300');
        }
        $nonce = Escaper::attr($request->attribute(SecurityHeadersMiddleware::NONCE_ATTRIBUTE, ''));
        $lang = Escaper::attr(\Kalyx\Core\I18n\Translator::current()->locale());
        $title = Escaper::html(t('En mantenimiento'));
        $heading = Escaper::html(t('Estamos actualizando el sitio'));
        $retry = Escaper::html(t('Vuelve a intentarlo en unos minutos.'));
        return Response::html(<<<HTML
            <!DOCTYPE html>
            <html lang="{$lang}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex"><title>{$title}</title>
            <style nonce="{$nonce}">
            body{font-family:system-ui,sans-serif;background:#f8fafc;color:#0f172a;display:grid;place-items:center;min-height:100vh;margin:0;padding:1rem}
            main{max-width:32rem;text-align:center}h1{font-size:1.6rem;margin:0 0 .5rem}p{color:#475569;line-height:1.5}
            </style></head>
            <body><main><h1>{$heading}</h1><p>{$retry}</p></main></body></html>
            HTML, 503)
            ->withHeader('Retry-After', '300')
            ->withHeader('Cache-Control', 'no-store');
    }
}
