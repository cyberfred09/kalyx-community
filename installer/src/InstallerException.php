<?php
declare(strict_types=1);

namespace Kalyx\Installer;

defined('KALYX_ENTRY') || exit;

/** Error de instalación con mensaje apto para mostrarse en el Wizard. */
final class InstallerException extends \RuntimeException
{
}
