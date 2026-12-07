<?php
declare(strict_types=1);

namespace Kalyx\Domain\Backup;

defined('KALYX_ENTRY') || exit;

/** Copia no válida, frase incorrecta o archivo dañado (ADR-0050). El mensaje se muestra al usuario. */
final class BackupException extends \RuntimeException
{
}
