<?php
declare(strict_types=1);

namespace Kalyx\Core\Mail;

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

defined('KALYX_ENTRY') || exit;

/**
 * Mailer SMTP con PHPMailer (ADR-0030). Solo texto plano (nunca HTML de terceros), cifrado
 * TLS o SSL con verificación del certificado, tiempo de espera corto y sin escribir la
 * conversación SMTP en ningún sitio (podría llevar credenciales).
 *
 * @phpstan-type Settings array{host: string, port: int, encryption: string, username: string, password: string, from_email: string, from_name: string}
 */
final class SmtpMailer implements Mailer
{
    /** @param array<string, mixed> $settings ver MailSettings::load() */
    public function __construct(private readonly array $settings)
    {
    }

    public function isConfigured(): bool
    {
        return ($this->settings['host'] ?? '') !== '' && ($this->settings['from_email'] ?? '') !== '' && class_exists(PHPMailer::class);
    }

    public function send(array $to, string $subject, string $text, ?string $replyTo = null): void
    {
        if (!$this->isConfigured()) {
            throw new MailException(t('El correo saliente no está configurado (Ajustes → Correo).'));
        }
        $s = $this->settings;
        // Otra vez al enviar: el nombre podría resolver a otra dirección que al guardarlo (B3).
        if (($blocked = SmtpHost::blocked((string) $s['host'])) !== null) {
            throw new MailException($blocked);
        }
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = (string) $s['host'];
            $mail->Port = (int) $s['port'];
            $mail->Timeout = 10;
            $mail->SMTPDebug = 0;
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            $mail->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
            $mail->SMTPSecure = match ($s['encryption']) {
                'ssl' => PHPMailer::ENCRYPTION_SMTPS,
                'tls' => PHPMailer::ENCRYPTION_STARTTLS,
                default => '',
            };
            $mail->SMTPAutoTLS = $s['encryption'] !== 'none';
            if (($s['username'] ?? '') !== '') {
                $mail->SMTPAuth = true;
                $mail->Username = (string) $s['username'];
                $mail->Password = (string) $s['password'];
            }
            $mail->setFrom((string) $s['from_email'], (string) $s['from_name']);
            foreach ($to as $address) {
                $mail->addAddress($address);
            }
            if ($replyTo !== null) {
                $mail->addReplyTo($replyTo);
            }
            // Asunto en una sola línea (sin saltos que pudieran colar cabeceras).
            $mail->Subject = mb_substr(trim((string) preg_replace('/[\r\n\t]+/', ' ', $subject)), 0, 200);
            $mail->isHTML(false);
            $mail->Body = $text;
            $mail->send();
        } catch (PHPMailerException $e) {
            // El mensaje de PHPMailer no incluye la contraseña; aun así se resume.
            throw new MailException(t('No se pudo enviar el correo: {error}', ['error' => mb_substr($e->getMessage(), 0, 300)]), 0, $e);
        }
    }
}
