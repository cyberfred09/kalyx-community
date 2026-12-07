<?php
declare(strict_types=1);

namespace Kalyx\Domain\User;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Auth;
use Kalyx\Core\Security\Crypto;
use Kalyx\Core\Security\Totp;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Verificación en dos pasos (ADR-0049, F1–F7): activar con confirmación, códigos de
 * recuperación, comprobar el código al entrar, desactivar, rescate y roles obligatorios.
 *
 * - El secreto se guarda cifrado (Crypto). Hasta que se confirma con un código, no cuenta.
 * - Los códigos de recuperación: 10 de 10 caracteres (50 bits), solo su SHA-256, un solo uso.
 * - Anti-repetición: el último paso TOTP usado se guarda y el UPDATE solo gana si es posterior,
 *   también con dos peticiones a la vez.
 */
final class TwoFactor
{
    public const REQUIRED_ROLES = 'security.mfa_required_roles';
    public const RECOVERY_CODES = 10;
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // sin 0/O, 1/I/L
    private ?bool $ready = null;

    public function __construct(
        private readonly Connection $db,
        private readonly Crypto $crypto,
        private readonly AuditTrail $audit,
        private readonly UserRepository $users,
        private readonly SiteSettings $settings,
    ) {
    }

    /** ¿Tiene la cuenta el 2FA activo (confirmado)? */
    public function enabled(int $userId): bool
    {
        return $this->ready()
            && $this->db->scalar('SELECT 1 FROM user_mfa WHERE user_id = ? AND confirmed_at IS NOT NULL', [$userId]) !== null;
    }

    /**
     * ¿Existe ya la tabla? Con la migración 0011 pendiente se puede entrar para actualizar
     * (ADR-0035) y nadie tiene aún el 2FA. Se pregunta antes de consultar, no capturando el error:
     * en PostgreSQL un error aborta la transacción en curso. Cualquier otro fallo se propaga, así
     * que nunca se salta el segundo paso por error.
     */
    private function ready(): bool
    {
        return $this->ready ??= $this->db->tableExists('user_mfa');
    }

    /**
     * Ids de las cuentas con 2FA activo, para la lista de usuarios.
     *
     * @param list<int> $ids
     * @return array<int, true>
     */
    public function enabledAmong(array $ids): array
    {
        if ($ids === [] || !$this->ready()) {
            return [];
        }
        $rows = $this->db->select('SELECT user_id FROM user_mfa WHERE confirmed_at IS NOT NULL AND user_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', array_values($ids));
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['user_id']] = true;
        }
        return $out;
    }

    /** Códigos de recuperación sin usar. */
    public function remainingCodes(int $userId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM user_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$userId]);
    }

    /**
     * Empieza la activación (F2): secreto nuevo sin confirmar. Si ya había uno pendiente, lo
     * sustituye.
     *
     * @param array<string, mixed> $user
     * @return array{secret: string, uri: string}
     */
    public function begin(array $user, string $issuer): array
    {
        $id = (int) $user['id'];
        if ($this->enabled($id)) {
            throw new UserManagementException([t('La verificación en dos pasos ya está activa.')]);
        }
        $secret = Totp::newSecret();
        $this->db->transaction(function () use ($id, $secret): void {
            $this->db->execute('DELETE FROM user_mfa WHERE user_id = ?', [$id]);
            $this->db->insert('user_mfa', ['user_id' => $id, 'secret_encrypted' => $this->crypto->encrypt($secret)], 'user_id');
        });
        return ['secret' => $secret, 'uri' => Totp::uri($secret, (string) $user['email'], $issuer)];
    }

    /**
     * Secreto pendiente de confirmar (para volver a mostrar el QR), o null.
     *
     * @param array<string, mixed> $user
     * @return array{secret: string, uri: string}|null
     */
    public function pending(array $user, string $issuer): ?array
    {
        $row = $this->ready() ? $this->db->selectOne('SELECT secret_encrypted FROM user_mfa WHERE user_id = ? AND confirmed_at IS NULL', [(int) $user['id']]) : null;
        if ($row === null) {
            return null;
        }
        try {
            $secret = $this->crypto->decrypt((string) $row['secret_encrypted']);
        } catch (\Throwable) {
            return null;
        }
        return ['secret' => $secret, 'uri' => Totp::uri($secret, (string) $user['email'], $issuer)];
    }

    /**
     * Confirma la activación con un código de la app y devuelve los códigos de recuperación
     * (se muestran una sola vez).
     *
     * @param array<string, mixed> $user
     * @return list<string>
     */
    public function confirm(array $user, string $code, string $ip, string $ua): array
    {
        $id = (int) $user['id'];
        $pending = $this->pending($user, '');
        $step = $pending === null ? null : Totp::verify($pending['secret'], $code);
        if ($step === null) {
            throw new UserManagementException([t('El código no es correcto. Comprueba que la hora del móvil es la correcta y vuelve a intentarlo.')]);
        }
        return $this->db->transaction(function () use ($id, $step, $ip, $ua): array {
            $this->db->execute('UPDATE user_mfa SET confirmed_at = ?, last_step = ? WHERE user_id = ? AND confirmed_at IS NULL', [$this->db->timestamp(), $step, $id]);
            $codes = $this->storeCodes($id);
            $this->audit->record($id, 'user.mfa_enabled', 'user', (string) $id, null, $ip, $ua);
            return $codes;
        });
    }

    /**
     * Comprueba el código del inicio de sesión (F3): TOTP o código de recuperación.
     *
     * @return 'totp'|'recovery_code'|null método con el que se ha acertado
     */
    public function verify(int $userId, string $code): ?string
    {
        $row = $this->db->selectOne('SELECT secret_encrypted, last_step FROM user_mfa WHERE user_id = ? AND confirmed_at IS NOT NULL', [$userId]);
        if ($row === null) {
            return null;
        }
        $digits = (string) preg_replace('/\s+/', '', $code);
        if (preg_match('/^\d{' . Totp::DIGITS . '}$/', $digits)) {
            try {
                $secret = $this->crypto->decrypt((string) $row['secret_encrypted']);
            } catch (\Throwable) {
                return null; // clave de la aplicación cambiada: solo valen los códigos de recuperación o el rescate
            }
            $last = $row['last_step'] === null ? null : (int) $row['last_step'];
            $step = Totp::verify($secret, $digits, $last);
            // Solo gana quien consigue mover last_step: el mismo código no entra dos veces.
            if ($step !== null && $this->db->execute('UPDATE user_mfa SET last_step = ? WHERE user_id = ? AND (last_step IS NULL OR last_step < ?)', [$step, $userId, $step]) === 1) {
                return 'totp';
            }
            return null;
        }
        $normalized = self::normalizeCode($code);
        if ($normalized === null) {
            return null;
        }
        $used = $this->db->execute('UPDATE user_recovery_codes SET used_at = ? WHERE user_id = ? AND code_hash = ? AND used_at IS NULL',
            [$this->db->timestamp(), $userId, hash('sha256', $normalized)]);
        return $used === 1 ? 'recovery_code' : null;
    }

    /**
     * Desactivarlo uno mismo (F2): con la contraseña y un código actual (o de recuperación).
     *
     * @param array<string, mixed> $user
     */
    public function disable(array $user, string $password, string $code, string $ip, string $ua): void
    {
        $this->reauthenticate($user, $password, $code);
        $id = (int) $user['id'];
        $this->db->transaction(function () use ($id, $ip, $ua): void {
            $this->wipe($id);
            $this->audit->record($id, 'user.mfa_disabled', 'user', (string) $id, null, $ip, $ua);
        });
    }

    /**
     * Códigos de recuperación nuevos (anulan los anteriores), con la contraseña y un código.
     *
     * @param array<string, mixed> $user
     * @return list<string>
     */
    public function regenerateCodes(array $user, string $password, string $code, string $ip, string $ua): array
    {
        $this->reauthenticate($user, $password, $code);
        $id = (int) $user['id'];
        return $this->db->transaction(function () use ($id, $ip, $ua): array {
            $codes = $this->storeCodes($id);
            $this->audit->record($id, 'user.mfa_codes_regenerated', 'user', (string) $id, null, $ip, $ua);
            return $codes;
        });
    }

    /**
     * Rescate (F6): desactivarlo para otra cuenta (administrador con user.manage), desde la
     * consola (actor nulo) o al restaurar una copia con otra clave. No se puede activar a nadie.
     *
     * @param array<string, mixed>|null $actor null = consola o restauración
     * @return array<string, mixed> la cuenta afectada (para avisarla)
     */
    public function reset(?array $actor, int $targetId, string $origin, string $ip, string $ua): array
    {
        $target = $this->users->findById($targetId);
        if ($target === null) {
            throw new UserManagementException([t('Usuario no encontrado.')]);
        }
        if ($actor !== null) {
            if ((int) $actor['id'] === $targetId) {
                throw new UserManagementException([t('Para desactivar tu propia verificación en dos pasos, hazlo desde «Mi perfil».')], true);
            }
            if ($target['is_full_access'] === true && $actor['is_full_access'] !== true) {
                throw new UserManagementException([t('Solo un usuario con acceso total puede modificar a otro con acceso total.')], true);
            }
        }
        if ($this->db->scalar('SELECT 1 FROM user_mfa WHERE user_id = ?', [$targetId]) === null) {
            throw new UserManagementException([t('Esa cuenta no tiene la verificación en dos pasos activa.')]);
        }
        $this->db->transaction(function () use ($actor, $targetId, $origin, $ip, $ua): void {
            $this->wipe($targetId);
            $this->audit->record($actor === null ? null : (int) $actor['id'], 'user.mfa_reset', 'user', (string) $targetId, ['origin' => $origin], $ip, $ua);
        });
        return $target;
    }

    /** @return list<int> roles con el 2FA obligatorio (F4) */
    public function requiredRoles(): array
    {
        $value = $this->settings->get(self::REQUIRED_ROLES, []);
        return is_array($value) ? array_values(array_map('intval', array_filter($value, 'is_int'))) : [];
    }

    /** @param array<string, mixed> $user */
    public function requiredFor(array $user): bool
    {
        return in_array((int) $user['role_id'], $this->requiredRoles(), true);
    }

    /**
     * Roles con el 2FA obligatorio (F4). Quien lo configura tiene que tenerlo activo: así nunca
     * se exige algo que el propio administrador no ha probado.
     *
     * @param array<string, mixed> $actor
     * @param list<int> $roleIds
     */
    public function setRequiredRoles(array $actor, array $roleIds, string $ip, string $ua): void
    {
        $valid = array_map(static fn (array $r): int => (int) $r['id'], $this->users->roles());
        $new = array_values(array_unique(array_filter(array_map('intval', $roleIds), static fn (int $id): bool => in_array($id, $valid, true))));
        sort($new);
        $old = $this->requiredRoles();
        if ($new !== [] && !$this->enabled((int) $actor['id'])) {
            throw new UserManagementException([t('Activa primero tu propia verificación en dos pasos (Mi perfil → Seguridad) para poder exigirla a otros.')]);
        }
        if ($new === $old) {
            return;
        }
        $this->db->transaction(function () use ($actor, $old, $new, $ip, $ua): void {
            $this->settings->set(self::REQUIRED_ROLES, $new, (int) $actor['id']);
            $this->audit->record((int) $actor['id'], 'settings.updated', 'setting', self::REQUIRED_ROLES, ['roles' => [$old, $new]], $ip, $ua);
        });
    }

    /** Formato de un código de recuperación: XXXXX-XXXXX, sin distinguir mayúsculas ni guiones. */
    public static function normalizeCode(string $code): ?string
    {
        $c = strtoupper((string) preg_replace('/[\s-]+/', '', $code));
        return preg_match('/^[' . self::CODE_ALPHABET . ']{10}$/', $c) ? $c : null;
    }

    /** @param array<string, mixed> $user */
    private function reauthenticate(array $user, string $password, string $code): void
    {
        $fresh = $this->users->findById((int) $user['id']);
        if ($fresh === null || !Auth::verifyPassword($password, (string) $fresh['password_hash'])) {
            throw new UserManagementException([t('La contraseña no es correcta.')]);
        }
        if ($this->verify((int) $user['id'], $code) === null) {
            throw new UserManagementException([t('El código no es correcto.')]);
        }
    }

    /** @return list<string> códigos nuevos en claro (solo para mostrarlos una vez) */
    private function storeCodes(int $userId): array
    {
        $this->db->execute('DELETE FROM user_recovery_codes WHERE user_id = ?', [$userId]);
        $codes = [];
        $max = strlen(self::CODE_ALPHABET) - 1;
        while (count($codes) < self::RECOVERY_CODES) {
            $raw = '';
            for ($i = 0; $i < 10; $i++) {
                $raw .= self::CODE_ALPHABET[random_int(0, $max)];
            }
            if (!isset($codes[$raw])) {
                $codes[$raw] = substr($raw, 0, 5) . '-' . substr($raw, 5);
                $this->db->insert('user_recovery_codes', ['user_id' => $userId, 'code_hash' => hash('sha256', $raw)]);
            }
        }
        return array_values($codes);
    }

    private function wipe(int $userId): void
    {
        $this->db->execute('DELETE FROM user_recovery_codes WHERE user_id = ?', [$userId]);
        $this->db->execute('DELETE FROM user_mfa WHERE user_id = ?', [$userId]);
    }
}
