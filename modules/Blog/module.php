<?php
/**
 * Módulo opcional «Entradas» (v5, V5-a; docs/diseno/v5-entradas-noticias-community.md, B1). Usa el motor
 * común de publicaciones del núcleo (Kalyx\Domain\Post) con el tipo «post».
 */
declare(strict_types=1);

use Kalyx\Admin\Post\PostRoutes;
use Kalyx\Core\Container;
use Kalyx\Core\Router\Router;
use Kalyx\Domain\Post\PostService;
use Modules\Blog\Admin\BlogAdminController;
use Modules\Blog\Admin\BlogEditorController;

defined('KALYX_ENTRY') || exit;

return [
    'name' => 'blog',
    'label' => /* @t */ 'Entradas',
    'description' => /* @t */ 'Blog con entradas: artículos con categorías, etiquetas, portada y publicación programada, escritos con el editor visual.',
    'optional' => true,
    'group' => 'content',
    'position' => 1,

    'admin' => static function (Router $r): void {
        PostRoutes::admin($r, 'post', BlogAdminController::class, BlogEditorController::class);
    },

    // Lado público (V5-b): archivo, categorías, etiquetas y cada publicación, en cada idioma.
    'public' => static function (Router $r, ?Container $c = null): void {
        PostRoutes::public($r, $c, 'post', \Modules\Blog\Site\BlogSiteController::class);
    },

    // El widget «Entradas y noticias» es uno para los dos módulos: lo registra el blog (o noticias, con el blog apagado).
    'widgets' => static fn (Container $c): array => [$c->get(\Kalyx\Site\Post\PostsWidget::class)],

    'nav' => [
        ['label' => /* @t */ 'Entradas', 'path' => '/admin/blog', 'permission' => 'blog.edit', 'icon' => '✍'],
    ],

    // permiso => [descripción, roles a los que se concede por defecto]
    'permissions' => [
        'blog.edit' => [/* @t */ 'Escribir y editar borradores de entradas', ['publisher']],
        'blog.publish' => [/* @t */ 'Publicar, programar, fijar y destacar entradas', ['publisher']],
        'blog.manage' => [/* @t */ 'Gestionar las categorías, el orden y el archivo de entradas', ['publisher']],
    ],

    'tasks' => [
        'blog.purge' => [/* @t */ 'Entradas: borrar las que llevan más de 30 días en la papelera', 86400, static function (Container $c): string {
            return 'Borradas: ' . $c->get(PostService::class)->purgeTrash('post');
        }],
    ],
];
