<?php
declare(strict_types=1);

namespace Kalyx\Domain\User;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Auth;

defined('KALYX_ENTRY') || exit;

/**
 * Casos de uso de la gestión de usuarios: crear, editar y activar/desactivar.
 *
 * Reglas (además de la validación de datos):
 * - Nadie cambia su propio rol ni se desactiva a sí mismo.
 * - Solo un usuario con acceso total puede asignar un rol de acceso total o
 *   modificar a un usuario que lo tenga (evita la escalada de privilegios de
 *   quien solo tiene user.manage).
 * - Siempre queda al menos un usuario activo con acceso total. La comprobación
 *   se hace dentro de la transacción y bajo un cerrojo, así que dos peticiones
 *   simultáneas no pueden dejar el sistema sin administrador.
 *
 * Cada cambio se registra en la auditoría en la misma transacción. Nunca se
 * audita la contraseña ni su hash: solo que ha cambiado.
 *
 * $actor es el usuario autenticado tal como lo devuelve UserRepository.
 */
final class UserManager
{

    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $users,
        private readonly AuditTrail $audit,
    ) {
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input email, first_name, last_name, role_id, password, password_confirm
     */
    public function create(array $actor, array $input, string $ip, string $userAgent): int
    {
        $data = $this->normalize($input);
        $errors = $this->validateProfile($data);
        array_push($errors, ...PasswordPolicy::validate((string) ($input['password'] ?? ''), (string) ($input['password_confirm'] ?? ''), $data['email']));
        $role = $this->findRole($data['role_id'], $errors);
        if ($errors !== []) {
            throw new UserManagementException($errors);
        }
        if ($role['is_full_access'] === true && $actor['is_full_access'] !== true) {
            throw new UserManagementException([t('Solo un usuario con acceso total puede asignar el rol {rol}.', ['rol' => $role['name']])], true);
        }

        return $this->db->transaction(function () use ($actor, $data, $input, $role, $ip, $userAgent): int {
            if ($this->users->emailTaken($data['email'])) {
                throw new UserManagementException([t('Ya existe un usuario con ese email.')]);
            }
            $id = $this->users->create($data + [
                'password_hash' => Auth::hashPassword((string) $input['password']),
                'is_active' => true,
            ]);
            $this->audit->record((int) $actor['id'], 'user.created', 'user', (string) $id, [
                'email' => $data['email'],
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'role' => $role['slug'],
            ], $ip, $userAgent);
            return $id;
        });
    }

    /**
     * Edita perfil, rol y, opcionalmente, la contraseña (si 'password' no está vacío).
     * Devuelve true si se cambió la contraseña (las sesiones del usuario quedan invalidadas).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input
     */
    public function update(array $actor, int $id, array $input, string $ip, string $userAgent): bool
    {
        return $this->db->transaction(function () use ($actor, $id, $input, $ip, $userAgent): bool {
            $this->lock();
            $target = $this->mustFind($id);
            $self = (int) $actor['id'] === $id;
            $this->guardTarget($actor, $target);

            $data = $this->normalize($input);
            $errors = $this->validateProfile($data);
            $password = (string) ($input['password'] ?? '');
            $changePassword = $password !== '' || (string) ($input['password_confirm'] ?? '') !== '';
            if ($changePassword) {
                array_push($errors, ...PasswordPolicy::validate($password, (string) ($input['password_confirm'] ?? ''), $data['email']));
            }
            $role = $this->findRole($data['role_id'], $errors);
            if ($errors === [] && $this->users->emailTaken($data['email'], $id)) {
                $errors[] = t('Ya existe un usuario con ese email.');
            }
            if ($errors !== []) {
                throw new UserManagementException($errors);
            }

            $roleChanged = (int) $role['id'] !== (int) $target['role_id'];
            if ($roleChanged) {
                if ($self) {
                    throw new UserManagementException([t('No puedes cambiar tu propio rol.')], true);
                }
                if ($role['is_full_access'] === true && $actor['is_full_access'] !== true) {
                    throw new UserManagementException([t('Solo un usuario con acceso total puede asignar el rol {rol}.', ['rol' => $role['name']])], true);
                }
                if ($target['is_full_access'] === true && $role['is_full_access'] !== true) {
                    $this->guardLastFullAccess($target);
                }
            }

            $diff = [];
            foreach (['email', 'first_name', 'last_name'] as $field) {
                if ($data[$field] !== $target[$field]) {
                    $diff[$field] = [$target[$field], $data[$field]];
                }
            }
            if ($roleChanged) {
                $diff['role'] = [$target['role_slug'], $role['slug']];
            }
            if ($changePassword) {
                $data['password_hash'] = Auth::hashPassword($password);
                $diff['password'] = 'changed';
            }
            if ($diff === []) {
                return false;
            }

            $this->users->update($id, $data);
            $this->audit->record((int) $actor['id'], 'user.updated', 'user', (string) $id, $diff, $ip, $userAgent);
            return $changePassword;
        });
    }

    /** @param array<string, mixed> $actor */
    public function setActive(array $actor, int $id, bool $active, string $ip, string $userAgent): void
    {
        $this->db->transaction(function () use ($actor, $id, $active, $ip, $userAgent): void {
            $this->lock();
            $target = $this->mustFind($id);
            if ($target['is_active'] === $active) {
                return;
            }
            if (!$active && (int) $actor['id'] === $id) {
                throw new UserManagementException([t('No puedes desactivar tu propia cuenta.')], true);
            }
            $this->guardTarget($actor, $target);
            if (!$active && $target['is_full_access'] === true) {
                $this->guardLastFullAccess($target);
            }

            $this->users->update($id, ['is_active' => $active]);
            $this->audit->record((int) $actor['id'], $active ? 'user.activated' : 'user.deactivated', 'user', (string) $id,
                ['email' => $target['email']], $ip, $userAgent);
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array{email: string, first_name: string, last_name: ?string, role_id: int}
     */
    private function normalize(array $input): array
    {
        $last = trim((string) ($input['last_name'] ?? ''));
        return [
            'email' => UserRepository::normalizeEmail((string) ($input['email'] ?? '')),
            'first_name' => trim((string) ($input['first_name'] ?? '')),
            'last_name' => $last === '' ? null : $last,
            'role_id' => (int) ($input['role_id'] ?? 0),
        ];
    }

    /**
     * @param array{email: string, first_name: string, last_name: ?string, role_id: int} $data
     * @return list<string>
     */
    private function validateProfile(array $data): array
    {
        $errors = [];
        if (filter_var($data['email'], FILTER_VALIDATE_EMAIL) === false || strlen($data['email']) > 255) {
            $errors[] = t('Email no válido.');
        }
        if ($data['first_name'] === '' || mb_strlen($data['first_name']) > 100 || mb_strlen((string) $data['last_name']) > 100) {
            $errors[] = t('Indica el nombre (máx. 100 caracteres) y, opcionalmente, los apellidos.');
        }
        return $errors;
    }

    /**
     * @param list<string> $errors
     * @return array<string, mixed>
     */
    private function findRole(int $roleId, array &$errors): array
    {
        foreach ($this->users->roles() as $role) {
            if ((int) $role['id'] === $roleId) {
                return $role;
            }
        }
        $errors[] = t('Selecciona un rol válido.');
        return ['id' => 0, 'name' => '', 'slug' => '', 'is_full_access' => false];
    }

    /** @return array<string, mixed> */
    private function mustFind(int $id): array
    {
        return $this->users->findById($id) ?? throw new UserManagementException([t('El usuario no existe.')]);
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $target
     */
    private function guardTarget(array $actor, array $target): void
    {
        if ($target['is_full_access'] === true && $actor['is_full_access'] !== true) {
            throw new UserManagementException([t('Solo un usuario con acceso total puede modificar a otro con acceso total.')], true);
        }
    }

    /** @param array<string, mixed> $target usuario que va a perder el acceso total efectivo */
    private function guardLastFullAccess(array $target): void
    {
        if ($target['is_active'] === true && $this->users->countActiveFullAccess() <= 1) {
            throw new UserManagementException([t('Debe quedar al menos un usuario activo con acceso total.')], true);
        }
    }

    /** Serializa las operaciones de gestión para que la regla del último administrador sea fiable. */
    private function lock(): void
    {
        $this->db->transactionLock('users');
    }
}
