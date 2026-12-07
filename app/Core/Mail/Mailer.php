<?php
declare(strict_types=1);

namespace Kalyx\Core\Mail;

defined('KALYX_ENTRY') || exit;

/**
 * Envío de correo (ADR-0030). El resto del sistema depende de esta interfaz, no de PHPMailer:
 * se puede cambiar de librería o de proveedor sin tocar los módulos.
 */
interface Mailer
{
    /** ¿Hay un servidor configurado? (sin él, send() no hace nada). */
    public function isConfigured(): bool;

    /**
     * @param list<string> $to direcciones ya validadas
     * @throws MailException si el servidor rechaza el mensaje o no responde
     */
    public function send(array $to, string $subject, string $text, ?string $replyTo = null): void;
}
