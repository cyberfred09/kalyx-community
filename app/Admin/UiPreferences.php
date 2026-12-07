<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\Request;

defined('KALYX_ENTRY') || exit;

/**
 * Preferencias de interfaz del panel por navegador (ADR-0041): tema claro, oscuro o el del
 * sistema, y barra lateral plegada. Van en cookies que lee el servidor para pintar la página ya
 * con su tema (sin parpadeo y sin JavaScript en línea, compatible con la CSP). No son datos
 * sensibles: solo se aceptan valores de una lista cerrada.
 */
final class UiPreferences
{
    public const THEME_COOKIE = 'kalyx_theme';
    public const NAV_COOKIE = 'kalyx_nav';
    /** Columnas del contenido (v4, V4-a): sin cookie, dos en pantallas anchas; 'one', una. */
    public const COLS_COOKIE = 'kalyx_cols';
    public const THEMES = ['light', 'dark'];
    private const YEAR = 31536000;

    /** 'light' | 'dark' | null (null = el del sistema operativo, con prefers-color-scheme). */
    public static function theme(Request $request): ?string
    {
        $value = $request->cookie(self::THEME_COOKIE);
        return in_array($value, self::THEMES, true) ? $value : null;
    }

    public static function oneColumn(Request $request): bool
    {
        return $request->cookie(self::COLS_COOKIE) === 'one';
    }

    public static function navCollapsed(Request $request): bool
    {
        return $request->cookie(self::NAV_COOKIE) === 'collapsed';
    }

    /** Cabecera Set-Cookie para guardar (o borrar, con null) una preferencia. */
    public static function cookie(Request $request, string $name, ?string $value): string
    {
        $path = $request->basePath() . '/';
        return $name . '=' . ($value ?? '') . '; Path=' . $path . '; Max-Age=' . ($value === null ? 0 : self::YEAR)
            . '; SameSite=Lax; HttpOnly' . ($request->isSecure() ? '; Secure' : '');
    }
}
