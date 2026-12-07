<?php
declare(strict_types=1);

namespace Kalyx\Core\Mail;

defined('KALYX_ENTRY') || exit;

/**
 * Otra forma de enviar el correo del sitio que, si está activa, sustituye al SMTP o al correo del
 * servidor (v3, V3-d2: Gmail con la cuenta de Google conectada). El núcleo no sabe de Google.
 */
interface AlternateMailer
{
    /** El envío alternativo, o null si no está activo ahora. */
    public function mailer(): ?Mailer;
}
