<?php
declare(strict_types=1);

namespace Kalyx\Domain\User;

defined('KALYX_ENTRY') || exit;

final class LoginResult
{
    /** @param array<string, mixed>|null $user */
    private function __construct(
        public readonly bool $ok,
        public readonly ?array $user = null,
        public readonly int $retryAfter = 0,
        public readonly bool $mfaRequired = false,
    ) {
    }

    /**
     * Contraseña correcta, pero la cuenta tiene verificación en dos pasos (ADR-0049, F3): aún no
     * se inicia la sesión.
     *
     * @param array<string, mixed> $user
     */
    public static function mfa(array $user): self
    {
        return new self(true, $user, 0, true);
    }

    /** @param array<string, mixed> $user */
    public static function success(array $user): self
    {
        return new self(true, $user);
    }

    public static function failed(): self
    {
        return new self(false);
    }

    public static function throttled(int $retryAfter): self
    {
        return new self(false, null, max(1, $retryAfter));
    }

    public function isThrottled(): bool
    {
        return $this->retryAfter > 0;
    }
}
