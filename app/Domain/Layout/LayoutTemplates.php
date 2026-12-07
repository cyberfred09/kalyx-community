<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Plantillas con contenido de ejemplo (v4, V4-b2): páginas completas (inicio, servicios, sobre
 * nosotros, contacto) y variantes de cabecera y pie para crear una parte. Solo usan widgets del
 * núcleo y estilos sin colores fijos: los colores, esquinas y fuentes los pone el tema activo.
 * Todo pasa por el validador antes de guardarse, como LayoutDefaults.
 */
final class LayoutTemplates
{
    /** Páginas con contenido (se añaden a las de LayoutDefaults::TEMPLATES). */
    public const PAGES = [
        'landing' => /* @t */ 'Página de inicio (portada, ventajas y llamada a la acción)',
        'services' => /* @t */ 'Servicios (tres servicios y llamada a la acción)',
        'about' => /* @t */ 'Sobre nosotros (historia y valores)',
        'contact' => /* @t */ 'Contacto (datos de contacto y horario)',
    ];

    public const HEADERS = [
        'classic' => /* @t */ 'Nombre a la izquierda y menú a la derecha',
        'centered' => /* @t */ 'Nombre centrado y menú debajo',
        'cta' => /* @t */ 'Con botón de acción y selector claro/oscuro',
        'topbar' => /* @t */ 'Con franja superior de contacto',
        'empty' => /* @t */ 'Vacía',
    ];

    public const FOOTERS = [
        'columns' => /* @t */ 'Tres columnas: el sitio, enlaces y contacto',
        'centered' => /* @t */ 'Menú centrado y copyright',
        'simple' => /* @t */ 'Solo el copyright',
        'empty' => /* @t */ 'Vacío',
    ];

    /** @return array<string, string> variantes de una región (vacío para sidebar) */
    public static function variants(string $region): array
    {
        return match ($region) {
            'header' => self::HEADERS,
            'footer' => self::FOOTERS,
            default => [],
        };
    }

    /**
     * Centro de una página con contenido de ejemplo.
     *
     * @return list<array<string, mixed>>
     */
    public static function pageSpaces(string $template, string $title): array
    {
        $h = static fn (string $text, int $level): array => LayoutDefaults::widget('heading', ['text' => mb_substr($text, 0, 200), 'level' => $level]);
        $p = static fn (string ...$lines): array => LayoutDefaults::widget('text', ['html' => implode('', array_map(
            static fn (string $l): string => '<p>' . self::esc($l) . '</p>', $lines))]);
        $btn = static fn (string $label, string $url, string $variant = 'primary'): array => LayoutDefaults::widget('button', ['label' => $label, 'url' => $url, 'variant' => $variant]);
        $column = static fn (array ...$children): array => LayoutDefaults::space($children, ['display' => 'flex', 'direction' => 'column', 'gap' => ['value' => .75, 'unit' => 'rem']]);
        $grid = static function (int $cols, array $children): array {
            $space = LayoutDefaults::space($children, ['display' => 'grid', 'columns' => $cols, 'gap' => ['value' => 2, 'unit' => 'rem']]);
            // En móvil, una columna.
            return $space + ['responsive' => ['sm' => ['layout' => ['display' => 'grid', 'columns' => 1]]]];
        };
        $section = static fn (array $space, int $top = 40, int $bottom = 40): array => $space + ['style' => ['padding' => [$top, 0, $bottom, 0]]];
        $cta = static fn (string $heading, string $text, string $label, string $url): array => $section(LayoutDefaults::space(
            [$h($heading, 2), $p($text), $btn($label, $url)],
            ['display' => 'flex', 'direction' => 'column', 'align' => 'center', 'gap' => ['value' => 1, 'unit' => 'rem']],
        ) + ['style' => ['text_align' => 'center']], 48, 56);

        return match ($template) {
            'landing' => [
                LayoutDefaults::space([LayoutDefaults::widget('banner', ['slides' => [[
                    'heading' => mb_substr($title, 0, 120),
                    'text' => t('Una frase que explique a quién ayudas y por qué elegirte. Cámbiala por la tuya.'),
                    'button_label' => t('Empieza ahora'), 'button_url' => '/contacto',
                ]], 'autoplay' => false, 'height' => 460, 'overlay' => 20])]),
                $section($grid(3, [
                    $column($h(t('Rápido'), 3), $p(t('Cuenta en una o dos frases la primera ventaja de trabajar contigo.'))),
                    $column($h(t('Cercano'), 3), $p(t('La segunda ventaja: lo que te diferencia de los demás.'))),
                    $column($h(t('Fiable'), 3), $p(t('La tercera: una garantía, tu experiencia o lo que dicen tus clientes.'))),
                ]), 56, 24),
                $cta(t('¿Hablamos?'), t('Cuéntanos qué necesitas y te respondemos en menos de 24 horas.'), t('Contactar'), '/contacto'),
            ],
            'services' => [
                $section($column($h($title, 1), $p(t('Una introducción breve: qué haces, para quién y cómo trabajas.'))), 40, 8),
                $section($grid(3, [
                    $column($h(t('Primer servicio'), 3), $p(t('Qué incluye, para quién es y qué resultado obtiene el cliente.')), $btn(t('Saber más'), '/contacto', 'link')),
                    $column($h(t('Segundo servicio'), 3), $p(t('Qué incluye, para quién es y qué resultado obtiene el cliente.')), $btn(t('Saber más'), '/contacto', 'link')),
                    $column($h(t('Tercer servicio'), 3), $p(t('Qué incluye, para quién es y qué resultado obtiene el cliente.')), $btn(t('Saber más'), '/contacto', 'link')),
                ])),
                $cta(t('¿No sabes cuál elegir?'), t('Te ayudamos a encontrar el servicio que encaja contigo.'), t('Pide presupuesto'), '/contacto'),
            ],
            'about' => [
                $section($column($h($title, 1), $p(t('Quiénes sois en una frase: el resumen que le contarías a alguien en un ascensor.'))), 40, 8),
                $section($grid(2, [
                    $column($h(t('Nuestra historia'), 2), $p(t('Cómo empezó todo, qué problema queríais resolver y cómo habéis llegado hasta aquí.'),
                        t('Añade algún dato concreto: años de experiencia, clientes o proyectos.'))),
                    $column($h(t('Cómo trabajamos'), 2), $p(t('Explica tu forma de trabajar paso a paso: lo que el cliente puede esperar de vosotros.'))),
                ])),
                $section($grid(3, [
                    $column($h(t('Compromiso'), 3), $p(t('Un valor que os define y cómo se nota en el día a día.'))),
                    $column($h(t('Transparencia'), 3), $p(t('Otro valor: precios claros, plazos realistas…'))),
                    $column($h(t('Calidad'), 3), $p(t('El tercero: el cuidado por los detalles.'))),
                ]), 16, 48),
            ],
            'contact' => [
                $section($column($h($title, 1), $p(t('Escríbenos o llámanos: te respondemos lo antes posible.'))), 40, 8),
                $section($grid(2, [
                    $column($h(t('Datos de contacto'), 2), LayoutDefaults::widget('contact_info', ['show_name' => true, 'layout' => 'stacked', 'labels' => 'words'])),
                    $column($h(t('Horario'), 2), $p(t('De lunes a viernes, de 9:00 a 18:00.'), t('Sábados, domingos y festivos, cerrado.'))),
                ]), 16, 56),
            ],
            default => [],
        };
    }

    /**
     * Estructura de una parte nueva según su variante (las desconocidas, vacías).
     *
     * @return array<string, mixed>
     */
    public static function part(string $region, string $variant, string $siteName, ?int $menuId): array
    {
        $name = LayoutDefaults::widget('heading', ['text' => mb_substr($siteName, 0, 200), 'level' => 2]);
        $menu = static fn (array $props = []): array => $menuId === null ? [] : [LayoutDefaults::widget('menu', ['menu' => $menuId] + $props)];
        $row = static fn (array $children, string $justify = 'between'): array => LayoutDefaults::space($children,
            ['display' => 'flex', 'align' => 'center', 'justify' => $justify, 'wrap' => true, 'gap' => ['value' => 1, 'unit' => 'rem']]);
        $part = static fn (array $spaces, array $style): array => ['version' => LayoutValidator::VERSION, 'style' => $style, 'spaces' => $spaces];
        $copyright = LayoutDefaults::widget('text', ['html' => '<p>© ' . date('Y') . ' ' . self::esc($siteName) . '</p>']);

        if ($region === 'header') {
            return match ($variant) {
                'classic' => LayoutDefaults::header($siteName, $menuId),
                'centered' => $part([LayoutDefaults::space([$name, ...$menu()],
                    ['display' => 'flex', 'direction' => 'column', 'align' => 'center', 'gap' => ['value' => .5, 'unit' => 'rem']])], ['padding' => [20, 24, 12, 24]]),
                'cta' => $part([$row([$name, ...$menu(), $row([
                    LayoutDefaults::widget('color_scheme', ['display' => 'icon']),
                    LayoutDefaults::widget('button', ['label' => t('Contactar'), 'url' => '/contacto', 'variant' => 'primary']),
                ], 'end')])], ['padding' => [14, 24, 14, 24]]),
                'topbar' => $part([
                    $row([LayoutDefaults::widget('contact_info', ['layout' => 'inline', 'labels' => 'icons']),
                        LayoutDefaults::widget('language_switcher', ['display' => 'inline', 'show' => 'code'])]) + ['style' => ['padding' => [6, 24, 6, 24], 'font_size' => ['value' => .85, 'unit' => 'rem']]],
                    $row([$name, ...$menu()]) + ['style' => ['padding' => [14, 24, 14, 24]]],
                ], []),
                default => LayoutDefaults::emptyPart(),
            };
        }
        if ($region === 'footer') {
            return match ($variant) {
                'simple' => LayoutDefaults::footer($siteName),
                'centered' => $part([LayoutDefaults::space([...$menu(['submenus' => 'open', 'compact' => false]), $copyright],
                    ['display' => 'flex', 'direction' => 'column', 'align' => 'center', 'gap' => ['value' => .75, 'unit' => 'rem']])], ['padding' => [32, 24, 32, 24], 'text_align' => 'center']),
                'columns' => $part([
                    LayoutDefaults::space([
                        LayoutDefaults::space([LayoutDefaults::widget('heading', ['text' => mb_substr($siteName, 0, 200), 'level' => 3]),
                            LayoutDefaults::widget('text', ['html' => '<p>' . self::esc(t('Una frase sobre lo que hacéis y para quién.')) . '</p>'])]),
                        LayoutDefaults::space([LayoutDefaults::widget('heading', ['text' => t('Enlaces'), 'level' => 3]), ...$menu(['orientation' => 'vertical', 'submenus' => 'open', 'compact' => false])]),
                        LayoutDefaults::space([LayoutDefaults::widget('heading', ['text' => t('Contacto'), 'level' => 3]), LayoutDefaults::widget('contact_info', ['layout' => 'stacked', 'labels' => 'icons'])]),
                    ], ['display' => 'grid', 'columns' => 3, 'gap' => ['value' => 2, 'unit' => 'rem']]) + ['responsive' => ['sm' => ['layout' => ['display' => 'grid', 'columns' => 1]]]],
                    LayoutDefaults::space([$copyright]) + ['style' => ['padding' => [24, 0, 0, 0], 'text_align' => 'center', 'font_size' => ['value' => .85, 'unit' => 'rem']]],
                ], ['padding' => [40, 24, 24, 24]]),
                default => LayoutDefaults::emptyPart(),
            };
        }
        return LayoutDefaults::emptyPart();
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
