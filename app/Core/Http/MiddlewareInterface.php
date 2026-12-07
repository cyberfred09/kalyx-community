<?php
declare(strict_types=1);

namespace Kalyx\Core\Http;

defined('KALYX_ENTRY') || exit;

interface MiddlewareInterface
{
    /** @param callable(Request): Response $next */
    public function process(Request $request, callable $next): Response;
}
