<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Menu\MenuRepository;
use Kalyx\Domain\Menu\MenuTree;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Widget «Migas de pan» para las páginas del sitio (petición del usuario, v2).
 *
 * - Sin menú: Inicio › página actual. Con un menú elegido: si la página está en él, sigue su
 *   jerarquía (Inicio › Servicios › Mantenimiento); los encabezados salen como texto.
 * - Se activa colocándolo donde se quiera: en una página concreta o en la cabecera (todas las
 *   páginas que la usan). En la portada no se muestra (se puede cambiar).
 * - Multilingüe (ADR-0043): la portada y los enlaces del idioma de la página.
 * - Marcado schema.org BreadcrumbList (microdatos) para los buscadores.
 */
final class BreadcrumbsWidget implements WidgetInterface, TranslatableWidget
{
    private const SEPARATORS = ['chevron' => '›', 'slash' => '/', 'arrow' => '→'];

    public function __construct(
        private readonly Connection $db,
        private readonly SiteSettings $settings,
        private readonly MenuRepository $menus,
        private readonly MenuWidget $menuWidget,
        private readonly SiteLanguages $languages,
    ) {
    }

    public function name(): string
    {
        return 'breadcrumbs';
    }

    public function label(): string
    {
        return t('Migas de pan');
    }

    public function schema(): array
    {
        return [
            'menu' => ['type' => 'ref', 'label' => t('Seguir la jerarquía de un menú (opcional)'), 'source' => '/admin/menus/options', 'manage' => '/admin/menus'],
            'home_label' => ['type' => 'string', 'label' => t('Texto del primer enlace (si se deja vacío, «Inicio»)'), 'max' => 60, 'default' => ''],
            'separator' => ['type' => 'enum', 'label' => t('Separador'), 'values' => array_keys(self::SEPARATORS), 'default' => 'chevron'],
            'show_current' => ['type' => 'bool', 'label' => t('Mostrar la página actual al final'), 'default' => true],
            'hide_on_home' => ['type' => 'bool', 'label' => t('Ocultar en la portada'), 'default' => true],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $home = $this->settings->homePageId();
        $page = $context->pageId !== null ? $this->db->selectOne('SELECT id, title, translation_of FROM pages WHERE id = ?', [$context->pageId]) : null;
        $group = static fn (?array $p): ?int => $p === null ? null : ($p['translation_of'] === null ? (int) $p['id'] : (int) $p['translation_of']);
        $isHome = $page !== null && $home !== null && $group($page) === $group($this->db->selectOne('SELECT id, translation_of FROM pages WHERE id = ?', [$home]));
        if ($isHome && $props['hide_on_home'] === true && !$context->editor) {
            return '';
        }

        $homeLabel = trim((string) $props['home_label']) !== '' ? (string) $props['home_label'] : t('Inicio');
        // En la portada (si no se oculta), «Inicio» es la página actual.
        $crumbs = [[$homeLabel, $isHome ? null : $context->url($this->languages->path($context->locale, null))]];
        if (!$isHome) {
            foreach ($this->ancestors($props, $context, $page) as $crumb) {
                $crumbs[] = $crumb;
            }
            if ($props['show_current'] === true) {
                // En el editor de una parte (cabecera) no hay página: un ejemplo.
                $crumbs[] = [$page !== null ? (string) $page['title'] : t('Página actual'), null];
            }
        }
        if (count($crumbs) < 2 && !$isHome && !$context->editor) {
            return '';
        }

        $items = '';
        foreach (array_values($crumbs) as $i => [$label, $href]) {
            $name = '<span itemprop="name">' . Escaper::html($label) . '</span>';
            $last = $i === count($crumbs) - 1;
            $body = $href !== null
                ? '<a itemprop="item" href="' . Escaper::attr(Escaper::safeUrl($href)) . '">' . $name . '</a>'
                : '<span' . ($last ? ' aria-current="page"' : '') . '>' . $name . '</span>';
            $items .= '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">' . $body
                . '<meta itemprop="position" content="' . ($i + 1) . '"></li>';
        }
        $sep = isset(self::SEPARATORS[$props['separator']]) ? (string) $props['separator'] : 'chevron';
        return '<nav class="k-crumbs k-crumbs-' . $sep . '" aria-label="' . Escaper::attr(t('Estás en')) . '">'
            . '<ol itemscope itemtype="https://schema.org/BreadcrumbList">' . $items . '</ol></nav>';
    }

    /**
     * Niveles intermedios según el menú elegido: la rama que lleva hasta la página actual.
     *
     * @param array<string, mixed>|null $page
     * @return list<array{0: string, 1: string|null}>
     */
    private function ancestors(array $props, RenderContext $context, ?array $page): array
    {
        $menu = isset($props['menu']) ? $this->menus->find((int) $props['menu']) : null;
        if ($menu !== null) {
            $menu = $this->menus->versionIn($menu, $context->locale) ?? $menu;
        }
        if ($menu === null || $page === null) {
            return [];
        }
        $targets = $this->menuWidget->pages(MenuTree::pageIds($menu['items']), $context->locale);
        $branch = self::branch($menu['items'], static function (array $item) use ($targets, $page): bool {
            return ($item['type'] ?? '') === 'page' && isset($targets[(int) $item['page_id']]) && $targets[(int) $item['page_id']]['id'] === (int) $page['id'];
        });
        if ($branch === null) {
            return [];
        }
        array_pop($branch); // la propia página: se añade aparte («Mostrar la página actual»)
        $out = [];
        foreach ($branch as $item) {
            $href = null;
            if ($item['type'] === 'page') {
                $t = $targets[(int) $item['page_id']] ?? null;
                if ($t === null || !$t['published']) {
                    continue;
                }
                $href = $context->url($t['path']);
            } elseif ($item['type'] === 'link') {
                $href = $context->url((string) $item['url']);
            }
            $out[] = [(string) $item['label'], $href];
        }
        return $out;
    }

    /**
     * Camino de elementos desde la raíz hasta el primero que cumple $match, o null.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>|null
     */
    private static function branch(array $items, callable $match): ?array
    {
        foreach ($items as $item) {
            if ($match($item)) {
                return [$item];
            }
            $below = self::branch($item['children'] ?? [], $match);
            if ($below !== null) {
                return [$item, ...$below];
            }
        }
        return null;
    }

    public function declarations(array $props): array
    {
        return [];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'color', 'typography', 'layer'];
    }

    public function assets(): array
    {
        return [];
    }

    public function translatable(): array
    {
        return ['home_label' => 'text'];
    }
}
