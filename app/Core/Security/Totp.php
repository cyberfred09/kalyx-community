<?php
declare(strict_types=1);

namespace Kalyx\Core\Security;

defined('KALYX_ENTRY') || exit;

/**
 * Códigos de un solo uso basados en el tiempo (TOTP, RFC 6238 sobre HOTP, RFC 4226), con
 * HMAC-SHA1, pasos de 30 s y 6 dígitos: lo que entienden todas las apps de autenticación
 * (ADR-0049, F1). Sin dependencias.
 */
final class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;
    /** Pasos de tolerancia a cada lado (relojes desajustados). */
    public const WINDOW = 1;
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Secreto nuevo de 160 bits en Base32 (32 caracteres). */
    public static function newSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function step(?int $now = null): int
    {
        return intdiv($now ?? time(), self::PERIOD);
    }

    /** Código HOTP del paso indicado (RFC 4226, truncado dinámico). */
    public static function code(string $secret, int $step, int $digits = self::DIGITS): string
    {
        $key = self::base32Decode($secret);
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
        return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Comprueba un código dentro de la ventana. Devuelve el paso que coincide, o null. Solo
     * acepta pasos posteriores a $lastStep: un código no vale dos veces (anti-repetición).
     */
    public static function verify(string $secret, string $code, ?int $lastStep = null, ?int $now = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (!preg_match('/^\d{' . self::DIGITS . '}$/', $code)) {
            return null;
        }
        $current = self::step($now);
        $match = null;
        for ($i = -self::WINDOW; $i <= self::WINDOW; $i++) {
            $step = $current + $i;
            // Se recorren todos los pasos (sin salir antes) para no dar pistas por el tiempo.
            if (hash_equals(self::code($secret, $step), $code) && ($lastStep === null || $step > $lastStep)) {
                $match = $step;
            }
        }
        return $match;
    }

    /** Dirección otpauth:// para la app (se muestra como QR y como texto). */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        return 'otpauth://totp/' . $label . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    public static function base32Decode(string $text): string
    {
        $text = strtoupper((string) preg_replace('/[\s=-]+/', '', $text));
        $bits = '';
        foreach (str_split($text) as $char) {
            $pos = strpos(self::BASE32, $char);
            if ($pos === false) {
                throw new \InvalidArgumentException('Secreto TOTP no válido.');
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }
}
