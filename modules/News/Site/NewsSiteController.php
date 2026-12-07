<?php
declare(strict_types=1);

namespace Modules\News\Site;

use Kalyx\Domain\Post\PostKind;
use Kalyx\Site\Post\PostSiteController;

defined('KALYX_ENTRY') || exit;

/** Lado público del módulo «Noticias» (v5, V5-b). */
final class NewsSiteController extends PostSiteController
{
    protected function kind(): string
    {
        return PostKind::NEWS;
    }
}
