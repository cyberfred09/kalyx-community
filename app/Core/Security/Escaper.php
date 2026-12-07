<?php
declare(strict_types=1);

namespace Kalyx\Core\Security;

defined('KALYX_ENTRY') || exit;

/**
 * Codificación de salida contextual (OWASP XSS Prevention Cheat Sheet).
 * Regla: escapar SIEMPRE en el punto de salida, según el contexto donde se imprime.
 */
final class Escaper
{
    private const SAFE_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /** Contenido de elementos HTML. */
    public static function html(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** Valores de atributos HTML (siempre entre comillas en la plantilla). */
    public static function attr(mixed $value): string
    {
        return self::html($value);
    }

    /**
     * Literal JavaScript completo (incluye comillas si es string).
     * Seguro dentro de <script>: no puede cerrar la etiqueta ni romper el literal.
     */
    public static function js(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    }

    /** Valores dentro de propiedades CSS. */
    public static function css(mixed $value): string
    {
        return (string) preg_replace_callback(
            '/[^a-zA-Z0-9]/u',
            static fn (array $m): string => '\\' . dechex((int) mb_ord($m[0], 'UTF-8')) . ' ',
            (string) $value
        );
    }

    /** Componente de URL (segmento o parámetro de query). */
    public static function urlComponent(mixed $value): string
    {
        return rawurlencode((string) $value);
    }

    /**
     * URL apta para href/src: bloquea esquemas peligrosos (javascript:, data:, vbscript:...).
     * Devuelve '#' si la URL no es segura. El resultado debe pasarse además por attr().
     */
    public static function safeUrl(string $url): string
    {
        $trimmed = trim($url);
        // Los navegadores ignoran espacios y caracteres de control dentro del esquema.
        $normalized = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $trimmed);
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $normalized, $m)
            && !in_array(strtolower($m[1]), self::SAFE_SCHEMES, true)) {
            return '#';
        }
        return $trimmed;
    }
}
