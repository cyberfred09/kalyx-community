<?php
declare(strict_types=1);

namespace Modules\Blog\Admin;

use Kalyx\Admin\Post\PostAdminController;

defined('KALYX_ENTRY') || exit;

/** Entradas en el panel: el controlador común de las publicaciones (v5) con el tipo «post». */
final class BlogAdminController extends PostAdminController
{
    protected function kind(): string
    {
        return 'post';
    }
}
