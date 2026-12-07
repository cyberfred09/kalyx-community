<?php
declare(strict_types=1);

namespace Modules\Translation\Domain;

defined('KALYX_ENTRY') || exit;

/** Error de traducción con mensaje para el usuario (ya traducido; sin claves ni contenido). */
final class TranslationException extends \RuntimeException
{
}
