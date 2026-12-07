<?php
declare(strict_types=1);

namespace Modules\Blog\Site;

use Kalyx\Domain\Post\PostKind;
use Kalyx\Site\Post\PostSiteController;

defined('KALYX_ENTRY') || exit;

/** Lado público del módulo «Blog» (v5, V5-b). */
final class BlogSiteController extends PostSiteController
{
    protected function kind(): string
    {
        return PostKind::POST;
    }
}
