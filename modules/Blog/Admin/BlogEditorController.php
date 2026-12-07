<?php
declare(strict_types=1);

namespace Modules\Blog\Admin;

use Kalyx\Admin\Post\PostEditorController;

defined('KALYX_ENTRY') || exit;

/** Editor visual del contenido de entradas: el común de las publicaciones (v5) con el tipo «post». */
final class BlogEditorController extends PostEditorController
{
    protected function kind(): string
    {
        return 'post';
    }
}
