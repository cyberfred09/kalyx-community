<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;

defined('KALYX_ENTRY') || exit;

/**
 * Guarda una preferencia de interfaz (tema o barra lateral) y vuelve a la pantalla de origen.
 * POST con CSRF; la vuelta solo admite rutas del propio panel (sin redirecciones abiertas).
 */
final class UiController
{
    public function save(Request $request): Response
    {
        $back = (string) $request->input('back', '/admin');
        if (!preg_match('~^/admin(?:/[A-Za-z0-9/_\-]*)?(?:\?[A-Za-z0-9_=&%.\-]*)?$~D', $back)) {
            $back = '/admin';
        }
        $response = Response::redirect($request->url($back), 303);
        $theme = $request->input('theme');
        $nav = $request->input('nav');
        $cols = $request->input('cols');
        if (in_array($theme, ['light', 'dark', 'system'], true)) {
            return $response->withHeader('Set-Cookie', UiPreferences::cookie($request, UiPreferences::THEME_COOKIE, $theme === 'system' ? null : $theme));
        }
        if (in_array($nav, ['collapsed', 'open'], true)) {
            return $response->withHeader('Set-Cookie', UiPreferences::cookie($request, UiPreferences::NAV_COOKIE, $nav === 'collapsed' ? 'collapsed' : null));
        }
        if (in_array($cols, ['one', 'two'], true)) {
            return $response->withHeader('Set-Cookie', UiPreferences::cookie($request, UiPreferences::COLS_COOKIE, $cols === 'one' ? 'one' : null));
        }
        return $response;
    }
}
