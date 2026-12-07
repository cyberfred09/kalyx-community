<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Domain\Layout\Embed;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Mapa de OpenStreetMap con marcador (M10, ADR-0028): el incrustado oficial de OSM, sin
 * librerías ni claves. Las coordenadas se eligen en el inspector (o pegando un enlace de
 * OSM en el widget incrustado).
 */
final class MapWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'map';
    }

    public function label(): string
    {
        return t('Mapa');
    }

    public function schema(): array
    {
        return [
            'lat' => ['type' => 'number', 'label' => t('Latitud'), 'min' => -85, 'max' => 85, 'decimals' => 6, 'default' => 40.416775],
            'lon' => ['type' => 'number', 'label' => t('Longitud'), 'min' => -180, 'max' => 180, 'decimals' => 6, 'default' => -3.70379],
            'zoom' => ['type' => 'int', 'label' => t('Zoom (1 mundo – 19 calle)'), 'min' => 1, 'max' => 19, 'default' => 15],
            'marker' => ['type' => 'bool', 'label' => t('Mostrar marcador'), 'default' => true],
            'title' => ['type' => 'string', 'label' => t('Título (para lectores de pantalla)'), 'max' => 150, 'default' => t('Mapa')],
            'ratio' => ['type' => 'enum', 'label' => t('Proporción'), 'values' => ['16:9', '4:3', '1:1', '21:9'], 'default' => '16:9'],
            'consent' => ['type' => 'bool', 'label' => t('Cargar al pulsar (privacidad)'), 'default' => false],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $embed = Embed::osmEmbed((float) $props['lat'], (float) $props['lon'], (int) $props['zoom'], (bool) $props['marker']);
        return $embed === null ? '' : Embed::html($embed, (string) $props['title'], (bool) $props['consent'], (string) $props['ratio'], $context);
    }

    public function declarations(array $props): array
    {
        return [];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'color', 'layer'];
    }

    public function assets(): array
    {
        return ['js' => ['assets/js/site/embed.js']];
    }

    public function translatable(): array
    {
        return ['title' => 'text'];
    }
}
