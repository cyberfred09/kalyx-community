<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\Embed;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Vídeo subido (MP4/WebM de la biblioteca, ADR-0026) o incrustado de YouTube/Vimeo (ADR-0028).
 * La reproducción automática solo se permite silenciada (como exigen los navegadores).
 */
final class VideoWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'video';
    }

    public function label(): string
    {
        return t('Vídeo');
    }

    public function schema(): array
    {
        return [
            'media' => ['type' => 'media', 'label' => t('Vídeo subido'), 'kinds' => ['video']],
            'url' => ['type' => 'embed', 'label' => t('O enlace de YouTube / Vimeo'), 'providers' => ['youtube', 'vimeo']],
            'poster' => ['type' => 'media', 'label' => t('Imagen de portada (vídeo subido)'), 'kinds' => ['image']],
            'title' => ['type' => 'string', 'label' => t('Título (para lectores de pantalla)'), 'max' => 150, 'default' => ''],
            'controls' => ['type' => 'bool', 'label' => t('Mostrar controles'), 'default' => true],
            'autoplay' => ['type' => 'bool', 'label' => t('Reproducir solo (silenciado)'), 'default' => false],
            'loop' => ['type' => 'bool', 'label' => t('En bucle'), 'default' => false],
            'muted' => ['type' => 'bool', 'label' => t('Sin sonido'), 'default' => false],
            'consent' => ['type' => 'enum', 'label' => t('Enlaces: cargar al pulsar (privacidad)'), 'values' => ['auto', 'yes', 'no'], 'default' => 'auto'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $media = isset($props['media']) ? ($context->media[$props['media']] ?? null) : null;
        if ($media !== null && $media['kind'] === 'video') {
            $source = null;
            foreach ($media['variants'] as $v) {
                if (in_array($v['type'] ?? '', ['mp4', 'webm'], true)) {
                    $source = $v;
                }
            }
            if ($source === null) {
                return '';
            }
            $poster = isset($props['poster']) ? self::posterUrl($context->media[$props['poster']] ?? null, $context) : null;
            $muted = $props['muted'] || $props['autoplay'];
            $attrs = ($props['controls'] ? ' controls' : '') . ($props['autoplay'] && !$context->editor ? ' autoplay' : '')
                . ($props['loop'] ? ' loop' : '') . ($muted ? ' muted' : '') . ' playsinline preload="metadata"'
                . ' width="' . (int) $media['width'] . '" height="' . (int) $media['height'] . '"'
                . ($poster !== null ? ' poster="' . Escaper::attr($poster) . '"' : '')
                . ($props['title'] !== '' ? ' aria-label="' . Escaper::attr($props['title']) . '"' : '');
            return '<div class="k-video"><video' . $attrs . '><source src="' . Escaper::attr($context->mediaUrl($source['path']))
                . '" type="video/' . ($source['type'] === 'webm' ? 'webm' : 'mp4') . '"></video></div>';
        }
        if (isset($props['url']) && ($embed = Embed::parse((string) $props['url'])) !== null) {
            $consent = match ($props['consent']) {
                'yes' => true,
                'no' => false,
                default => Embed::PROVIDERS[$embed['provider']][4],
            };
            return Embed::html($embed, (string) $props['title'], $consent, '16:9', $context);
        }
        if (!$context->editor) {
            return '';
        }
        return '<div class="k-image-empty">' . Escaper::html(isset($props['media']) ? t('El vídeo ya no existe en la biblioteca: elige otro.') : t('Elige un vídeo de la biblioteca o pega un enlace de YouTube o Vimeo.')) . '</div>';
    }

    /** @param array<string, mixed>|null $media */
    private static function posterUrl(?array $media, RenderContext $context): ?string
    {
        if ($media === null) {
            return null;
        }
        $best = null;
        foreach ($media['variants'] as $v) {
            if (($v['type'] ?? 'webp') === 'webp' && ($best === null || ($v['w'] <= 1600 && $v['w'] > $best['w']))) {
                $best = $v;
            }
        }
        return $best ? $context->mediaUrl($best['path']) : null;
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
