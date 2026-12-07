<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\Auth;
use Kalyx\Core\Security\Session;
use Kalyx\Core\Support\AfterResponse;
use Kalyx\Domain\User\PasswordReset;
use Kalyx\Domain\User\UserManagementException;

defined('KALYX_ENTRY') || exit;

/**
 * «¿Has olvidado tu contraseña?» (ADR-0047, D12–D14). Rutas públicas, con CSRF de sesión.
 *
 * - Pedir el enlace responde siempre lo mismo; el correo sale después de la respuesta.
 * - El token va en el fragmento del enlace (#token=…), que el navegador nunca envía al servidor:
 *   no queda en los registros de acceso ni en proxies. La página lo lee con JavaScript, lo quita
 *   de la barra de direcciones y lo envía por POST (con CSRF) para guardarlo en la sesión. La
 *   redirección posterior parte de una página propia, así que la cookie SameSite=Strict viaja.
 * - Todas las respuestas llevan Referrer-Policy: no-referrer y no se guardan en caché.
 */
final class PasswordController
{
    private const SESSION_KEY = '_password_reset_token';

    public function __construct(
        private readonly PasswordReset $reset,
        private readonly AdminView $view,
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly AfterResponse $after,
    ) {
    }

    public function showForgot(Request $request): Response
    {
        if ($this->auth->check()) {
            return Response::redirect($request->url('/admin'));
        }
        if (!$this->reset->available()) {
            return Response::redirect($request->url('/admin/login'));
        }
        return $this->render($request, 'forgot');
    }

    public function forgot(Request $request): Response
    {
        if (!$this->reset->available()) {
            return Response::redirect($request->url('/admin/login'));
        }
        $email = trim((string) $request->input('email', ''));
        if ($email !== '' && strlen($email) <= 255 && $this->reset->allow($email, $request->ip())) {
            $ip = $request->ip();
            $ua = $request->userAgent();
            $this->after->push(fn () => $this->reset->send($email, $ip, $ua));
        }
        $response = $this->render($request, 'sent');
        // Con Content-Length el navegador da la respuesta por terminada aunque PHP siga enviando el correo.
        return $response->withHeader('Content-Length', (string) strlen($response->body()));
    }

    /**
     * Sin token en la sesión: página que lee el token del fragmento y lo envía a open().
     * Con token vigente en la sesión: el formulario de la contraseña nueva.
     */
    public function showReset(Request $request): Response
    {
        if ($this->reset->throttled($request->ip())) {
            return $this->render($request, 'invalid', [], 429);
        }
        $token = $this->token();
        if ($token === null) {
            return $this->render($request, 'open');
        }
        if ($this->reset->find($token, $request->ip()) === null) {
            $this->session->remove(self::SESSION_KEY);
            return $this->render($request, 'invalid', [], 410);
        }
        return $this->render($request, 'reset');
    }

    /** Recibe el token del fragmento (POST con CSRF) y lo guarda en la sesión. */
    public function open(Request $request): Response
    {
        if ($this->reset->throttled($request->ip())) {
            return $this->render($request, 'invalid', [], 429);
        }
        $this->session->remove(self::SESSION_KEY);
        $token = $request->input('token');
        if (!is_string($token) || $this->reset->find($token, $request->ip()) === null) {
            return $this->render($request, 'invalid', [], 410);
        }
        $this->session->set(self::SESSION_KEY, $token);
        return Response::redirect($request->url('/admin/password/reset'))
            ->withHeader('Referrer-Policy', 'no-referrer')->withHeader('Cache-Control', 'no-store');
    }

    public function reset(Request $request): Response
    {
        $token = $this->token();
        if ($token === null || $this->reset->throttled($request->ip())) {
            return $this->render($request, 'invalid', [], $token === null ? 410 : 429);
        }
        if ($this->reset->find($token, $request->ip()) === null) {
            $this->session->remove(self::SESSION_KEY);
            return $this->render($request, 'invalid', [], 410);
        }
        try {
            $user = $this->reset->complete($token, (string) $request->input('password', ''), (string) $request->input('password_confirm', ''), $request->ip(), $request->userAgent());
        } catch (UserManagementException $e) {
            return $this->render($request, 'reset', ['errors' => $e->errors()], 422);
        }
        $this->session->remove(self::SESSION_KEY);
        $ip = $request->ip();
        $this->after->push(fn () => $this->reset->notify($user, $ip));
        return Response::redirect($request->url('/admin/login') . '?reset=1')->withHeader('Referrer-Policy', 'no-referrer');
    }

    private function token(): ?string
    {
        $token = $this->session->get(self::SESSION_KEY);
        return is_string($token) ? $token : null;
    }

    /** @param array<string, mixed> $data */
    private function render(Request $request, string $mode, array $data = [], int $status = 200): Response
    {
        return $this->view->standalone($request, 'password', $data + ['mode' => $mode, 'errors' => []], $status)
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store');
    }
}
