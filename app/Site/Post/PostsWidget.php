<?php
declare(strict_types=1);

namespace Kalyx\Site\Post;

use Kalyx\Core\Modules\ModuleRegistry;
use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Layout\Widget\WidgetInterface;
use Kalyx\Domain\Post\PostKind;
use Kalyx\Domain\Post\PostQuery;
use Kalyx\Domain\Post\PostTaxonomy;
use Kalyx\Domain\Page\Slug;

defined('KALYX_ENTRY') || exit;

/**
 * Widget «Entradas y noticias» (v5, V5-b, B4): las últimas publicaciones de uno o de los dos módulos,
 * con las fijadas en su posición; todas, solo destacadas, de una categoría o de una etiqueta. En lista,
 * rejilla, carrusel o «destacada grande + el resto», con «Ver todas» al archivo. Lo registra el módulo
 * Blog (o Noticias, si el blog está apagado); si su módulo no está activo, no muestra nada.
 */
final class PostsWidget implements WidgetInterface
{
    public function __construct(
        private readonly PostQuery $query,
        private readonly PostCards $cards,
        private readonly PostTaxonomy $taxonomy,
        private readonly ModuleRegistry $modules,
    ) {
    }

    public function name(): string
    {
        return 'posts';
    }

    public function label(): string
    {
        return t('Entradas y noticias');
    }

    public function schema(): array
    {
        return [
            'source' => ['type' => 'enum', 'label' => t('Qué publicaciones'), 'values' => ['post', 'news', 'both'],
                'labels' => ['post' => t('Entradas del blog'), 'news' => t('Noticias'), 'both' => t('Entradas y noticias mezcladas')], 'default' => 'post'],
            'filter' => ['type' => 'enum', 'label' => t('Cuáles'), 'values' => ['all', 'featured', 'category', 'tag'],
                'labels' => ['all' => t('Las últimas'), 'featured' => t('Solo las destacadas'), 'category' => t('De una categoría'), 'tag' => t('De una etiqueta')], 'default' => 'all'],
            'category' => ['type' => 'ref', 'label' => t('Categoría (si eliges «De una categoría»)'), 'source' => '/admin/posts/categories/options'],
            'tag' => ['type' => 'string', 'label' => t('Etiqueta (si eliges «De una etiqueta»)'), 'max' => 60, 'default' => ''],
            'limit' => ['type' => 'int', 'label' => t('Cuántas como máximo'), 'min' => 1, 'max' => 24, 'default' => 6],
            'layout' => ['type' => 'enum', 'label' => t('Diseño'), 'values' => PostCards::LAYOUTS,
                'labels' => ['list' => t('Lista'), 'grid' => t('Rejilla de tarjetas'), 'carousel' => t('Carrusel'), 'featured' => t('La primera grande y el resto en rejilla')], 'default' => 'grid'],
            'columns' => ['type' => 'int', 'label' => t('Columnas'), 'min' => 1, 'max' => 4, 'default' => 3],
            'show_cover' => ['type' => 'bool', 'label' => t('Mostrar la portada'), 'default' => true],
            'show_excerpt' => ['type' => 'bool', 'label' => t('Mostrar el resumen'), 'default' => true],
            'show_date' => ['type' => 'bool', 'label' => t('Mostrar la fecha'), 'default' => true],
            'show_author' => ['type' => 'bool', 'label' => t('Mostrar el autor'), 'default' => false],
            'show_category' => ['type' => 'bool', 'label' => t('Mostrar la categoría'), 'default' => true],
            'more' => ['type' => 'bool', 'label' => t('Enlace «Ver todas» al archivo'), 'default' => true],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $kinds = array_values(array_filter($props['source'] === 'both' ? [PostKind::POST, PostKind::NEWS] : [(string) $props['source']],
            fn (string $k): bool => $this->modules->isActive(PostKind::module($k))));
        if ($kinds === []) {
            return $this->empty($context, t('Activa el módulo de entradas o de noticias en Ajustes → Módulos.'));
        }
        $filter = [];
        if ($props['filter'] === 'featured') {
            $filter['featured'] = true;
        } elseif ($props['filter'] === 'category') {
            $cat = isset($props['category']) ? $this->taxonomy->category((int) $props['category']) : null;
            if ($cat === null || !in_array($cat['kind'], $kinds, true)) {
                return $this->empty($context, t('Elige una categoría en el inspector.'));
            }
            // La categoría es de un idioma: en las otras versiones de la página, la del mismo nombre de dirección.
            if ($cat['locale'] !== $context->locale) {
                $cat = $this->query->category($cat['kind'], $context->locale, $cat['slug']);
                if ($cat === null) {
                    return $this->empty($context, t('No hay publicaciones que mostrar aquí.'));
                }
            }
            $kinds = [$cat['kind']];
            $filter['category'] = $cat['id'];
        } elseif ($props['filter'] === 'tag') {
            $slug = Slug::fromTitle((string) $props['tag']);
            $tag = null;
            foreach ($kinds as $k) {
                if ($slug !== '' && ($tag = $this->query->tag($k, $context->locale, $slug)) !== null) {
                    $kinds = [$k];
                    break;
                }
            }
            if ($tag === null) {
                return $this->empty($context, (string) $props['tag'] === '' ? t('Escribe una etiqueta en el inspector.') : t('No hay publicaciones que mostrar aquí.'));
            }
            $filter['tag'] = $tag['id'];
        }
        $rows = $this->query->listing($kinds, $context->locale, $filter, (int) $props['limit'])['rows'];
        if ($rows === []) {
            return $this->empty($context, t('No hay publicaciones que mostrar aquí.'));
        }
        $label = count($kinds) === 2 ? t('Entradas y noticias') : PostKind::publicLabel($kinds[0]);
        $html = $this->cards->html($rows, $context, (string) $props['layout'], (int) $props['columns'], [
            'cover' => $props['show_cover'], 'excerpt' => $props['show_excerpt'], 'date' => $props['show_date'],
            'author' => $props['show_author'], 'category' => $props['show_category'],
        ], 3, $label);
        if ($props['more'] && count($kinds) === 1) {
            $path = isset($filter['category'])
                ? $this->cards->categoryPath($kinds[0], $context->locale, (string) ($cat['slug'] ?? ''))
                : $this->cards->path($kinds[0], $context->locale, '');
            $html .= '<p class="k-posts-more"><a href="' . Escaper::attr($context->url(rtrim($path, '/'))) . '">'
                . Escaper::html($kinds[0] === PostKind::NEWS ? t('Ver todas las noticias') : t('Ver todas las entradas')) . '</a></p>';
        }
        return '<div class="k-posts-widget">' . $html . '</div>';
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

    private function empty(RenderContext $context, string $message): string
    {
        return $context->editor ? '<div class="k-image-empty">' . Escaper::html($message) . '</div>' : '';
    }
}
