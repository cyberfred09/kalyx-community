<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/** <img> responsive de un medio de la biblioteca (lo comparten imagen, galería y banner). */
final class MediaPicture
{
    /**
     * @param array<string, mixed> $media vista de MediaProvider::views()
     * @param string $sizes atributo sizes (cuánto ocupa en pantalla)
     */
    public static function img(array $media, string $alt, RenderContext $context, string $sizes, bool $lazy = true, string $class = ''): string
    {
        $gif = null;
        $webp = [];
        foreach ($media['variants'] as $v) {
            if (!is_string($v['path'] ?? null)) {
                continue;
            }
            if (($v['type'] ?? 'webp') === 'gif') {
                $gif = $v;
            } elseif (($v['type'] ?? 'webp') === 'webp') {
                $webp[] = $v;
            }
        }
        usort($webp, static fn (array $a, array $b): int => $a['w'] <=> $b['w']);
        $common = ($class !== '' ? ' class="' . Escaper::attr($class) . '"' : '') . ' alt="' . Escaper::attr($alt) . '" width="' . (int) $media['width']
            . '" height="' . (int) $media['height'] . '"' . ($lazy ? ' loading="lazy"' : '') . ' decoding="async"';
        if ($media['kind'] === 'gif' && $gif !== null) {
            return '<img src="' . Escaper::attr($context->mediaUrl($gif['path'])) . '"' . $common . '>';
        }
        if ($webp === []) {
            return '';
        }
        $fallback = $webp[0];
        foreach ($webp as $v) {
            if ($v['w'] <= 1024) {
                $fallback = $v;
            }
        }
        $srcset = implode(', ', array_map(static fn (array $v): string => $context->mediaUrl($v['path']) . ' ' . (int) $v['w'] . 'w', $webp));
        return '<img src="' . Escaper::attr($context->mediaUrl($fallback['path'])) . '" srcset="' . Escaper::attr($srcset)
            . '" sizes="' . Escaper::attr($sizes) . '"' . $common . '>';
    }

    /**
     * URL de la variante más grande (la del visor a pantalla completa), o '' si no hay ninguna.
     *
     * @param array<string, mixed> $media
     */
    public static function largestUrl(array $media, RenderContext $context): string
    {
        $best = null;
        foreach ($media['variants'] as $v) {
            if (!is_string($v['path'] ?? null) || !in_array($v['type'] ?? 'webp', $media['kind'] === 'gif' ? ['gif'] : ['webp'], true)) {
                continue;
            }
            if ($best === null || (int) ($v['w'] ?? 0) > (int) ($best['w'] ?? 0)) {
                $best = $v;
            }
        }
        return $best === null ? '' : $context->mediaUrl($best['path']);
    }
}
