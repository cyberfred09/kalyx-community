<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\Icons;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Testimonios (V4-c2): cita, nombre, cargo, foto y valoración, en rejilla o en carrusel. El
 * carrusel reutiliza carousel.js (desplazamiento con scroll-snap, flechas y puntos); sin
 * JavaScript se desliza con el dedo o la barra y todos los testimonios están en el HTML.
 */
final class TestimonialsWidget implements WidgetInterface, TranslatableWidget
{
    public function name(): string
    {
        return 'testimonials';
    }

    public function label(): string
    {
        return t('Testimonios');
    }

    public function schema(): array
    {
        $example = t('Cuenta aquí lo que dice un cliente de tu trabajo, con sus palabras.');
        return [
            'items' => ['type' => 'list', 'label' => t('Testimonios'), 'max' => 12, 'default' => [
                ['quote' => $example, 'name' => t('Ana García'), 'role' => t('Clienta'), 'rating' => 5],
                ['quote' => $example, 'name' => t('Luis Martín'), 'role' => t('Cliente'), 'rating' => 5],
                ['quote' => $example, 'name' => t('Marta Ruiz'), 'role' => t('Clienta'), 'rating' => 5],
            ], 'item' => [
                'quote' => ['type' => 'string', 'label' => t('Testimonio'), 'max' => 600, 'multiline' => true, 'default' => ''],
                'name' => ['type' => 'string', 'label' => t('Nombre'), 'max' => 80, 'default' => ''],
                'role' => ['type' => 'string', 'label' => t('Cargo o empresa'), 'max' => 120, 'default' => ''],
                'media' => ['type' => 'media', 'label' => t('Foto'), 'kinds' => ['image']],
                'rating' => ['type' => 'int', 'label' => t('Estrellas (0 = sin valoración)'), 'min' => 0, 'max' => 5, 'default' => 5],
            ]],
            'display' => ['type' => 'enum', 'label' => t('Mostrar'), 'values' => ['grid', 'carousel'], 'labels' => ['grid' => t('Rejilla'), 'carousel' => t('Carrusel')], 'default' => 'grid'],
            'columns' => ['type' => 'int', 'label' => t('Columnas (escritorio)'), 'min' => 1, 'max' => 3, 'default' => 3],
            'autoplay' => ['type' => 'bool', 'label' => t('Carrusel: avance automático'), 'default' => false],
            'interval' => ['type' => 'int', 'label' => t('Carrusel: segundos por paso'), 'min' => 3, 'max' => 20, 'default' => 7],
            'style' => ['type' => 'enum', 'label' => t('Aspecto'), 'values' => ['card', 'plain'], 'labels' => ['card' => t('Tarjeta (fondo, borde y sombra del tema)'), 'plain' => t('Sin caja')], 'default' => 'card'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        if ($props['items'] === []) {
            return $context->editor ? '<div class="k-image-empty">' . Escaper::html(t('Añade testimonios en el panel de la derecha.')) . '</div>' : '';
        }
        $items = '';
        foreach ($props['items'] as $item) {
            $rating = (int) ($item['rating'] ?? 0);
            $stars = '';
            if ($rating > 0) {
                for ($i = 1; $i <= 5; $i++) {
                    $stars .= '<span class="k-star' . ($i <= $rating ? ' is-on' : '') . '">' . Icons::svg('star') . '</span>';
                }
                $stars = '<div class="k-stars" role="img" aria-label="' . Escaper::attr(t('{n} de 5 estrellas', ['n' => $rating])) . '">' . $stars . '</div>';
            }
            $media = isset($item['media']) ? ($context->media[$item['media']] ?? null) : null;
            $avatar = $media !== null ? MediaPicture::img($media, '', $context, '56px', true, 'k-quote-avatar') : '';
            $who = '';
            if (($item['name'] ?? '') !== '') {
                $who .= '<span class="k-quote-name">' . Escaper::html($item['name']) . '</span>';
            }
            if (($item['role'] ?? '') !== '') {
                $who .= '<span class="k-quote-role">' . Escaper::html($item['role']) . '</span>';
            }
            $caption = ($avatar . $who) !== '' ? '<figcaption class="k-quote-author">' . $avatar . '<span>' . $who . '</span></figcaption>' : '';
            $quote = ($item['quote'] ?? '') !== '' ? '<blockquote class="k-quote-text"><p>' . nl2br(Escaper::html($item['quote']), false) . '</p></blockquote>' : '';
            $items .= '<li class="k-quote-item"><figure class="k-quote">' . $stars . $quote . $caption . '</figure></li>';
        }
        $classes = 'k-quotes k-quotes-' . Escaper::attr($props['style']) . ' k-quotes-' . Escaper::attr($props['display']);
        if ($props['display'] !== 'carousel') {
            return '<div class="' . $classes . '"><ul class="k-quotes-list">' . $items . '</ul></div>';
        }
        $auto = $props['autoplay'] && !$context->editor && count($props['items']) > 1 ? ' data-autoplay="' . (int) $props['interval'] . '"' : '';
        return '<div class="' . $classes . ' k-carousel" data-k-carousel data-transition="slide"' . $auto
            . ' role="region" aria-roledescription="' . Escaper::attr(t('carrusel')) . '" aria-label="' . Escaper::attr(t('Testimonios')) . '">'
            . '<ul class="k-quotes-list k-carousel-track" tabindex="0">' . $items . '</ul></div>';
    }

    public function declarations(array $props): array
    {
        return ['--k-cols' => (string) (int) $props['columns']];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'color', 'typography', 'layer'];
    }

    public function assets(): array
    {
        return ['js' => ['assets/js/site/carousel.js']];
    }

    public function translatable(): array
    {
        return ['items.*.quote' => 'text', 'items.*.name' => 'text', 'items.*.role' => 'text'];
    }
}
