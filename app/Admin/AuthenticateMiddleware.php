<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\MiddlewareInterface;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\Auth;
use Kalyx\Domain\User\UserRepository;

defined('KALYX_ENTRY') || exit;

/**
 * Exige sesión iniciada. Recarga el usuario en cada petición: si se desactiva,
 * se elimina o cambia su contraseña, su sesión deja de valer inmediatamente
 * (y un cambio de rol se aplica en la siguiente petición, porque RBAC consulta la BD).
 * Deja el usuario en el atributo 'user' de la petición.
 */
final class AuthenticateMiddleware implements MiddlewareInterface
{
    public const USER_ATTRIBUTE = 'user';
    /** Lo único accesible con el 2FA obligatorio sin activar (F4). */
    private const MFA_SETUP_PATHS = ['/admin/profile', '/admin/profile/2fa/begin', '/admin/profile/2fa/confirm', '/admin/logout', '/admin/ui'];

    public function __construct(
        private readonly Auth $auth,
        private readonly UserRepository $users,
        private readonly \Kalyx\Domain\Site\Locale $locale,
        private readonly \Kalyx\Domain\User\TwoFactor $twoFactor,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        $id = $this->auth->id();
        $user = $id !== null ? $this->users->findActiveById($id) : null;
        // Contraseña cambiada desde que se abrió la sesión → sesión revocada.
        if ($user !== null && !hash_equals(Auth::credentialStamp((string) $user['password_hash']), (string) $this->auth->stamp())) {
            $user = null;
        }

        if ($user === null) {
            if ($id !== null) {
                $this->auth->logout();
            }
            if ($request->wantsJson() || $request->method() !== 'GET') {
                throw new HttpException(401);
            }
            return Response::redirect($request->url('/admin/login') . '?next=' . rawurlencode($request->path()));
        }

        // El panel, en el idioma del usuario (o el del sitio si no eligió): lo usa t() (ADR-0042).
        \Kalyx\Core\I18n\Translator::use($this->locale->forUser($user));
        // 2FA obligatorio para su rol y aún sin activar (ADR-0049, F4): solo «Mi perfil» hasta activarlo.
        if ($this->twoFactor->requiredFor($user) && !$this->twoFactor->enabled((int) $user['id'])
            && !in_array($request->path(), self::MFA_SETUP_PATHS, true)) {
            if ($request->wantsJson() || $request->method() !== 'GET') {
                throw new HttpException(403);
            }
            return Response::redirect($request->url('/admin/profile') . '?mfa=required#seguridad');
        }
        return $next($request->withAttribute(self::USER_ATTRIBUTE, $user));
    }
}
