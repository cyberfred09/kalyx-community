<?php
declare(strict_types=1);

namespace Kalyx\Core\Security;

defined('KALYX_ENTRY') || exit;

/**
 * Token anti-CSRF sin sesión para los formularios públicos de visitantes (v2, comercio C3: entrar,
 * registrarse, recuperar el acceso…). Así ver esos formularios no crea ninguna cookie: la sesión
 * empieza al iniciar sesión.
 *
 * Es un HMAC-SHA256 (clave derivada de app.key) del propósito del formulario y la hora de emisión,
 * válido 2 horas. Va con una comprobación del origen (Origin o Sec-Fetch-Site) en el controlador:
 * otro sitio no puede enviar el formulario en nombre del navegador.
 */
final class GuestFormToken
{
    public const FIELD = '_gt';
    public const TTL = 7200;

    private readonly string $key;

    public function __construct(string $appKey)
    {
        if ($appKey === '') {
            throw new \RuntimeException('Falta la clave de la aplicación (app.key).');
        }
        $this->key = hash_hmac('sha256', 'kalyx-guest-forms-v1', $appKey, true);
    }

    public static function fromConfig(string $base64Key): self
    {
        $raw = base64_decode($base64Key, true);
        return new self($raw === false ? $base64Key : $raw);
    }

    public function issue(string $purpose, ?int $now = null): string
    {
        $ts = $now ?? time();
        return $ts . '.' . $this->mac($purpose, $ts);
    }

    public function valid(mixed $token, string $purpose, ?int $now = null): bool
    {
        if (!is_string($token) || !preg_match('/^(\d{10})\.([A-Za-z0-9_-]{43})$/', $token, $m)) {
            return false;
        }
        $age = ($now ?? time()) - (int) $m[1];
        return $age >= 0 && $age <= self::TTL && hash_equals($this->mac($purpose, (int) $m[1]), $m[2]);
    }

    private function mac(string $purpose, int $ts): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $purpose . '|' . $ts, $this->key, true)), '+/', '-_'), '=');
    }
}
