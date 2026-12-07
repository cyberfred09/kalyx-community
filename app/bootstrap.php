<?php
/**
 * KALYX CMS - Bootstrap: constantes base y autoloader PSR-4.
 */
declare(strict_types=1);

defined('KALYX_ENTRY') || exit;
defined('KALYX_ROOT') || define('KALYX_ROOT', dirname(__DIR__));

require __DIR__ . '/Core/Autoloader.php';

$kalyxLoader = new Kalyx\Core\Autoloader();
$kalyxLoader->addNamespace('Kalyx', __DIR__);
$kalyxLoader->addNamespace('Kalyx\\Installer', KALYX_ROOT . '/installer/src');
$kalyxLoader->addNamespace('Modules', KALYX_ROOT . '/modules');
// Módulos creados por la IA (V3-f2): solo se usan los que carga CustomModules tras verificarlos.
$kalyxLoader->addNamespace('Modules\\Custom', KALYX_ROOT . '/storage/modules/Custom');
$kalyxLoader->register();
unset($kalyxLoader);

// Función global t() de traducción (ADR-0042).
require __DIR__ . '/Core/I18n/functions.php';

// Dependencias de Composer (hoy solo PHPMailer, ADR-0030). El paquete de release las incluye.
if (is_file(KALYX_ROOT . '/vendor/autoload.php')) {
    require KALYX_ROOT . '/vendor/autoload.php';
}
