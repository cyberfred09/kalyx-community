<?php
declare(strict_types=1);

namespace Modules\News\Admin;

use Kalyx\Admin\Post\PostAdminController;

defined('KALYX_ENTRY') || exit;

/** Noticias en el panel: el controlador común de las publicaciones (v5) con el tipo «news». */
final class NewsAdminController extends PostAdminController
{
    protected function kind(): string
    {
        return 'news';
    }
}
