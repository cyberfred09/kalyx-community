<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Banner con diapositivas (L3b, ampliado en V4-c3b): imagen o vídeo de fondo, título, texto y
 * botón, con transición de fundido o deslizamiento. Sin JavaScript se ve la primera diapositiva
 * (fundido) o se desplazan con scroll-snap (deslizamiento); carousel.js añade avance, flechas y
 * puntos. V4-c3b: efecto del fondo (Ken Burns o parallax), degradado animado con los colores del
 * tema, entrada del texto (por líneas o máquina de escribir) y disposición dividida; banner.js
 * hace el parallax, la máquina de escribir y pausa los vídeos ocultos. Nada se mueve en el
 * editor ni con prefers-reduced-motion.
 */
final class BannerWidget implements WidgetInterface, TranslatableWidget
{
    public const JS = 'assets/js/site/banner.js';

    public function name(): string
    {
        return 'banner';
    }

    public function label(): string
    {
        return t('Banner');
    }

    public function schema(): array
    {
        return [
            'slides' => ['type' => 'list', 'label' => t('Diapositivas'), 'max' => 12, 'default' => [], 'item' => [
                'media' => ['type' => 'media', 'label' => t('Imagen de fondo'), 'kinds' => ['image', 'gif']],
                'video' => ['type' => 'media', 'label' => t('Vídeo de fondo (opcional; sin sonido y en bucle)'), 'kinds' => ['video']],
                'heading' => ['type' => 'string', 'label' => t('Título'), 'max' => 120, 'default' => ''],
                'text' => ['type' => 'string', 'label' => t('Texto'), 'max' => 300, 'multiline' => true, 'default' => ''],
                'button_label' => ['type' => 'string', 'label' => t('Botón: texto'), 'max' => 60, 'default' => ''],
                'button_url' => ['type' => 'url', 'label' => t('Botón: enlace')],
            ]],
            'layout' => ['type' => 'enum', 'label' => t('Disposición'), 'values' => ['overlay', 'split-left', 'split-right'], 'labels' => [
                'overlay' => t('Texto sobre la imagen'), 'split-left' => t('Dividido: imagen a la izquierda'), 'split-right' => t('Dividido: imagen a la derecha'),
            ], 'default' => 'overlay'],
            'transition' => ['type' => 'enum', 'label' => t('Transición'), 'values' => ['fade', 'slide'], 'default' => 'fade'],
            'effect' => ['type' => 'enum', 'label' => t('Efecto del fondo'), 'values' => ['none', 'kenburns', 'parallax'], 'labels' => [
                'none' => t('Ninguno'), 'kenburns' => t('Acercamiento lento (Ken Burns)'), 'parallax' => t('Parallax al desplazarse'),
            ], 'default' => 'none'],
            'gradient' => ['type' => 'bool', 'label' => t('Degradado animado con los colores del tema (diapositivas sin imagen)'), 'default' => false],
            'text_effect' => ['type' => 'enum', 'label' => t('Entrada del texto'), 'values' => ['none', 'lines', 'typewriter'], 'labels' => [
                'none' => t('Ninguna'), 'lines' => t('Por líneas'), 'typewriter' => t('Máquina de escribir (título)'),
            ], 'default' => 'none'],
            'autoplay' => ['type' => 'bool', 'label' => t('Avance automático'), 'default' => true],
            'interval' => ['type' => 'int', 'label' => t('Segundos por diapositiva'), 'min' => 2, 'max' => 20, 'default' => 6],
            'height' => ['type' => 'int', 'label' => t('Alto (px)'), 'min' => 160, 'max' => 900, 'default' => 420],
            'overlay' => ['type' => 'int', 'label' => t('Oscurecer la imagen (%)'), 'min' => 0, 'max' => 80, 'default' => 35],
            'align' => ['type' => 'enum', 'label' => t('Texto'), 'values' => ['left', 'center', 'right'], 'default' => 'center'],
            'text_color' => ['type' => 'color', 'label' => t('Color del texto'), 'default' => '#ffffff'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $layout = $props['layout'] ?? 'overlay';
        $slides = [];
        foreach ($props['slides'] as $i => $slide) {
            $media = isset($slide['media']) ? ($context->media[$slide['media']] ?? null) : null;
            $video = isset($slide['video']) ? ($context->media[$slide['video']] ?? null) : null;
            $bg = $video !== null ? self::video($video, $media, $i, $context) : '';
            if ($bg === '' && $media !== null) {
                $bg = MediaPicture::img($media, '', $context, $layout === 'overlay' ? '100vw' : '(max-width: 768px) 100vw, 50vw', $i > 0, 'k-banner-bg');
            }
            $content = '';
            if ($slide['heading'] !== '') {
                $content .= '<h2 class="k-banner-title">' . Escaper::html($slide['heading']) . '</h2>';
            }
            if ($slide['text'] !== '') {
                $content .= '<p class="k-banner-text">' . nl2br(Escaper::html($slide['text']), false) . '</p>';
            }
            if ($slide['button_label'] !== '' && isset($slide['button_url'])) {
                $content .= '<p><a class="k-button k-button-primary" href="' . Escaper::attr($context->url(Escaper::safeUrl((string) $slide['button_url']))) . '">'
                    . Escaper::html($slide['button_label']) . '</a></p>';
            }
            $classes = 'k-banner-slide' . ($i === 0 ? ' is-active' : '') . ($bg === '' ? ' is-plain' : '');
            $slides[] = '<li class="' . $classes . '" aria-roledescription="diapositiva" aria-label="' . ($i + 1) . ' de ' . count($props['slides']) . '">'
                . ($bg !== '' ? '<div class="k-banner-media">' . $bg . '</div>' : '') . '<div class="k-banner-content">' . $content . '</div></li>';
        }
        if ($slides === []) {
            return $context->editor ? '<div class="k-image-empty">Añade diapositivas al banner en el inspector.</div>' : '';
        }
        $classes = 'k-banner k-banner-t-' . $props['transition'] . ' k-banner-' . $props['align'];
        if ($layout !== 'overlay') {
            $classes .= ' k-banner-split k-banner-' . $layout;
        }
        if ($props['gradient'] ?? false) {
            $classes .= ' k-banner-gradient';
        }
        // Lo que se mueve, nunca en el lienzo del editor.
        if (!$context->editor) {
            if (($props['effect'] ?? 'none') !== 'none') {
                $classes .= ' k-banner-fx-' . $props['effect'];
            }
            if (($props['text_effect'] ?? 'none') !== 'none') {
                $classes .= ' k-banner-text-' . $props['text_effect'];
            }
        }
        $auto = $props['autoplay'] && !$context->editor && count($slides) > 1 ? ' data-autoplay="' . (int) $props['interval'] . '"' : '';
        return '<div class="' . $classes . '" data-k-carousel data-k-banner data-transition="' . $props['transition'] . '"' . $auto
            . ' role="region" aria-roledescription="' . Escaper::attr(t('carrusel')) . '" aria-label="Banner">'
            . '<ul class="k-carousel-track"' . ($props['transition'] === 'slide' ? ' tabindex="0"' : '') . '>' . implode('', $slides) . '</ul></div>';
    }

    /**
     * Vídeo de fondo: sin sonido, en bucle y decorativo; la imagen de la diapositiva hace de
     * portada. Solo el de la primera diapositiva se precarga; en el editor no arranca solo.
     *
     * @param array<string, mixed> $video
     * @param array<string, mixed>|null $poster
     */
    private static function video(array $video, ?array $poster, int $index, RenderContext $context): string
    {
        $source = null;
        foreach ($video['variants'] as $v) {
            if (in_array($v['type'] ?? '', ['mp4', 'webm'], true) && is_string($v['path'] ?? null)) {
                $source = $v;
            }
        }
        if ($video['kind'] !== 'video' || $source === null) {
            return '';
        }
        $posterUrl = $poster !== null ? MediaPicture::largestUrl($poster, $context) : '';
        return '<video class="k-banner-bg"' . ($context->editor ? '' : ' autoplay') . ' muted loop playsinline preload="' . ($index === 0 ? 'metadata' : 'none') . '"'
            . ($posterUrl !== '' ? ' poster="' . Escaper::attr($posterUrl) . '"' : '') . ' aria-hidden="true" tabindex="-1">'
            . '<source src="' . Escaper::attr($context->mediaUrl($source['path'])) . '" type="video/' . ($source['type'] === 'webm' ? 'webm' : 'mp4') . '"></video>';
    }

    public function declarations(array $props): array
    {
        return ['--k-banner-h' => $props['height'] . 'px', '--k-banner-overlay' => (string) ($props['overlay'] / 100), '--k-banner-color' => (string) $props['text_color']];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'layer'];
    }

    public function assets(): array
    {
        return ['js' => ['assets/js/site/carousel.js', self::JS]];
    }

    public function translatable(): array
    {
        return ['slides.*.heading' => 'text', 'slides.*.text' => 'text', 'slides.*.button_label' => 'text'];
    }
}
