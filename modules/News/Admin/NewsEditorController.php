<?php
declare(strict_types=1);

namespace Modules\News\Admin;

use Kalyx\Admin\Post\PostEditorController;

defined('KALYX_ENTRY') || exit;

/** Editor visual del contenido de noticias: el común de las publicaciones (v5) con el tipo «news». */
final class NewsEditorController extends PostEditorController
{
    protected function kind(): string
    {
        return 'news';
    }
}
