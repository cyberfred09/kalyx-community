<?php
/**
 * Módulo opcional «Noticias» (v5, V5-a; docs/diseno/v5-entradas-noticias-community.md, B1). Usa el motor
 * común de publicaciones del núcleo (Kalyx\Domain\Post) con el tipo «news».
 */
declare(strict_types=1);

use Kalyx\Admin\Post\PostRoutes;
use Kalyx\Core\Container;
use Kalyx\Core\Router\Router;
use Kalyx\Domain\Post\PostService;
use Modules\News\Admin\NewsAdminController;
use Modules\News\Admin\NewsEditorController;

defined('KALYX_ENTRY') || exit;

return [
    'name' => 'news',
    'label' => /* @t */ 'Noticias',
    'description' => /* @t */ 'Noticias del sitio, separadas del blog: con categorías, etiquetas, portada, destacadas y publicación programada.',
    'optional' => true,
    'group' => 'content',
    'position' => 2,

    'admin' => static function (Router $r): void {
        PostRoutes::admin($r, 'news', NewsAdminController::class, NewsEditorController::class);
    },

    // Lado público (V5-b): archivo, categorías, etiquetas y cada publicación, en cada idioma.
    'public' => static function (Router $r, ?Container $c = null): void {
        PostRoutes::public($r, $c, 'news', \Modules\News\Site\NewsSiteController::class);
    },

    // El widget «Entradas y noticias» es uno para los dos módulos: lo registra el blog (o noticias, con el blog apagado).
    'widgets' => static fn (Container $c): array => $c->get(\Kalyx\Core\Modules\ModuleRegistry::class)->isActive('blog') ? [] : [$c->get(\Kalyx\Site\Post\PostsWidget::class)],

    'nav' => [
        ['label' => /* @t */ 'Noticias', 'path' => '/admin/news', 'permission' => 'news.edit', 'icon' => '❖'],
    ],

    // permiso => [descripción, roles a los que se concede por defecto]
    'permissions' => [
        'news.edit' => [/* @t */ 'Escribir y editar borradores de noticias', ['publisher']],
        'news.publish' => [/* @t */ 'Publicar, programar, fijar y destacar noticias', ['publisher']],
        'news.manage' => [/* @t */ 'Gestionar las categorías, el orden y el archivo de noticias', ['publisher']],
    ],

    'tasks' => [
        'news.purge' => [/* @t */ 'Noticias: borrar las que llevan más de 30 días en la papelera', 86400, static function (Container $c): string {
            return 'Borradas: ' . $c->get(PostService::class)->purgeTrash('news');
        }],
    ],
];
