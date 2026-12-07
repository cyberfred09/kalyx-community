<?php
declare(strict_types=1);

namespace Modules\Forms\Domain;

defined('KALYX_ENTRY') || exit;

/**
 * Token firmado de un formulario público (ADR-0032): sustituye al CSRF de sesión (el sitio no
 * abre sesión a los visitantes) y mide el tiempo de relleno. HMAC-SHA256 con una subclave
 * derivada de la clave de la aplicación sobre formulario, versión y hora.
 */
final class FormToken
{
    public const MIN_SECONDS = 3;
    public const TTL = 7200;

    private readonly string $key;

    public function __construct(string $appKey)
    {
        if ($appKey === '') {
            throw new \RuntimeException('Falta la clave de la aplicación (app.key).');
        }
        $this->key = hash_hmac('sha256', 'kalyx-forms-v1', $appKey, true);
    }

    public static function fromConfig(string $base64Key): self
    {
        $raw = base64_decode($base64Key, true);
        return new self($raw === false ? $base64Key : $raw);
    }

    public function issue(int $formId, int $versionId, ?int $now = null): string
    {
        $ts = $now ?? time();
        return $ts . '.' . $this->mac($formId, $versionId, $ts);
    }

    /**
     * @return 'ok'|'invalid'|'too_fast'|'expired'
     */
    public function check(string $token, int $formId, int $versionId, ?int $now = null): string
    {
        if (!preg_match('/^(\d{10})\.([A-Za-z0-9_-]{43})$/', $token, $m)) {
            return 'invalid';
        }
        if (!hash_equals($this->mac($formId, $versionId, (int) $m[1]), $m[2])) {
            return 'invalid';
        }
        $age = ($now ?? time()) - (int) $m[1];
        return match (true) {
            $age < self::MIN_SECONDS => 'too_fast',
            $age > self::TTL => 'expired',
            default => 'ok',
        };
    }

    /** Huella de la IP para el limitador de envíos (nunca se guarda la IP en claro). */
    public function fingerprint(string $ip, int $formId): string
    {
        return substr(hash_hmac('sha256', "ip|{$formId}|{$ip}", $this->key), 0, 32);
    }

    private function mac(int $formId, int $versionId, int $ts): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', "{$formId}|{$versionId}|{$ts}", $this->key, true)), '+/', '-_'), '=');
    }
}
