<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/** Error de IA con mensaje para el usuario (ya traducido; sin claves ni contenido). */
final class AiException extends \RuntimeException
{
}
