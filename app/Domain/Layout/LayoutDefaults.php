<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Estructuras iniciales: plantillas de página nueva y cabecera/pie por defecto.
 * Todas pasan por el validador antes de guardarse.
 */
final class LayoutDefaults
{
    public const TEMPLATES = [
        'blank' => /* @t */ 'En blanco',
        'one_column' => /* @t */ 'Una columna',
        'full_width' => /* @t */ 'Una columna a ancho completo (100 %)',
        'sidebar_left' => /* @t */ 'Con barra lateral izquierda',
        'sidebar_right' => /* @t */ 'Con barra lateral derecha',
        'sidebar_both' => /* @t */ 'Con dos barras laterales (izquierda y derecha)',
        // Con contenido de ejemplo (V4-b2): LayoutTemplates::PAGES.
        'landing' => /* @t */ 'Página de inicio (portada, ventajas y llamada a la acción)',
        'services' => /* @t */ 'Servicios (tres servicios y llamada a la acción)',
        'about' => /* @t */ 'Sobre nosotros (historia y valores)',
        'contact' => /* @t */ 'Contacto (datos de contacto y horario)',
    ];

    /** Lados con barra lateral de cada plantilla. */
    private const SIDEBARS = ['sidebar_left' => ['left'], 'sidebar_right' => ['right'], 'sidebar_both' => ['left', 'right']];

    /** @return array<string, mixed> */
    public static function page(string $template, string $title): array
    {
        $center = [];
        if (isset(LayoutTemplates::PAGES[$template])) {
            $center = LayoutTemplates::pageSpaces($template, $title);
        } elseif ($template !== 'blank') {
            $center[] = self::space([
                self::widget('heading', ['text' => mb_substr($title, 0, 200), 'level' => 1]),
                self::widget('text', ['html' => '<p>' . htmlspecialchars(t('Escribe aquí el contenido de la página.'), ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</p>']),
            ], ['display' => 'flex', 'direction' => 'column', 'gap' => ['value' => 1, 'unit' => 'rem']]);
        }
        $sidebars = [];
        foreach (self::SIDEBARS[$template] ?? [] as $side) {
            $sidebars[] = [
                'id' => LayoutValidator::newId('b'), 'side' => $side, 'width' => ['value' => 280, 'unit' => 'px'],
                'sticky' => false, 'mobile' => $side === 'left' ? 'before' : 'after',
                'spaces' => [self::space([self::widget('text', ['html' => '<h3>' . htmlspecialchars(t('Barra lateral'), ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</h3><p>' . htmlspecialchars(t('Contenido complementario.'), ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</p>'])])],
            ];
        }
        $settings = LayoutValidator::defaultSettings();
        if ($template === 'full_width') {
            $settings['max_width'] = ['value' => 100, 'unit' => '%'];
        }
        return [
            'version' => LayoutValidator::VERSION,
            'settings' => $settings,
            'regions' => [
                'header' => ['part' => 'default'],
                'center_body' => ['spaces' => $center],
                'sidebars' => $sidebars,
                'footer' => ['part' => 'default'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function header(string $siteName, ?int $menuId = null): array
    {
        $widgets = [self::widget('heading', ['text' => mb_substr($siteName, 0, 200), 'level' => 2])];
        if ($menuId !== null) {
            // Instalaciones nuevas (L4b, N9): el menú «Principal» junto al nombre del sitio.
            $widgets[] = self::widget('menu', ['menu' => $menuId]);
        }
        return ['version' => LayoutValidator::VERSION, 'style' => ['padding' => [16, 24, 16, 24]], 'spaces' => [
            self::space($widgets, ['display' => 'flex', 'align' => 'center', 'justify' => 'between']),
        ]];
    }

    /** @return array<string, mixed> */
    public static function footer(string $siteName): array
    {
        return ['version' => LayoutValidator::VERSION, 'style' => ['padding' => [24, 24, 24, 24], 'text_align' => 'center'], 'spaces' => [
            self::space([self::widget('text', ['html' => '<p>© ' . date('Y') . ' ' . htmlspecialchars($siteName, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</p>'])]),
        ]];
    }

    /** @return array<string, mixed> */
    public static function emptyPart(): array
    {
        return ['version' => LayoutValidator::VERSION, 'spaces' => []];
    }

    /** Id fijo del sidebar sintético con el que se previsualiza una parte de tipo sidebar. */
    public const PREVIEW_SIDEBAR_ID = 'b_partedit';

    /**
     * Página sintética para previsualizar una parte en el editor visual (E4): la parte va como
     * contenido propio de su región, el centro queda vacío (el lienzo lo rotula como «contenido
     * de cada página») y el resto de regiones compartidas se ocultan. Solo toma "style" y
     * "spaces" de la parte; el renderizador la valida igualmente en modo tolerante.
     *
     * @param array<mixed> $part
     * @return array<string, mixed>
     */
    public static function partPreview(array $part, string $region): array
    {
        $content = array_intersect_key($part, ['style' => 1, 'spaces' => 1]) + ['spaces' => []];
        $regions = [
            'header' => ['enabled' => false],
            'center_body' => ['spaces' => []],
            'sidebars' => [],
            'footer' => ['enabled' => false],
        ];
        if ($region === 'sidebar') {
            $regions['sidebars'][] = ['id' => self::PREVIEW_SIDEBAR_ID, 'side' => 'left', 'width' => ['value' => 300, 'unit' => 'px'],
                'sticky' => false, 'mobile' => 'after'] + $content;
        } elseif ($region === 'header' || $region === 'footer' || $region === 'center_body') {
            // center_body: el cuerpo de una entrada o noticia (v5, editor en «modo artículo»).
            $regions[$region] = $content;
        } else {
            throw new \InvalidArgumentException('Región no válida.');
        }
        return ['version' => LayoutValidator::VERSION, 'settings' => LayoutValidator::defaultSettings(), 'regions' => $regions];
    }

    /**
     * @param list<array<string, mixed>> $children
     * @param array<string, mixed> $layout
     * @return array<string, mixed>
     */
    public static function space(array $children, array $layout = []): array
    {
        $space = ['id' => LayoutValidator::newId('s'), 'type' => 'space'];
        if ($layout !== []) {
            $space['layout'] = $layout;
        }
        return $space + ['children' => $children];
    }

    /**
     * @param array<string, mixed> $props
     * @return array<string, mixed>
     */
    public static function widget(string $name, array $props): array
    {
        return ['id' => LayoutValidator::newId('w'), 'type' => 'widget', 'widget' => $name, 'props' => $props];
    }
}
