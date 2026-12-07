<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Menu\MenuRepository;
use Kalyx\Domain\Menu\MenuTree;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Widget «Menú» (L4b, docs/diseno/menus.md N5–N8). Pinta un menú del gestor como navegación
 * accesible (patrón *disclosure navigation*, no role="menu"):
 *
 * - <nav aria-label> con listas anidadas; submenús desplegables con <details>/<summary>
 *   (teclado y lectores de pantalla sin JavaScript) o siempre visibles.
 * - Páginas enlazadas por id: la URL se calcula ahora (la portada es «/»); las no publicadas no
 *   se muestran en el sitio (en el editor, atenuadas). Un encabezado sin hijos visibles se omite.
 * - Página actual con aria-current="page" y su rama marcada, calculado aquí (sin JS).
 * - Sitio multilingüe (ADR-0043, M8): si el menú elegido tiene versión en el idioma de la página,
 *   se pinta esa versión (una sola cabecera sirve para todos los idiomas). Además, un enlace a una
 *   página lleva a su traducción publicada en
 *   el idioma de la página que se está viendo, si existe; así un menú sirve aunque no se haya
 *   copiado para cada idioma. URL con el prefijo del idioma (/en/about) y portada de cada idioma.
 * - Móvil (≤ 640 px): un menú horizontal se agrupa en un botón «Menú» (<details>, sin JS);
 *   menu.js solo añade cerrar con Esc o al pulsar fuera y abrir al pasar el ratón.
 */
final class MenuWidget implements WidgetInterface, TranslatableWidget
{
    public function __construct(
        private readonly MenuRepository $menus,
        private readonly Connection $db,
        private readonly SiteSettings $settings,
        private readonly ?\Kalyx\Domain\Site\SiteLanguages $languages = null,
    ) {
    }

    public function name(): string
    {
        return 'menu';
    }

    public function label(): string
    {
        return t('Menú');
    }

    public function schema(): array
    {
        return [
            'menu' => ['type' => 'ref', 'label' => t('Menú'), 'source' => '/admin/menus/options', 'manage' => '/admin/menus'],
            'orientation' => ['type' => 'enum', 'label' => t('Disposición'), 'values' => ['horizontal', 'vertical'], 'default' => 'horizontal'],
            'submenus' => ['type' => 'enum', 'label' => t('Submenús'), 'values' => ['dropdown', 'open'], 'default' => 'dropdown'],
            'compact' => ['type' => 'bool', 'label' => t('En móvil, agrupar en un botón «Menú» (solo horizontal)'), 'default' => true],
            'aria_label' => ['type' => 'string', 'label' => t('Nombre para lectores de pantalla (si se deja vacío, el del menú)'), 'max' => 80, 'default' => ''],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $menu = isset($props['menu']) ? $this->menus->find((int) $props['menu']) : null;
        // La versión del menú en el idioma de la página, si existe (ADR-0043, M8).
        if ($menu !== null) {
            $menu = $this->menus->versionIn($menu, $context->locale) ?? $menu;
        }
        if ($menu === null) {
            return $context->editor
                ? '<div class="k-image-empty">' . Escaper::html(isset($props['menu']) ? t('El menú ya no existe: elige otro en el inspector.') : t('Elige un menú en el inspector (se crean en Menús, en el panel).')) . '</div>'
                : '';
        }
        $pages = $this->pages(MenuTree::pageIds($menu['items']), $context->locale);
        $items = $this->resolve($menu['items'], $pages, $context);
        if ($items === []) {
            return $context->editor ? '<div class="k-image-empty">' . Escaper::html(t('El menú «{nombre}» no tiene elementos visibles: añádelos en Menús.', ['nombre' => $menu['name']])) . '</div>' : '';
        }
        $horizontal = $props['orientation'] !== 'vertical';
        $dropdown = $props['submenus'] !== 'open';
        $compact = $horizontal && $props['compact'] === true;
        $label = trim((string) $props['aria_label']) !== '' ? (string) $props['aria_label'] : $menu['name'];
        $classes = 'k-menu ' . ($horizontal ? 'k-menu-h' : 'k-menu-v') . ($dropdown ? ' k-menu-dropdown' : ' k-menu-open') . ($compact ? ' k-menu-compactable' : '');
        $list = $this->list($items, $dropdown, 1);
        $html = '<nav class="' . $classes . '" aria-label="' . Escaper::attr($label) . '">' . $list;
        if ($compact) {
            // Segunda copia para pantallas estrechas: solo una de las dos está visible (display:none
            // la saca también del árbol de accesibilidad), así que no se anuncia dos veces.
            $html .= '<details class="k-menu-compact"><summary class="k-menu-toggle"><span class="k-menu-icon" aria-hidden="true"></span>' . Escaper::html(t('Menú')) . '</summary>' . $list . '</details>';
        }
        return $html . '</nav>';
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
        return ['js' => ['assets/js/site/menu.js']];
    }

    /**
     * Elementos listos para pintar: href calculado, visibilidad y página actual.
     *
     * @param list<array<string, mixed>> $items
     * @param array<int, array{id: int, path: string, published: bool}> $pages destino de cada página enlazada
     * @return list<array{label: string, href: ?string, new_tab: bool, current: bool, branch: bool, draft: bool, children: list<array<string, mixed>>}>
     */
    private function resolve(array $items, array $pages, RenderContext $context): array
    {
        $out = [];
        foreach ($items as $item) {
            $children = $this->resolve($item['children'] ?? [], $pages, $context);
            $href = null;
            $current = $draft = false;
            if ($item['type'] === 'page') {
                $page = $pages[(int) $item['page_id']] ?? null;
                if ($page === null || (!$page['published'] && !$context->editor)) {
                    continue; // página borrada o sin publicar: no se muestra (ni sus hijos)
                }
                $draft = !$page['published'];
                $href = $context->url($page['path']);
                $current = $context->pageId !== null && ($page['id'] === $context->pageId || (int) $item['page_id'] === $context->pageId);
            } elseif ($item['type'] === 'link') {
                $url = (string) $item['url'];
                $href = $context->url($url);
                $current = $context->path !== '' && str_starts_with($url, '/') && rtrim($url, '/') === rtrim($context->path, '/');
            } elseif ($children === []) {
                continue; // encabezado sin nada debajo
            }
            $branch = $current || array_filter($children, static fn (array $c): bool => $c['current'] || $c['branch']) !== [];
            $out[] = ['label' => (string) $item['label'], 'href' => $href, 'new_tab' => ($item['new_tab'] ?? false) === true,
                'current' => $current, 'branch' => $branch && !$current, 'draft' => $draft, 'children' => $children];
        }
        return $out;
    }

    /** @param list<array<string, mixed>> $items */
    private function list(array $items, bool $dropdown, int $depth): string
    {
        $html = '<ul class="' . ($depth === 1 ? 'k-menu-list' : 'k-menu-sublist') . '">';
        foreach ($items as $item) {
            $classes = 'k-menu-item' . ($item['children'] !== [] ? ' has-children' : '') . ($item['current'] ? ' is-current' : '')
                . ($item['branch'] ? ' is-current-branch' : '') . ($item['draft'] ? ' k-menu-draft' : '');
            $label = Escaper::html($item['label']);
            $link = $item['href'] === null
                ? '<span class="k-menu-heading">' . $label . '</span>'
                : '<a class="k-menu-link" href="' . Escaper::attr(Escaper::safeUrl($item['href'])) . '"'
                    . ($item['current'] ? ' aria-current="page"' : '')
                    . ($item['new_tab'] ? ' target="_blank" rel="noopener"' : '')
                    . ($item['draft'] ? ' title="' . Escaper::attr(t('Borrador: no se verá hasta publicarla')) . '"' : '') . '>' . $label . '</a>';
            $html .= '<li class="' . $classes . '">';
            if ($item['children'] === []) {
                $html .= $link;
            } elseif (!$dropdown) {
                $html .= $link . $this->list($item['children'], false, $depth + 1);
            } elseif ($item['href'] === null) {
                // Encabezado: el propio texto abre el submenú.
                $html .= '<details class="k-menu-sub"' . ($item['branch'] ? ' data-k-branch' : '') . '><summary class="k-menu-subtoggle">' . $label . '</summary>'
                    . $this->list($item['children'], true, $depth + 1) . '</details>';
            } else {
                // Enlace con submenú: el enlace navega y un botón aparte abre el submenú.
                $html .= $link . '<details class="k-menu-sub"><summary class="k-menu-subtoggle k-menu-caret"><span class="k-sr">' . Escaper::html(t('Submenú de {nombre}', ['nombre' => $item['label']])) . '</span></summary>'
                    . $this->list($item['children'], true, $depth + 1) . '</details>';
            }
            $html .= '</li>';
        }
        return $html . '</ul>';
    }

    /**
     * Destino de cada página enlazada: ella misma o, si la página que se pinta es de otro idioma
     * y existe, su traducción publicada en ese idioma (M8).
     *
     * También lo usa el widget «Migas de pan» para seguir la jerarquía de un menú.
     *
     * @param list<int> $ids
     * @return array<int, array{id: int, path: string, published: bool}> id enlazado => destino
     */
    public function pages(array $ids, string $locale): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->select("SELECT id, slug, status, locale, translation_of FROM pages WHERE id IN ({$in})", $ids);
        $home = $this->settings->homePageId();
        $homeGroup = $home === null ? null : $this->groupOf($home);
        $groups = [];
        foreach ($rows as $row) {
            $groups[(int) $row['id']] = $row['translation_of'] === null ? (int) $row['id'] : (int) $row['translation_of'];
        }
        // Traducciones publicadas en el idioma de la página, por grupo.
        $translated = [];
        if ($this->languages !== null && $groups !== []) {
            $g = array_values(array_unique($groups));
            $gin = implode(',', array_fill(0, count($g), '?'));
            foreach ($this->db->select(
                "SELECT id, slug, status, locale, translation_of FROM pages WHERE locale = ? AND status = 'published' AND (id IN ({$gin}) OR translation_of IN ({$gin}))",
                [$locale, ...$g, ...$g]
            ) as $row) {
                $translated[$row['translation_of'] === null ? (int) $row['id'] : (int) $row['translation_of']] = $row;
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $target = (string) $row['locale'] !== $locale ? ($translated[$groups[$id]] ?? $row) : $row;
            $isHome = $homeGroup !== null && $groups[$id] === $homeGroup;
            $slug = $isHome ? null : (string) $target['slug'];
            $path = $this->languages !== null
                ? $this->languages->path((string) $target['locale'], $slug)
                : ($slug === null ? '/' : '/' . $slug);
            $out[$id] = ['id' => (int) $target['id'], 'path' => $path, 'published' => $target['status'] === 'published'];
        }
        return $out;
    }

    private function groupOf(int $id): ?int
    {
        $of = $this->db->selectOne('SELECT id, translation_of FROM pages WHERE id = ?', [$id]);
        return $of === null ? null : ($of['translation_of'] === null ? (int) $of['id'] : (int) $of['translation_of']);
    }

    public function translatable(): array
    {
        return ['aria_label' => 'text'];
    }
}
