<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Application;
use Kalyx\Core\Config;
use Kalyx\Core\Modules\ModuleRegistry;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Middleware\SecurityHeadersMiddleware;
use Kalyx\Core\Security\Csrf;
use Kalyx\Core\Security\Rbac;
use Kalyx\Core\Security\Session;
use Kalyx\Core\View;

defined('KALYX_ENTRY') || exit;

/**
 * Renderiza páginas del panel dentro del layout, con la navegación filtrada
 * por los permisos del usuario actual.
 */
final class AdminView
{
    private const FLASH_KEY = '_admin_flash';

    /** @var list<array{label: string, path: string, permission: string, ready: bool, icon: string}> */
    private const NAV = [
        ['label' => /* @t */ 'Escritorio', 'path' => '/admin', 'permission' => 'admin.access', 'ready' => true, 'icon' => '◧'],
        ['label' => /* @t */ 'Páginas', 'path' => '/admin/pages', 'permission' => 'page.view', 'ready' => true, 'icon' => '▤'],
        ['label' => /* @t */ 'Diseño', 'path' => '/admin/layout', 'permission' => 'layout.manage', 'ready' => true, 'icon' => '▦'],
        ['label' => /* @t */ 'Menús', 'path' => '/admin/menus', 'permission' => 'menu.manage', 'ready' => true, 'icon' => '☰'],
        ['label' => /* @t */ 'Medios', 'path' => '/admin/media', 'permission' => 'media.upload', 'ready' => true, 'icon' => '▣'],
        ['label' => /* @t */ 'Usuarios', 'path' => '/admin/users', 'permission' => 'user.manage', 'ready' => true, 'icon' => '◉'],
        ['label' => /* @t */ 'Auditoría', 'path' => '/admin/audit', 'permission' => 'audit.view', 'ready' => true, 'icon' => '◈'],
        ['label' => /* @t */ 'Ajustes', 'path' => '/admin/settings', 'permission' => 'system.settings', 'ready' => true, 'icon' => '⚙'],
        ['label' => /* @t */ 'Copias', 'path' => '/admin/backups', 'permission' => 'system.backup', 'ready' => true, 'icon' => '⛁'],
        ['label' => /* @t */ 'Conversaciones', 'path' => '/admin/assistants/conversations', 'permission' => 'agent.conversations', 'ready' => true, 'icon' => '✉'],
        ['label' => /* @t */ 'Agenda', 'path' => '/admin/agenda', 'permission' => 'agenda.manage', 'ready' => true, 'icon' => '◷'],
    ];

    private readonly View $view;

    public function __construct(
        Application $app,
        private readonly Config $config,
        private readonly Csrf $csrf,
        private readonly Rbac $rbac,
        private readonly Session $session,
        private readonly ModuleRegistry $modules,
        private readonly \Kalyx\Domain\Site\Locale $locale,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
    ) {
        $this->view = new View($app->root() . '/app/Admin/templates');
    }

    /**
     * @param array<string, mixed> $data
     * @param string|null $templates carpeta de plantillas de un módulo (ADR-0031); por defecto, las del panel
     */
    public function page(Request $request, string $template, string $title, array $data = [], int $status = 200, ?string $templates = null): Response
    {
        /** @var array<string, mixed> $user */
        $user = $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        $common = $this->common($request) + ['user' => $user];

        $nav = [];
        // Las entradas de los módulos van antes de Usuarios, Auditoría y Ajustes.
        $items = self::NAV;
        array_splice($items, 5, 0, $this->modules->nav());
        foreach ($items as $item) {
            if ($item['path'] === '/admin/agenda' && !\Kalyx\Core\Edition::has('agenda')) {
                continue; // sin agenda en Community (ADR-0059)
            }
            if ($this->rbac->can((int) $user['id'], $item['permission'])) {
                $item['active'] = $item['path'] === '/admin'
                    ? $request->path() === '/admin'
                    : str_starts_with($request->path(), $item['path']);
                $nav[] = $item;
            }
        }

        $crumbs = $this->crumbs($request, $title, $nav, is_array($data['crumbs'] ?? null) ? $data['crumbs'] : []);
        $content = ($templates !== null ? new View($templates) : $this->view)->render($template, $data + $common);
        $flash = $this->session->get(self::FLASH_KEY);
        if ($flash !== null) {
            $this->session->remove(self::FLASH_KEY);
        }
        return $this->respond($this->view->render('layout', $common + [
            'content' => $content,
            'title' => $title,
            'nav' => $nav,
            'crumbs' => $crumbs,
            'flash' => is_array($flash) ? $flash : [],
        ]), $status);
    }

    /**
     * Migas de pan del panel: Escritorio › sección › (niveles intermedios) › página actual.
     *
     * - La sección es la entrada del menú cuyo enlace es el prefijo más largo de la ruta actual.
     * - Las pantallas de configuración que se abren desde Ajustes (las de los módulos, IA, Mi perfil…)
     *   cuelgan de Ajustes o del Escritorio.
     * - Un controlador puede añadir niveles con $data['crumbs'] = [[etiqueta, ruta], …] (p. ej.
     *   Formularios › «Contacto» › Respuestas). Solo rutas internas del panel.
     *
     * @param list<array<string, mixed>> $nav menú visible para el usuario
     * @param list<mixed> $extra
     * @return list<array{label: string, path: string|null}> la última, sin enlace (página actual)
     */
    private function crumbs(Request $request, string $title, array $nav, array $extra): array
    {
        $path = $request->path();
        if ($path === '/admin') {
            return [];
        }
        $out = [['label' => t('Escritorio'), 'path' => '/admin']];
        $section = null;
        foreach ($nav as $item) {
            if ($item['path'] !== '/admin' && ($path === $item['path'] || str_starts_with($path, $item['path'] . '/'))
                && ($section === null || strlen($item['path']) > strlen($section['path']))) {
                $section = $item;
            }
        }
        if ($section === null) {
            // Pantallas a las que se llega desde Ajustes: las de los módulos opcionales y la de IA.
            $fromSettings = $path === '/admin/ai' || str_starts_with($path, '/admin/ai/') || $path === '/admin/assistants' || str_starts_with($path, '/admin/assistants/')
                || $path === '/admin/api' || str_starts_with($path, '/admin/api/');
            foreach ($this->modules->all() as $m) {
                if (isset($m['settings']) && ($path === $m['settings'] || str_starts_with($path, $m['settings'] . '/'))) {
                    $fromSettings = true;
                }
            }
            if ($fromSettings) {
                $section = ['label' => 'Ajustes', 'path' => '/admin/settings'];
            }
        }
        if ($section !== null && $section['path'] !== $path) {
            $out[] = ['label' => t((string) $section['label']), 'path' => (string) $section['path']];
        }
        foreach ($extra as $c) {
            if (is_array($c) && is_string($c[0] ?? null) && is_string($c[1] ?? null) && str_starts_with($c[1], '/admin') && !str_starts_with($c[1], '//')) {
                $out[] = ['label' => $c[0], 'path' => $c[1]];
            }
        }
        $out[] = ['label' => $section !== null && $section['path'] === $path ? t((string) $section['label']) : $title, 'path' => null];
        return $out;
    }

    /**
     * Mensaje para la siguiente página del panel (patrón Post/Redirect/Get).
     *
     * @param 'ok'|'warn'|'fail'|'info' $level
     */
    public function flash(string $level, string $message): void
    {
        $messages = (array) $this->session->get(self::FLASH_KEY, []);
        $messages[] = [$level, $message];
        $this->session->set(self::FLASH_KEY, $messages);
    }

    /**
     * Página independiente (sin layout del panel), p. ej. el login.
     *
     * @param array<string, mixed> $data
     */
    public function standalone(Request $request, string $template, array $data = [], int $status = 200): Response
    {
        return $this->respond($this->view->render($template, $data + $this->common($request)), $status);
    }

    /** @return array<string, mixed> */
    private function common(Request $request): array
    {
        // Idioma del panel: el del usuario con sesión o, si no hay o no eligió, el del sitio (ADR-0042).
        $user = $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        $tr = $this->locale->forUser(is_array($user) ? $user : null);
        return [
            't' => static fn (string $text, array $params = [], ?string $context = null): string => $tr->t($text, $params, $context),
            'tr' => $tr,
            'lang' => $tr->locale(),
            'csrfField' => $this->csrf->field(),
            'nonce' => (string) $request->attribute(SecurityHeadersMiddleware::NONCE_ATTRIBUTE, ''),
            'url' => static fn (string $path): string => $request->url($path),
            'siteName' => $this->profile->name(),
            'version' => Application::VERSION,
            'product' => \Kalyx\Core\Edition::productName(),
            // Preferencias de interfaz del navegador (ADR-0041).
            'theme' => UiPreferences::theme($request),
            'navCollapsed' => UiPreferences::navCollapsed($request),
            'oneColumn' => UiPreferences::oneColumn($request),
            'here' => $request->path(),
        ];
    }

    private function respond(string $html, int $status): Response
    {
        return Response::html($html, $status)
            ->withHeader('Cache-Control', 'no-store, max-age=0')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
