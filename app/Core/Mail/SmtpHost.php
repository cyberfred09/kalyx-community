<?php
declare(strict_types=1);

namespace Kalyx\Core\Mail;

defined('KALYX_ENTRY') || exit;

/**
 * Destinos SMTP permitidos (revisión de seguridad L3, B3: SSRF). Se rechazan las direcciones
 * de enlace local (169.254.0.0/16, donde están los metadatos de las nubes), «sin destino»
 * (0.0.0.0/8) y multidifusión, también si un nombre resuelve a ellas. Las direcciones privadas
 * y el propio equipo son legítimas (un relé de correo local) y solo se avisan.
 */
final class SmtpHost
{
    private const METADATA_NAMES = ['metadata', 'metadata.google.internal', 'metadata.goog', 'instance-data'];

    /** Motivo para rechazarlo, o null si se puede usar. */
    public static function blocked(string $host): ?string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if (in_array($host, self::METADATA_NAMES, true)) {
            return t('Ese servidor es el servicio de metadatos de la nube: no se permite.');
        }
        foreach (self::addresses($host) as $ip) {
            if (self::inRange($ip, '169.254.0.0', 16) || self::inRange($ip, '0.0.0.0', 8) || self::inRange($ip, '224.0.0.0', 4)) {
                return t('El servidor apunta a una dirección no permitida ({ip}: enlace local, metadatos de la nube o reservada).', ['ip' => $ip]);
            }
        }
        return null;
    }

    /** ¿Es una dirección interna (privada o este mismo equipo)? Para avisar, no para bloquear. */
    public static function isInternal(string $host): bool
    {
        foreach (self::addresses(strtolower(trim($host))) as $ip) {
            if (self::inRange($ip, '10.0.0.0', 8) || self::inRange($ip, '172.16.0.0', 12) || self::inRange($ip, '192.168.0.0', 16) || self::inRange($ip, '127.0.0.0', 8)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> IPv4 del host (la propia si es una IP; vacío si no resuelve) */
    private static function addresses(string $host): array
    {
        if ($host === '') {
            return [];
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return [$host];
        }
        return @gethostbynamel($host) ?: [];
    }

    private static function inRange(string $ip, string $base, int $bits): bool
    {
        $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;
        return (ip2long($ip) & $mask) === (ip2long($base) & $mask);
    }
}
