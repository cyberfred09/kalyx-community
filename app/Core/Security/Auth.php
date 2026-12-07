<?php
declare(strict_types=1);

namespace Kalyx\Core\Security;

defined('KALYX_ENTRY') || exit;

/**
 * Estado de autenticación del usuario actual (basado en sesión).
 * La verificación de credenciales vive en el dominio User.
 */
final class Auth
{
    private const SESSION_KEY = '_auth_user_id';
    private const STAMP_KEY = '_auth_stamp';

    public function __construct(
        private readonly Session $session,
        private readonly Csrf $csrf,
    ) {
    }

    public function id(): ?int
    {
        $id = $this->session->get(self::SESSION_KEY);
        return is_int($id) ? $id : null;
    }

    public function check(): bool
    {
        return $this->id() !== null;
    }

    /**
     * Huella de las credenciales con la que se inició la sesión (ver credentialStamp()).
     */
    public function stamp(): ?string
    {
        $stamp = $this->session->get(self::STAMP_KEY);
        return is_string($stamp) ? $stamp : null;
    }

    /**
     * Inicia sesión: regenera el id de sesión (anti session fixation) y rota el token CSRF.
     * $stamp liga la sesión a las credenciales actuales: si cambian, la sesión deja de valer.
     */
    public function login(int $userId, string $stamp): void
    {
        $this->session->regenerate();
        $this->session->set(self::SESSION_KEY, $userId);
        $this->session->set(self::STAMP_KEY, $stamp);
        $this->csrf->rotate();
    }

    public function logout(): void
    {
        $this->session->destroy();
    }

    /**
     * Huella derivada del hash de la contraseña. Al cambiar la contraseña cambia el
     * hash (y su sal), así que todas las sesiones abiertas con la anterior caducan.
     * Solo se guarda en la sesión, en el servidor.
     */
    public static function credentialStamp(string $passwordHash): string
    {
        return hash('sha256', 'kalyx-session|' . $passwordHash);
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }
}
