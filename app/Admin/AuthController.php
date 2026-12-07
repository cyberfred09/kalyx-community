<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Auth;
use Kalyx\Domain\User\LoginService;

defined('KALYX_ENTRY') || exit;

final class AuthController
{
    private const MFA_KEY = '_mfa_pending';
    private const MFA_TTL = 300;

    public function __construct(
        private readonly Auth $auth,
        private readonly LoginService $login,
        private readonly AdminView $view,
        private readonly AuditTrail $audit,
        private readonly \Kalyx\Domain\User\PasswordReset $reset,
        private readonly \Kalyx\Core\Security\Session $session,
        private readonly \Kalyx\Domain\User\UserRepository $users,
        private readonly \Kalyx\Core\Support\AfterResponse $after,
        private readonly \Kalyx\Domain\Site\MailSettings $mail,
        private readonly \Kalyx\Core\Mail\Mailer $mailer,
        private readonly \Kalyx\Domain\Site\Locale $locale,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
        private readonly \Kalyx\Domain\User\TwoFactor $twoFactor,
    ) {
    }

    public function showLogin(Request $request): Response
    {
        if ($this->auth->check()) {
            return Response::redirect($request->url('/admin'));
        }
        return $this->form($request);
    }

    public function login(Request $request): Response
    {
        $email = (string) $request->input('email', '');
        $result = $this->login->attempt($email, (string) $request->input('password', ''), $request->ip(), $request->userAgent(), 'panel');

        if ($result->isThrottled()) {
            $minutes = (int) ceil($result->retryAfter / 60);
            return $this->form($request, $email, t('Demasiados intentos fallidos. Vuelve a intentarlo en {n} min.', ['n' => $minutes]), 429)
                ->withHeader('Retry-After', (string) $result->retryAfter);
        }
        if (!$result->ok || $result->user === null) {
            return $this->form($request, $email, t('Email o contraseña incorrectos.'), 422);
        }

        $next = self::safeNext((string) $request->input('next', ''));
        if ($result->mfaRequired) {
            // Segundo paso (ADR-0049, F3): aún no hay sesión iniciada, solo un inicio pendiente.
            $this->session->regenerate();
            $this->session->set(self::MFA_KEY, ['id' => (int) $result->user['id'], 'stamp' => Auth::credentialStamp((string) $result->user['password_hash']), 'at' => time(), 'next' => $next]);
            return Response::redirect($request->url('/admin/login/2fa'));
        }
        $this->auth->login((int) $result->user['id'], Auth::credentialStamp((string) $result->user['password_hash']));
        return Response::redirect($request->url($next));
    }

    public function showMfa(Request $request): Response
    {
        if ($this->pendingUser() === null) {
            return Response::redirect($request->url('/admin/login'));
        }
        return $this->view->standalone($request, 'login-2fa', ['error' => null]);
    }

    public function mfa(Request $request): Response
    {
        $user = $this->pendingUser();
        if ($user === null) {
            return Response::redirect($request->url('/admin/login'));
        }
        $method = $this->login->attemptMfa($user, (string) $request->input('code', ''), $request->ip(), $request->userAgent());
        if ($method === 'throttled') {
            $this->session->remove(self::MFA_KEY);
            return $this->form($request, (string) $user['email'], t('Demasiados intentos fallidos. Vuelve a intentarlo en {n} min.', ['n' => (int) ceil(\Kalyx\Domain\User\LoginService::DECAY_SECONDS / 60)]), 429);
        }
        if ($method === null) {
            return $this->view->standalone($request, 'login-2fa', ['error' => t('El código no es correcto.')], 422);
        }
        $next = (string) ($this->session->get(self::MFA_KEY)['next'] ?? '/admin');
        $this->session->remove(self::MFA_KEY);
        $this->auth->login((int) $user['id'], Auth::credentialStamp((string) $user['password_hash']));
        if ($method === 'recovery_code') {
            $this->notifyRecoveryCode($user, $request->ip());
        }
        return Response::redirect($request->url(self::safeNext($next)));
    }

    /**
     * Usuario del inicio pendiente si sigue siendo válido: menos de 5 minutos, cuenta activa y la
     * misma contraseña que al escribirla.
     *
     * @return array<string, mixed>|null
     */
    private function pendingUser(): ?array
    {
        $pending = $this->session->get(self::MFA_KEY);
        if (!is_array($pending) || !is_int($pending['id'] ?? null) || (int) ($pending['at'] ?? 0) < time() - self::MFA_TTL) {
            $this->session->remove(self::MFA_KEY);
            return null;
        }
        $user = $this->users->findActiveById($pending['id']);
        if ($user === null || !hash_equals(Auth::credentialStamp((string) $user['password_hash']), (string) ($pending['stamp'] ?? ''))) {
            $this->session->remove(self::MFA_KEY);
            return null;
        }
        return $user;
    }

    /**
     * Aviso por correo al usar un código de recuperación (si hay SMTP), tras la respuesta.
     *
     * @param array<string, mixed> $user
     */
    private function notifyRecoveryCode(array $user, string $ip): void
    {
        try {
            if ($this->mail->method() !== 'smtp') {
                return;
            }
        } catch (\Throwable) {
            return;
        }
        $this->after->push(function () use ($user, $ip): void {
            $tr = $this->locale->forUser($user);
            $site = $this->profile->name();
            $left = $this->twoFactor->remainingCodes((int) $user['id']);
            $this->mailer->send([(string) $user['email']], $tr->t('Se ha usado un código de recuperación en {sitio}', ['sitio' => $site]), implode("\n", [
                $tr->t('Hola, {nombre}:', ['nombre' => \Kalyx\Domain\User\UserRepository::displayName($user)]),
                '',
                $tr->t('Se ha entrado en tu cuenta de {sitio} con un código de recuperación el {fecha} desde la IP {ip}. Te quedan {n}.', ['sitio' => $site, 'fecha' => date('Y-m-d H:i T'), 'ip' => $ip, 'n' => $left]),
                '',
                $tr->t('Si no has sido tú, cambia tu contraseña y avisa cuanto antes a quien administra el sitio.'),
            ]));
        });
    }

    public function logout(Request $request): Response
    {
        $userId = $this->auth->id();
        if ($userId !== null) {
            $this->audit->record($userId, 'auth.logout', 'user', (string) $userId, null, $request->ip(), $request->userAgent());
        }
        $this->auth->logout();
        return Response::redirect($request->url('/admin/login') . '?bye=1');
    }

    private function form(Request $request, string $email = '', ?string $error = null, int $status = 200): Response
    {
        return $this->view->standalone($request, 'login', [
            'email' => $email,
            'error' => $error,
            'next' => self::safeNext((string) ($request->input('next') ?? $request->query('next', ''))),
            'bye' => $request->query('bye') === '1',
            'resetDone' => $request->query('reset') === '1',
            'restored' => $request->query('restored') === '1',
            'canReset' => $this->reset->available(),
        ], $status);
    }

    /** Solo se permite volver a rutas internas del panel (anti open-redirect). */
    private static function safeNext(string $next): string
    {
        return preg_match('~^/admin(?:/[A-Za-z0-9_\-/]*)?$~', $next) && !str_contains($next, '//') && $next !== '/admin/login'
            ? $next
            : '/admin';
    }
}
