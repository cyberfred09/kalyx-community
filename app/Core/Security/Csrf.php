<?php
declare(strict_types=1);

namespace Kalyx\Core\Security;

defined('KALYX_ENTRY') || exit;

/**
 * Tokens CSRF sincronizados por sesión con comparación en tiempo constante.
 */
final class Csrf
{
    public const FIELD = '_csrf';
    public const HEADER = 'X-CSRF-Token';
    private const SESSION_KEY = '_csrf_token';

    public function __construct(private readonly Session $session)
    {
    }

    public function token(): string
    {
        $token = $this->session->get(self::SESSION_KEY);
        if (!is_string($token) || strlen($token) !== 64) {
            $token = Crypto::randomToken(32);
            $this->session->set(self::SESSION_KEY, $token);
        }
        return $token;
    }

    public function validate(mixed $candidate): bool
    {
        $token = $this->session->get(self::SESSION_KEY);
        return is_string($token) && is_string($candidate) && $candidate !== '' && hash_equals($token, $candidate);
    }

    /** Invalida el token actual (tras login/logout). */
    public function rotate(): string
    {
        $this->session->remove(self::SESSION_KEY);
        return $this->token();
    }

    /** Campo oculto listo para imprimir en formularios. */
    public function field(): string
    {
        return '<input type="hidden" name="' . self::FIELD . '" value="' . Escaper::attr($this->token()) . '">';
    }
}
