<?php
declare(strict_types=1);

namespace Kalyx\Core\Mail;

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

defined('KALYX_ENTRY') || exit;

/**
 * Correo por la función del propio servidor (mail()/sendmail, vía PHPMailer) cuando no hay SMTP
 * configurado (ADR-0036). Casi todos los hostings lo tienen; la entrega es peor que con SMTP,
 * por eso Ajustes lo recomienda. Mismas reglas que SmtpMailer: solo texto, asunto en una línea.
 */
final class ServerMailer implements Mailer
{
    public function __construct(
        private readonly string $fromEmail,
        private readonly string $fromName = '',
    ) {
    }

    /**
     * Remitente por defecto: no-reply@ el dominio del sitio (app.url). Con una IP o un nombre sin
     * punto (localhost) no hay remitente creíble y el método queda desactivado.
     */
    public static function defaultFrom(string $siteUrl): string
    {
        $host = strtolower((string) parse_url($siteUrl, PHP_URL_HOST));
        $host = (string) preg_replace('/^www\./', '', $host);
        if ($host === '' || !str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return '';
        }
        $from = 'no-reply@' . $host;
        return filter_var($from, FILTER_VALIDATE_EMAIL) !== false ? $from : '';
    }

    /** ¿El servidor puede enviar? mail() habilitada y, en Unix, el binario de sendmail presente. */
    public static function available(): bool
    {
        if (!function_exists('mail') || !class_exists(PHPMailer::class)) {
            return false;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            return true;
        }
        $binary = strtok(trim((string) ini_get('sendmail_path')), ' ');
        return is_string($binary) && $binary !== '' && is_executable($binary);
    }

    public function isConfigured(): bool
    {
        return $this->fromEmail !== '' && self::available();
    }

    public function send(array $to, string $subject, string $text, ?string $replyTo = null): void
    {
        if (!$this->isConfigured()) {
            throw new MailException(t('El servidor no puede enviar correo por sí mismo: configura un servidor SMTP (Ajustes → Correo).'));
        }
        $mail = new PHPMailer(true);
        try {
            $mail->isMail();
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            $mail->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
            $mail->setFrom($this->fromEmail, $this->fromName);
            foreach ($to as $address) {
                $mail->addAddress($address);
            }
            if ($replyTo !== null) {
                $mail->addReplyTo($replyTo);
            }
            $mail->Subject = mb_substr(trim((string) preg_replace('/[\r\n\t]+/', ' ', $subject)), 0, 200);
            $mail->isHTML(false);
            $mail->Body = $text;
            $mail->send();
        } catch (PHPMailerException $e) {
            throw new MailException(t('No se pudo enviar el correo con el servidor: {error}', ['error' => mb_substr($e->getMessage(), 0, 300)]), 0, $e);
        }
    }
}
