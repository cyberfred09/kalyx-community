<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\Auth;
use Kalyx\Core\Security\Rbac;
use Kalyx\Domain\User\UserManagementException;
use Kalyx\Domain\User\UserManager;
use Kalyx\Domain\User\UserRepository;

defined('KALYX_ENTRY') || exit;

/**
 * Gestión de usuarios del panel (permiso user.manage en todas las rutas).
 * Las reglas de negocio viven en UserManager; aquí solo HTTP y vistas.
 */
final class UserController
{
    public const PER_PAGE = 25;

    public function __construct(
        private readonly UserRepository $users,
        private readonly UserManager $manager,
        private readonly AdminView $view,
        private readonly Auth $auth,
        private readonly Rbac $rbac,
        private readonly \Kalyx\Domain\User\TwoFactor $twoFactor,
        private readonly \Kalyx\Core\Mail\Mailer $mailer,
        private readonly \Kalyx\Domain\Site\MailSettings $mail,
        private readonly \Kalyx\Core\Support\AfterResponse $after,
        private readonly \Kalyx\Domain\Site\Locale $locale,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
    ) {
    }

    /**
     * Desactiva la verificación en dos pasos de otra cuenta (ADR-0049, F6): para quien ha perdido
     * el móvil. Solo desactivar, nunca activar; se avisa a la persona por correo.
     */
    public function resetMfa(Request $request): Response
    {
        $target = $this->target($request);
        try {
            $user = $this->twoFactor->reset($this->actor($request), (int) $target['id'], 'admin', $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Verificación en dos pasos desactivada para esta cuenta. La persona puede volver a activarla desde «Mi perfil».'));
            $this->notifyMfaReset($user);
        } catch (UserManagementException $e) {
            $this->view->flash('fail', implode(' ', $e->errors()));
        }
        return Response::redirect($request->url("/admin/users/{$target['id']}/edit"));
    }

    /** @param array<string, mixed> $user */
    private function notifyMfaReset(array $user): void
    {
        try {
            if ($this->mail->method() === 'none') {
                return;
            }
        } catch (\Throwable) {
            return;
        }
        $this->after->push(function () use ($user): void {
            $tr = $this->locale->forUser($user);
            $site = $this->profile->name();
            $this->mailer->send([(string) $user['email']], $tr->t('Se ha desactivado tu verificación en dos pasos en {sitio}', ['sitio' => $site]), implode("\n", [
                $tr->t('Hola, {nombre}:', ['nombre' => UserRepository::displayName($user)]),
                '',
                $tr->t('Un administrador de {sitio} ha desactivado la verificación en dos pasos de tu cuenta el {fecha}. Puedes volver a activarla desde «Mi perfil».', ['sitio' => $site, 'fecha' => date('Y-m-d H:i T')]),
                '',
                $tr->t('Si no lo has pedido tú, avisa cuanto antes a quien administra el sitio.'),
            ]));
        });
    }

    public function index(Request $request): Response
    {
        $roles = $this->users->roles();
        $roleIds = array_map(static fn (array $r): int => (int) $r['id'], $roles);
        $role = (int) $request->query('role', 0);
        $status = (string) $request->query('status', '');
        $kind = (string) $request->query('kind', '');
        $filters = [
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 100),
            'role' => in_array($role, $roleIds, true) ? $role : null,
            'status' => in_array($status, ['active', 'inactive'], true) ? $status : '',
            'kind' => in_array($kind, ['team', 'customers'], true) ? $kind : '',
        ];
        $page = max(1, min(10_000, (int) $request->query('page', 1)));
        $result = $this->users->search($filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        return $this->view->page($request, 'users/index', t('Usuarios'), [
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'filters' => $filters,
            'roles' => $roles,
            'me' => $this->actor($request),
            'mfa' => $this->twoFactor->enabledAmong(array_map(static fn (array $r): int => (int) $r['id'], $result['rows'])),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->form($request, null, ['email' => '', 'first_name' => '', 'last_name' => '', 'role_id' => 0]);
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->manager->create($this->actor($request), $request->allInput(), $request->ip(), $request->userAgent());
        } catch (UserManagementException $e) {
            return $this->form($request, null, $request->allInput(), $e->errors(), $e->isForbidden() ? 403 : 422);
        }
        $this->view->flash('ok', t('Usuario creado.'));
        return Response::redirect($request->url("/admin/users/{$id}/edit"));
    }

    public function edit(Request $request): Response
    {
        $target = $this->target($request);
        return $this->form($request, $target, $target);
    }

    public function update(Request $request): Response
    {
        $target = $this->target($request);
        $actor = $this->actor($request);
        try {
            $passwordChanged = $this->manager->update($actor, (int) $target['id'], $request->allInput(), $request->ip(), $request->userAgent());
        } catch (UserManagementException $e) {
            return $this->form($request, $target, $request->allInput() + $target, $e->errors(), $e->isForbidden() ? 403 : 422);
        }

        if ($passwordChanged && (int) $target['id'] === (int) $actor['id']) {
            // Cambio de la propia contraseña: se cierran las demás sesiones, pero esta sigue abierta.
            $fresh = $this->users->findById((int) $actor['id']);
            $this->auth->login((int) $actor['id'], Auth::credentialStamp((string) $fresh['password_hash']));
        }
        $this->view->flash('ok', $passwordChanged
            ? t('Cambios guardados. La contraseña se ha cambiado y se han cerrado las sesiones abiertas con la anterior.')
            : t('Cambios guardados.'));
        return Response::redirect($request->url("/admin/users/{$target['id']}/edit"));
    }

    public function status(Request $request): Response
    {
        $target = $this->target($request);
        $active = $request->input('active') === '1';
        try {
            $this->manager->setActive($this->actor($request), (int) $target['id'], $active, $request->ip(), $request->userAgent());
            $this->view->flash('ok', $active ? t('Usuario activado.') : t('Usuario desactivado: su sesión se ha cerrado.'));
        } catch (UserManagementException $e) {
            $this->view->flash('fail', implode(' ', $e->errors()));
        }
        return Response::redirect($request->url("/admin/users/{$target['id']}/edit"));
    }

    /**
     * @param array<string, mixed>|null $target null al crear
     * @param array<string, mixed> $values
     * @param list<string> $errors
     */
    private function form(Request $request, ?array $target, array $values, array $errors = [], int $status = 200): Response
    {
        $actor = $this->actor($request);
        $isSelf = $target !== null && (int) $target['id'] === (int) $actor['id'];
        $locked = $target !== null && $target['is_full_access'] === true && $actor['is_full_access'] !== true;
        // Quien no tiene acceso total no puede asignar roles de acceso total.
        $roles = array_values(array_filter(
            $this->users->roles(),
            static fn (array $r): bool => $actor['is_full_access'] === true || $r['is_full_access'] !== true
        ));

        return $this->view->page($request, 'users/form', $target === null ? t('Nuevo usuario') : t('Editar usuario'), [
            'target' => $target,
            'values' => [
                'email' => (string) ($values['email'] ?? ''),
                'first_name' => (string) ($values['first_name'] ?? ''),
                'last_name' => (string) ($values['last_name'] ?? ''),
                'role_id' => (int) ($values['role_id'] ?? 0),
            ],
            'errors' => $errors,
            'roles' => $roles,
            'isSelf' => $isSelf,
            'locked' => $locked,
            'canAudit' => $this->rbac->can((int) $actor['id'], 'audit.view'),
            'mfaEnabled' => $target !== null && $this->twoFactor->enabled((int) $target['id']),
        ], $status);
    }

    /** @return array<string, mixed> */
    private function target(Request $request): array
    {
        $id = (string) $request->attribute('id', '');
        $target = ctype_digit($id) && strlen($id) <= 18 ? $this->users->findById((int) $id) : null;
        return $target ?? throw new HttpException(404);
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }
}
