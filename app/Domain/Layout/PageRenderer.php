<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;

defined('KALYX_ENTRY') || exit;

/**
 * Convierte un AST de página en HTML + CSS (docs/diseno/layout-engine.md §4).
 *
 * - Vuelve a validar todo en modo tolerante: lo que el validador no admite no se emite.
 * - Ningún atributo style="" (la CSP lo bloquearía): cada nodo lleva la clase k-{id} y
 *   sus reglas van al CssCollector, que acaba en un único <style nonce>.
 * - Cada documento (la página y cada parte) tiene su ámbito CSS (.k-doc-page,
 *   .k-doc-part-N), así que dos documentos con el mismo id de nodo no se pisan.
 */
final class PageRenderer
{
    /** Script de las animaciones al aparecer (V4-c1); page.php pone antes en <head> la clase que las activa. */
    public const MOTION_JS = 'assets/js/site/motion.js';

    private CssCollector $css;
    /** @var array<string, true> */
    private array $assetsCss = [];
    /** @var array<string, true> */
    private array $assetsJs = [];
    /** @var list<array{path: string, message: string}> */
    private array $warnings = [];
    /** @var array<string, true> fuentes usadas (claves de Fonts) */
    private array $fonts = [];
    private RenderContext $context;
    /** Se ha evaluado alguna regla de acceso (C12): el HTML depende de quién lo pide. */
    private bool $personal = false;

    public function __construct(
        private readonly LayoutValidator $validator,
        private readonly WidgetRegistry $widgets,
        private readonly PartProvider $parts,
        private readonly ?MediaProvider $media = null,
    ) {
        $this->css = new CssCollector();
        $this->context = new RenderContext();
    }

    /** @param array<mixed> $structure AST de la página (se valida aquí en modo tolerante) */
    public function render(array $structure, RenderContext $context): RenderedPage
    {
        $this->css = new CssCollector();
        $this->assetsCss = $this->assetsJs = [];
        $this->warnings = [];
        $this->fonts = [];
        $this->personal = false;
        $this->context = $context->withFrames(new FrameSources());

        $result = $this->validator->pageLenient($structure);
        $this->warn($result['errors'], 'página');
        $page = $result['structure'];
        $this->loadMedia($page);
        $regions = $page['regions'];

        // Página entera reservada (C12): sin acceso, el centro es el aviso y no se pintan los
        // sidebars propios de la página (los de una parte reutilizable son del sitio, no de ella).
        $reserved = isset($page['settings']['access']);
        $lockedHtml = null;
        if ($reserved && ($access = $this->context->access) !== null) {
            $this->personal = true;
            if (!$access->allows($page['settings']['access'])) {
                $lockedHtml = $access->teaser($page['settings']['access'], $this->context);
                $regions['sidebars'] = array_values(array_filter($regions['sidebars'], static fn (array $s): bool => isset($s['part'])));
            }
        }

        $this->pageGrid($page['settings'], $regions['sidebars']);

        $html = '<div class="k-page">';
        $html .= $this->shared('header', $regions['header']);
        foreach ($regions['sidebars'] as $sidebar) {
            if ($sidebar['side'] === 'left') {
                $html .= $this->sidebar($sidebar);
            }
        }
        $html .= '<main class="k-region k-center k-doc-page" id="contenido"' . $this->marks('center_body', 'region') . '>'
            . ($lockedHtml !== null ? '<div class="k-locked-page">' . $lockedHtml . '</div>' : $this->region($regions['center_body'], '.k-center', 'k-doc-page')) . '</main>';
        foreach ($regions['sidebars'] as $sidebar) {
            if ($sidebar['side'] === 'right') {
                $html .= $this->sidebar($sidebar);
            }
        }
        $html .= $this->shared('footer', $regions['footer']);
        $html .= '</div>';
        $this->typography();

        return new RenderedPage(
            $html,
            $this->css->toCss(),
            ['css' => array_keys($this->assetsCss), 'js' => array_keys($this->assetsJs)],
            $this->warnings,
            $this->context->frames->all(),
            $this->personal,
            $reserved,
        );
    }

    // ------------------------------------------------------------ Rejilla de la página

    /**
     * @param array<string, mixed> $settings
     * @param list<array<string, mixed>> $sidebars
     */
    private function pageGrid(array $settings, array $sidebars): void
    {
        $left = array_values(array_filter($sidebars, static fn (array $s): bool => $s['side'] === 'left'));
        $right = array_values(array_filter($sidebars, static fn (array $s): bool => $s['side'] === 'right'));
        $columns = [];
        foreach ($left as $s) {
            $columns[] = Style::cssLength($s['width']);
        }
        $columns[] = 'minmax(0, 1fr)';
        foreach ($right as $s) {
            $columns[] = Style::cssLength($s['width']);
        }

        $page = ['grid-template-columns' => implode(' ', $columns), 'max-width' => Style::cssLength($settings['max_width'])];
        if (isset($settings['background'])) {
            $page['background-color'] = $settings['background'];
        }
        $this->css->add('base', '.k-page', $page);

        $centerColumn = count($left) + 1;
        $this->css->add('base', '.k-page > .k-center', ['grid-column' => (string) $centerColumn, 'grid-row' => '2']);
        foreach ([...$left, ...$right] as $i => $s) {
            $column = $s['side'] === 'left' ? $i + 1 : $centerColumn + 1 + ($i - count($left));
            $declarations = ['grid-column' => (string) $column, 'grid-row' => '2'];
            if ($s['sticky']) {
                $declarations += ['position' => 'sticky', 'top' => '0', 'align-self' => 'start'];
            }
            $this->css->add('base', '.k-page > .k-' . $s['id'], $declarations);
        }

        // Por debajo del punto de corte: una columna. Orden: header, before, centro, after, footer.
        $stack = $settings['stack_below'];
        $this->css->add($stack, '.k-page', ['grid-template-columns' => 'minmax(0, 1fr)', 'grid-template-rows' => 'none']);
        $this->css->add($stack, '.k-page > .k-region', ['grid-column' => '1', 'grid-row' => 'auto']);
        $this->css->add($stack, '.k-page > .k-center', ['order' => '2']);
        // El pie, siempre el último: sin order (0) quedaría pegado a la cabecera, antes del contenido.
        $this->css->add($stack, '.k-page > .k-footer', ['order' => '4']);
        foreach ($sidebars as $s) {
            $this->css->add($stack, '.k-page > .k-' . $s['id'], match ($s['mobile']) {
                'before' => ['order' => '1', 'position' => 'static'],
                'after' => ['order' => '3', 'position' => 'static'],
                'hidden' => ['display' => 'none'],
            });
        }
    }

    /**
     * Tipografía del sitio (texto y títulos) y @font-face de las fuentes alojadas que se
     * usan en la página: no se descarga ninguna fuente que no aparezca.
     */
    private function typography(): void
    {
        $body = $this->context->typography['body'] ?? null;
        $headings = $this->context->typography['headings'] ?? null;
        $page = [];
        if (Fonts::exists($body)) {
            $page['font-family'] = Fonts::stack($body);
            $this->fonts[$body] = true;
        }
        if (Fonts::exists($headings)) {
            $page['--k-font-head'] = Fonts::stack($headings);
            $this->fonts[$headings] = true;
        }
        $this->css->add('base', '.k-page', $page);

        foreach (array_keys($this->fonts) as $key) {
            foreach (Fonts::faces($key) as $face) {
                $this->css->fontFace(Fonts::family($key), $this->context->basePath . Fonts::DIR . $face['file'], $face['weight'], $face['style']);
            }
        }
    }

    // ------------------------------------------------------------ Regiones

    /** @param array<string, mixed> $region */
    private function shared(string $name, array $region): string
    {
        $tag = $name === 'header' ? 'header' : 'footer';
        if (($region['enabled'] ?? true) === false) {
            return '';
        }
        if (isset($region['part'])) {
            $part = $this->part($name, $region['part']);
            if ($part === null) {
                return ''; // sin cabecera/pie por defecto todavía
            }
            [$id, $structure] = $part;
            $scope = 'k-doc-part-' . $id;
            return "<{$tag} class=\"k-region k-{$name} {$scope}\"" . $this->marks($name, 'region', $id) . '>'
                . $this->region($structure, ".k-{$name}", $scope) . "</{$tag}>";
        }
        return "<{$tag} class=\"k-region k-{$name} k-doc-page\"" . $this->marks($name, 'region') . '>'
            . $this->region($region, ".k-{$name}", 'k-doc-page') . "</{$tag}>";
    }

    /** @param array<string, mixed> $sidebar */
    private function sidebar(array $sidebar): string
    {
        $class = 'k-region k-sidebar k-sidebar-' . $sidebar['side'] . ' k-' . $sidebar['id'];
        if (isset($sidebar['part'])) {
            $part = $this->part('sidebar', $sidebar['part']);
            if ($part === null) {
                return '';
            }
            [$id, $structure] = $part;
            $scope = 'k-doc-part-' . $id;
            return "<aside class=\"{$class} {$scope}\"" . $this->marks($sidebar['id'], 'sidebar', $id) . '>'
                . $this->region($structure, '.k-page > .k-' . $sidebar['id'], $scope) . '</aside>';
        }
        return "<aside class=\"{$class} k-doc-page\"" . $this->marks($sidebar['id'], 'sidebar') . '>'
            . $this->region($sidebar, '.k-page > .k-' . $sidebar['id'], 'k-doc-page') . '</aside>';
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    private function part(string $region, int|string $id): ?array
    {
        // La por defecto del idioma de la página y, si no hay, la del principal (ADR-0043, M7).
        $found = $id === 'default' && $this->context->locale !== ''
            ? ($this->parts->find($region, 'default:' . $this->context->locale) ?? $this->parts->find($region, 'default'))
            : $this->parts->find($region, $id);
        if ($found === null) {
            if ($id !== 'default') {
                $this->warnings[] = ['path' => "{$region}.part", 'message' => t('La parte {id} ya no existe.', ['id' => $id])];
            }
            return null;
        }
        $result = $this->validator->partLenient($found['structure']);
        $this->warn($result['errors'], "parte {$found['id']}");
        $this->loadMedia($result['structure']);
        return [(int) $found['id'], $result['structure']];
    }

    /**
     * Medios de un documento (página o parte) en una sola consulta, añadidos al contexto
     * que reciben los widgets. Un id que ya no existe simplemente no aparece.
     *
     * @param array<string, mixed> $structure
     */
    private function loadMedia(array $structure): void
    {
        if ($this->media === null) {
            return;
        }
        $missing = array_values(array_diff(MediaRefs::collect($structure, $this->widgets), array_keys($this->context->media)));
        if ($missing !== []) {
            $this->context = $this->context->withMedia($this->context->media + $this->media->views($missing));
        }
    }

    /**
     * Contenido de una región: su estilo y sus Spaces.
     *
     * @param array<string, mixed> $region
     */
    private function region(array $region, string $selector, string $scope): string
    {
        if (isset($region['style'])) {
            $this->useFont($region['style']);
            $this->css->add('base', $selector, Style::styleDeclarations($region['style']));
        }
        $html = '';
        foreach ($region['spaces'] ?? [] as $space) {
            $html .= $this->node($space, $scope);
        }
        return $html;
    }

    // ------------------------------------------------------------ Nodos

    /** @param array<string, mixed> $node */
    private function node(array $node, string $scope): string
    {
        $selector = ".{$scope} .k-{$node['id']}";
        // Contenido reservado (C12): se decide aquí, en el servidor; lo que no se puede ver no se pinta.
        if (isset($node['access']) && ($access = $this->context->access) !== null) {
            $this->personal = true;
            if (!$access->allows($node['access'])) {
                $teaser = $node['access']['rule'] !== 'non_members' && ($node['access']['teaser'] ?? true)
                    ? $access->teaser($node['access'], $this->context) : '';
                if ($teaser === '') {
                    return '';
                }
                // Conserva su sitio en la rejilla (span), pero no su estilo, que es del contenido.
                $this->css->add('base', $selector, Style::spanDeclarations($node['span'] ?? []));
                return '<div class="k-locked k-' . $node['id'] . '">' . $teaser . '</div>';
            }
        }
        $this->nodeCss($node, $selector);
        $motion = $this->motion($node);

        if ($node['type'] === 'space') {
            $inner = '';
            foreach ($node['children'] as $child) {
                $inner .= $this->node($child, $scope);
            }
            $empty = $this->context->editor && $node['children'] === [] ? ' k-empty' : '';
            return '<div class="k-space k-' . $node['id'] . $empty . '"' . $this->marks($node['id'], 'space') . $this->accessMark($node) . $motion . '>' . $inner . '</div>';
        }

        $widget = $this->widgets->get($node['widget']);
        if ($widget === null) {
            return ''; // no puede ocurrir: el validador ya lo ha comprobado
        }
        $this->css->add('base', $selector, $widget->declarations($node['props']));
        $html = $widget->render($node['props'], $this->context);
        // Sus CSS/JS solo si ha pintado algo (p. ej. un menú vacío no carga menu.js, ADR-0029).
        if ($html !== '') {
            foreach ($widget->assets()['css'] ?? [] as $file) {
                $this->assetsCss[$file] = true;
            }
            foreach ($widget->assets()['js'] ?? [] as $file) {
                $this->assetsJs[$file] = true;
            }
        }
        return '<div class="k-w k-w-' . Escaper::attr($node['widget']) . ' k-' . $node['id'] . '"' . $this->marks($node['id'], 'widget') . $this->accessMark($node) . $motion . '>'
            . $html . '</div>';
    }

    /**
     * Animación al aparecer (V4-c1): el efecto (ya validado: una palabra de una lista) como
     * atributo para motion.js, y «escalonar» en los Spaces, que animan a sus hijos uno tras otro.
     * En el lienzo del editor no se anima (el contenido tiene que verse para editarlo).
     *
     * @param array<string, mixed> $node
     */
    private function motion(array $node): string
    {
        $effect = $node['style']['motion'] ?? null;
        if (!is_string($effect) || $this->context->editor) {
            return '';
        }
        $this->assetsJs[self::MOTION_JS] = true;
        $stagger = $node['type'] === 'space' && ($node['style']['motion_stagger'] ?? 0) > 0 && $node['children'] !== [];
        return ' data-k-motion="' . Escaper::attr($effect) . '"' . ($stagger ? ' data-k-stagger' : '');
    }

    /** En el lienzo del editor lo reservado se pinta, marcado para que se distinga (C12). */
    private function accessMark(array $node): string
    {
        return $this->context->editor && isset($node['access']) ? ' data-k-access="' . Escaper::attr($node['access']['rule']) . '"' : '';
    }

    /** @param array<string, mixed> $node */
    private function nodeCss(array $node, string $selector): void
    {
        $this->css->add('base', $selector, $this->presentation($node));
        foreach ($node['responsive'] ?? [] as $bp => $override) {
            $this->css->add($bp, $selector, $this->presentation($override));
        }
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, string>
     */
    private function presentation(array $node): array
    {
        $this->useFont($node['style'] ?? []);
        return Style::layoutDeclarations($node['layout'] ?? [])
            + Style::styleDeclarations($node['style'] ?? [])
            + Style::spanDeclarations($node['span'] ?? []);
    }

    /**
     * Atributos para el editor visual (solo en modo editor). $node es un id ya validado
     * o el nombre fijo de una región, así que no necesita escape adicional.
     */
    private function marks(string $node, string $type, ?int $lockedPart = null): string
    {
        if (!$this->context->editor) {
            return '';
        }
        return ' data-k-node="' . Escaper::attr($node) . '" data-k-type="' . $type . '"'
            . ($lockedPart !== null ? ' data-k-locked="' . $lockedPart . '"' : '');
    }

    /** @param array<string, mixed> $style estilo ya validado */
    private function useFont(array $style): void
    {
        if (Fonts::exists($style['font_family'] ?? null)) {
            $this->fonts[$style['font_family']] = true;
        }
    }

    /** @param list<array{path: string, message: string}> $errors */
    private function warn(array $errors, string $origin): void
    {
        foreach ($errors as $error) {
            $this->warnings[] = ['path' => "{$origin}: {$error['path']}", 'message' => $error['message']];
        }
    }
}
