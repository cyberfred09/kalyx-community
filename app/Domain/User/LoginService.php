<?php
declare(strict_types=1);

namespace Kalyx\Domain\User;

use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\RateLimiter;

defined('KALYX_ENTRY') || exit;

/**
 * Verificación de credenciales con defensas contra fuerza bruta y enumeración:
 *
 * - Límite por cuenta (5 fallos / 15 min) y por IP (30 fallos / 15 min).
 *   La clave de cuenta se basa en el email introducido, exista o no, así que el
 *   bloqueo no revela qué cuentas existen.
 * - Tiempo constante: si el usuario no existe se verifica contra un hash ficticio
 *   con los mismos parámetros Argon2id.
 * - Mismo resultado para email inexistente, contraseña errónea o usuario inactivo.
 * - Rehash transparente si cambian los parámetros de password_hash().
 * - Cada intento queda en el log de auditoría.
 */
final class LoginService
{
    public const MAX_ATTEMPTS_PER_ACCOUNT = 5;
    public const MAX_ATTEMPTS_PER_IP = 30;
    public const DECAY_SECONDS = 900;

    /** Hash Argon2id de un valor aleatorio descartado (m=65536, t=4, p=1). */
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$RHJ2YmNQY1p2RUlVUUFZUw$vEcFAlMXQpS/VivtpSTcMAsnmCNVNtF9BaotJQtVEkk';

    public function __construct(
        private readonly UserRepository $users,
        private readonly RateLimiter $limiter,
        private readonly AuditTrail $audit,
        private readonly ?TwoFactor $twoFactor = null,
    ) {
    }

    /**
     * @param 'panel'|'customer' $area dónde se entra: el panel solo admite cuentas del equipo y el
     *                                 área de cliente solo clientes (v2, ADR-0051). Una cuenta del
     *                                 área equivocada cuenta como un fallo, sin decir por qué.
     */
    public function attempt(string $email, string $password, string $ip, string $userAgent, string $area = 'panel'): LoginResult
    {
        $email = UserRepository::normalizeEmail($email);
        $accountKey = 'login:account:' . $email;
        $ipKey = 'login:ip:' . $ip;

        if ($this->limiter->tooManyAttempts($accountKey, self::MAX_ATTEMPTS_PER_ACCOUNT)
            || $this->limiter->tooManyAttempts($ipKey, self::MAX_ATTEMPTS_PER_IP)) {
            return LoginResult::throttled(max($this->limiter->availableIn($accountKey), $this->limiter->availableIn($ipKey)));
        }

        $user = $email !== '' && strlen($email) <= 255 ? $this->users->findByEmail($email) : null;
        $passwordOk = password_verify($password, $user['password_hash'] ?? self::DUMMY_HASH);

        $isCustomer = ($user['role_slug'] ?? null) === \Kalyx\Core\Security\Rbac::CUSTOMER_ROLE;
        $wrongArea = $user !== null && $isCustomer !== ($area === 'customer');
        if ($user === null || !$passwordOk || $user['is_active'] !== true || $wrongArea) {
            $this->limiter->hit($accountKey, self::DECAY_SECONDS);
            $this->limiter->hit($ipKey, self::DECAY_SECONDS);
            $this->audit->record(null, 'auth.login_failed', 'user', $user !== null ? (string) $user['id'] : '-', [
                'email' => mb_substr($email, 0, 255),
                'reason' => match (true) {
                    $user === null => 'unknown_user',
                    !$passwordOk => 'bad_password',
                    $user['is_active'] !== true => 'inactive_user',
                    default => 'wrong_area',
                },
            ], $ip, $userAgent);
            return LoginResult::failed();
        }

        if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID)) {
            $user['password_hash'] = password_hash($password, PASSWORD_ARGON2ID);
            $this->users->updatePasswordHash((int) $user['id'], $user['password_hash']);
        }
        if ($this->twoFactor?->enabled((int) $user['id'])) {
            // Falta el segundo paso: el límite de la cuenta sigue contando hasta acertar el código.
            return LoginResult::mfa($user);
        }
        $this->limiter->clear($accountKey);
        $this->audit->record((int) $user['id'], 'auth.login', 'user', (string) $user['id'], null, $ip, $userAgent);

        return LoginResult::success($user);
    }

    /**
     * Segundo paso del inicio de sesión (ADR-0049, F3): el código TOTP o uno de recuperación.
     * Cuenta para el límite de la cuenta y de la IP como un fallo de contraseña.
     *
     * @param array<string, mixed> $user
     * @return 'totp'|'recovery_code'|'throttled'|null
     */
    public function attemptMfa(array $user, string $code, string $ip, string $userAgent): ?string
    {
        $accountKey = 'login:account:' . UserRepository::normalizeEmail((string) $user['email']);
        $ipKey = 'login:ip:' . $ip;
        if ($this->twoFactor === null) {
            return null;
        }
        if ($this->limiter->tooManyAttempts($accountKey, self::MAX_ATTEMPTS_PER_ACCOUNT) || $this->limiter->tooManyAttempts($ipKey, self::MAX_ATTEMPTS_PER_IP)) {
            return 'throttled';
        }
        $method = $this->twoFactor->verify((int) $user['id'], $code);
        if ($method === null) {
            $this->limiter->hit($accountKey, self::DECAY_SECONDS);
            $this->limiter->hit($ipKey, self::DECAY_SECONDS);
            $this->audit->record(null, 'auth.mfa_failed', 'user', (string) $user['id'], null, $ip, $userAgent);
            return $this->limiter->tooManyAttempts($accountKey, self::MAX_ATTEMPTS_PER_ACCOUNT) ? 'throttled' : null;
        }
        $this->limiter->clear($accountKey);
        $this->audit->record((int) $user['id'], 'auth.login', 'user', (string) $user['id'], ['mfa' => $method], $ip, $userAgent);
        return $method;
    }
}
