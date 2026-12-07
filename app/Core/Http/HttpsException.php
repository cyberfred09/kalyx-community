<?php
declare(strict_types=1);

namespace Kalyx\Core\Http;

defined('KALYX_ENTRY') || exit;

/** Fallo de una conexión HTTPS saliente (mensaje técnico: no incluye claves ni contenido). */
final class HttpsException extends \RuntimeException
{
}
