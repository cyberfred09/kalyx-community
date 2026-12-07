<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Domain\Layout\Embed;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/** Contenido incrustado de la lista cerrada (YouTube, Vimeo, OpenStreetMap, Google Maps), ADR-0028. */
final class EmbedWidget implements WidgetInterface, TranslatableWidget
{
    public const RATIOS = ['16:9', '4:3', '1:1', '21:9', '9:16'];

    public function name(): string
    {
        return 'embed';
    }

    public function label(): string
    {
        return t('Incrustado (YouTube, mapas…)');
    }

    public function schema(): array
    {
        return [
            'url' => ['type' => 'embed', 'label' => t('Dirección (YouTube, Vimeo, OpenStreetMap o Google Maps)'), 'required' => true],
            'title' => ['type' => 'string', 'label' => t('Título (para lectores de pantalla)'), 'max' => 150, 'default' => ''],
            'ratio' => ['type' => 'enum', 'label' => t('Proporción'), 'values' => self::RATIOS, 'default' => '16:9'],
            'consent' => ['type' => 'enum', 'label' => t('Cargar al pulsar (privacidad)'), 'values' => ['auto', 'yes', 'no'], 'default' => 'auto'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $embed = Embed::parse((string) $props['url']);
        if ($embed === null) {
            return '';
        }
        $consent = match ($props['consent']) {
            'yes' => true,
            'no' => false,
            default => Embed::PROVIDERS[$embed['provider']][4],
        };
        return Embed::html($embed, (string) $props['title'], $consent, (string) $props['ratio'], $context);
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
