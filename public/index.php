<?php
/**
 * KALYX CMS - Front Controller.
 */
declare(strict_types=1);

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    exit('KALYX CMS requiere PHP 8.2 o superior.');
}

define('KALYX_ENTRY', true);
define('KALYX_ROOT', dirname(__DIR__));

require KALYX_ROOT . '/app/bootstrap.php';

$app = new Kalyx\Core\Application(KALYX_ROOT);
$app->handle(Kalyx\Core\Http\Request::fromGlobals())->send();
$app->terminate(); // tareas periódicas tras enviar la respuesta (ADR-0034)
