<?php
declare(strict_types=1);

namespace Kalyx\Core\Middleware;

use Kalyx\Core\Http\MiddlewareInterface;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;

defined('KALYX_ENTRY') || exit;

/**
 * Cabeceras de seguridad centralizadas y CSP basada en nonce por petición.
 * Las plantillas usan $request->attribute('csp_nonce') en sus <script>/<style>.
 */
final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public const NONCE_ATTRIBUTE = 'csp_nonce';
    /**
     * Cabecera interna con los orígenes de marcos que necesita esta respuesta (incrustados de
     * una página, ADR-0028). Se convierte en frame-src de la CSP y nunca sale al navegador.
     */
    public const FRAME_SRC_HEADER = 'X-Kalyx-Frame-Src';
    private const ORIGIN = '~^https://[a-z0-9.-]+\.[a-z]{2,}$~';
    /**
     * Cabecera interna con un perfil de CSP ampliado para una sola página (nunca sale al navegador).
     * `google-picker` (V3-d2): el selector de Google Drive y el token de Google Identity Services en
     * la colección de la base de conocimiento. Orígenes fijos de Google; COOP permite la ventana
     * emergente de Google; style-src-attr porque el selector pinta su diálogo con estilos en línea.
     */
    public const PROFILE_HEADER = 'X-Kalyx-Csp-Profile';
    private const PROFILES = [
        'google-picker' => [
            'script' => ['https://apis.google.com', 'https://accounts.google.com', 'https://www.gstatic.com'],
            'style' => ['https://accounts.google.com'],
            'frame' => ['https://docs.google.com', 'https://drive.google.com', 'https://accounts.google.com', 'https://content.googleapis.com'],
            'connect' => ['https://accounts.google.com', 'https://www.googleapis.com', 'https://content.googleapis.com'],
            'img' => ['https://ssl.gstatic.com', 'https://www.gstatic.com', 'https://lh3.googleusercontent.com'],
            'style_attr' => true,
            'coop' => 'same-origin-allow-popups',
        ],
    ];

    public function process(Request $request, callable $next): Response
    {
        $nonce = base64_encode(random_bytes(18));
        $response = $next($request->withAttribute(self::NONCE_ATTRIBUTE, $nonce));
        $frames = array_values(array_filter(explode(' ', (string) $response->header(self::FRAME_SRC_HEADER)),
            static fn (string $o): bool => (bool) preg_match(self::ORIGIN, $o)));
        $response = $response->withoutHeader(self::FRAME_SRC_HEADER);
        $p = self::PROFILES[(string) $response->header(self::PROFILE_HEADER)] ?? [];
        $response = $response->withoutHeader(self::PROFILE_HEADER);
        $frames = array_values(array_unique([...$frames, ...($p['frame'] ?? [])]));
        $extra = static fn (string $k): string => isset($p[$k]) ? ' ' . implode(' ', $p[$k]) : '';

        $headers = [
            'Content-Security-Policy' => implode('; ', [
                "default-src 'self'",
                "script-src 'self' 'nonce-{$nonce}'" . $extra('script'),
                "style-src 'self' 'nonce-{$nonce}'" . $extra('style'),
                ...(($p['style_attr'] ?? false) ? ["style-src-attr 'unsafe-inline'"] : []),
                "img-src 'self' data: blob:" . $extra('img'), // sin https: (ZAP 10055): las imágenes salen de la biblioteca de medios
                "font-src 'self' data:",
                "connect-src 'self'" . $extra('connect'),
                "object-src 'none'",
                "base-uri 'self'",
                "form-action 'self'",
                "frame-ancestors 'self'",
                // Sin incrustados: frame-src hereda default-src 'self'.
                ...($frames !== [] ? ['frame-src ' . implode(' ', array_unique($frames))] : []),
            ]),
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(self), payment=(), usb=()',
            'Cross-Origin-Opener-Policy' => $p['coop'] ?? 'same-origin',
        ];
        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            if ($response->header($name) === null) {
                $response = $response->withHeader($name, $value);
            }
        }
        return $response;
    }
}
