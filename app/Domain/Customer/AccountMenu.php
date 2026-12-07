<?php
declare(strict_types=1);

namespace Kalyx\Domain\Customer;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Site\PublicRoutes;

defined('KALYX_ENTRY') || exit;

/**
 * «Regístrate / Inicia sesión» o «Nombre · Salir» en el sitio público: franja superior de todas
 * las páginas (SiteView) y widget «Mi cuenta». El HTML es el mismo para todos, así que las páginas se pueden guardar en
 * caché: account-menu.js pregunta a /cuenta/estado (sin caché, mismo origen) y, con la sesión
 * iniciada, pone el nombre, que lleva a «Mi cuenta», y «Salir» (POST con el token CSRF de la sesión).
 * Sin área de cliente (ni tienda ni membresías activas) no pinta nada.
 */
final class AccountMenu
{
    public const SCRIPT = 'assets/js/site/account-menu.js';
    public const STATUS = 'estado';
    /** Ajustes → Módulos: franja en todas las páginas (bool; si no está guardado, sí). */
    public const BAR_SETTING = 'site.account_bar';

    public function __construct(
        private readonly CustomerAccounts $accounts,
        private readonly PublicRoutes $routes,
        private readonly \Kalyx\Domain\Site\SiteSettings $settings,
    ) {
    }

    /** ¿Se pinta la franja de la cuenta en todas las páginas? (el widget no depende de esto) */
    public function barEnabled(): bool
    {
        return $this->settings->get(self::BAR_SETTING, true) !== false;
    }

    /** @param callable(string): string $url ruta del sitio → URL con la carpeta de instalación */
    public function html(string $locale, callable $url): string
    {
        if (!$this->accounts->enabled()) {
            return '';
        }
        $status = $url($this->routes->path('account', $locale, self::STATUS));
        $login = $url($this->routes->path('account', $locale, 'login'));
        $register = $url($this->routes->path('account', $locale, 'register'));
        $icon = '<svg class="k-account-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="8" r="4" fill="none" stroke="currentColor" stroke-width="2"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';
        // data-base: carpeta de instalación, para que «Inicia sesión» vuelva a la página actual (?next=).
        return '<div class="k-account-menu" data-k-account="' . Escaper::attr($status) . '" data-base="' . Escaper::attr(rtrim($url('/'), '/')) . '" data-label-logout="' . Escaper::attr(t('Salir')) . '" data-label-account="'
            . Escaper::attr(t('Mi cuenta: {nombre}')) . '">' . $icon
            . '<span class="k-account-guest"><a class="k-account-register" href="' . Escaper::attr($register) . '">' . Escaper::html(t('Regístrate')) . '</a>'
            . '<span class="k-account-sep" aria-hidden="true">/</span>'
            . '<a class="k-account-login" href="' . Escaper::attr($login) . '">' . Escaper::html(t('Inicia sesión')) . '</a></span></div>';
    }
}
