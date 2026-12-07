<?php
declare(strict_types=1);

namespace Kalyx\Domain\Post;

use Kalyx\Domain\Layout\LayoutDefaults;
use Kalyx\Domain\Layout\LayoutValidator;

defined('KALYX_ENTRY') || exit;

/**
 * Página completa de una entrada o noticia a partir de su cuerpo (v5, B4): la cabecera y el pie del
 * sitio, y en el centro el título seguido del cuerpo. La usan la vista previa del panel (V5-a) y la
 * página pública (V5-b), esta con huecos para las migas, los datos y las relacionadas.
 */
final class PostLayout
{
    /**
     * @param array<string, mixed> $post fila de PostRepository o PostQuery
     * @param array<string, mixed> $body cuerpo validado ({version, style?, spaces})
     * @param array<string, array<string, mixed>> $slots widgets de hueco (SiteView::slotWidget) de la
     *        página pública: 'before' (migas, antes del título), 'meta' (fecha, autor, portada…,
     *        tras el título) y 'after' (etiquetas y relacionadas, tras el cuerpo)
     * @return array<string, mixed>
     */
    public static function page(array $post, array $body, array $slots = []): array
    {
        $narrow = ['style' => ['max_width' => ['value' => 820, 'unit' => 'px']]];
        $head = LayoutDefaults::space([
            ...(isset($slots['before']) ? [$slots['before']] : []),
            LayoutDefaults::widget('heading', ['text' => mb_substr((string) $post['title'], 0, 200), 'level' => 1]),
            ...(isset($slots['meta']) ? [$slots['meta']] : []),
        ], $slots === [] ? [] : ['display' => 'flex', 'direction' => 'column', 'gap' => ['value' => 0.75, 'unit' => 'rem']]) + ($slots === [] ? [] : $narrow);
        $spaces = [$head, ...(is_array($body['spaces'] ?? null) ? $body['spaces'] : [])];
        if (isset($slots['after'])) {
            $spaces[] = LayoutDefaults::space([$slots['after']]) + $narrow;
        }
        $center = ['spaces' => $spaces];
        if (is_array($body['style'] ?? null) && $body['style'] !== []) {
            $center['style'] = $body['style'];
        } elseif ($slots !== []) {
            // Sin estilo propio, el mismo margen que las páginas del sistema (archivo, tienda…).
            $center['style'] = ['padding' => [32, 24, 48, 24]];
        }
        return [
            'version' => LayoutValidator::VERSION,
            'settings' => LayoutValidator::defaultSettings(),
            'regions' => [
                'header' => ['part' => 'default'],
                'center_body' => $center,
                'sidebars' => [],
                'footer' => ['part' => 'default'],
            ],
        ];
    }
}
