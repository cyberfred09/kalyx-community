<?php
declare(strict_types=1);

namespace Kalyx\Domain\Site;

use Kalyx\Core\Config;
use Kalyx\Core\Database\Connection;
use Kalyx\Core\Mail\AlternateMailer;
use Kalyx\Core\Mail\Mailer;
use Kalyx\Core\Mail\ServerMailer;
use Kalyx\Core\Mail\SmtpHost;
use Kalyx\Core\Mail\SmtpMailer;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Crypto;
use Kalyx\Domain\Page\PageException;

defined('KALYX_ENTRY') || exit;

/**
 * Correo saliente (SMTP) en Ajustes (F11): se guarda en site_settings con la contraseña
 * cifrada con libsodium (Crypto). Cambiarlo exige system.settings y queda auditado, sin
 * la contraseña. Sin servidor SMTP se usa el correo del propio servidor (ADR-0036). Si hay un envío
 * alternativo activo (Gmail con Google conectado, V3-d2), manda él.
 */
final class MailSettings
{
    private const KEY = 'mail.smtp';
    private const ENCRYPTIONS = ['tls', 'ssl', 'none'];

    public function __construct(
        private readonly Connection $db,
        private readonly SiteSettings $settings,
        private readonly Crypto $crypto,
        private readonly AuditTrail $audit,
        private readonly Config $config,
        private readonly ?AlternateMailer $alternate = null,
    ) {
    }

    /** @return array{host: string, port: int, encryption: string, username: string, password: string, from_email: string, from_name: string} */
    public function load(): array
    {
        $raw = $this->settings->get(self::KEY, []);
        $raw = is_array($raw) ? $raw : [];
        $password = '';
        if (is_string($raw['password'] ?? null) && $raw['password'] !== '') {
            try {
                $password = $this->crypto->decrypt($raw['password']);
            } catch (\Throwable) {
                $password = ''; // clave de la aplicación cambiada: hay que volver a escribirla
            }
        }
        return [
            'host' => (string) ($raw['host'] ?? ''),
            'port' => (int) ($raw['port'] ?? 587),
            'encryption' => in_array($raw['encryption'] ?? 'tls', self::ENCRYPTIONS, true) ? (string) ($raw['encryption'] ?? 'tls') : 'tls',
            'username' => (string) ($raw['username'] ?? ''),
            'password' => $password,
            'from_email' => (string) ($raw['from_email'] ?? ''),
            'from_name' => (string) ($raw['from_name'] ?? ''),
        ];
    }

    /** SMTP si hay servidor configurado; si no, el correo del propio servidor. */
    public function mailer(): Mailer
    {
        if ($this->alternate !== null && ($alt = $this->alternate->mailer()) !== null) {
            return $alt;
        }
        $s = $this->load();
        if ($s['host'] !== '') {
            return new SmtpMailer($s);
        }
        $from = $s['from_email'] !== '' ? $s['from_email'] : ServerMailer::defaultFrom((string) (new SiteIdentity($this->settings, $this->config, $this->db, $this->audit))->url());
        return new ServerMailer($from, $s['from_name']);
    }

    /** @return 'gmail'|'smtp'|'server'|'none' método con el que saldrían los correos ahora */
    public function method(): string
    {
        $mailer = $this->mailer();
        return match (true) {
            $this->alternate !== null && $mailer === $this->alternate->mailer() => 'gmail',
            $mailer instanceof SmtpMailer => 'smtp',
            $mailer->isConfigured() => 'server',
            default => 'none',
        };
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $in host, port, encryption, username, password (vacía = conservar), from_email, from_name
     */
    public function save(array $actor, array $in, string $ip, string $ua): void
    {
        $current = $this->load();
        $host = trim((string) ($in['host'] ?? ''));
        $port = (int) ($in['port'] ?? 0);
        $encryption = (string) ($in['encryption'] ?? 'tls');
        $username = trim((string) ($in['username'] ?? ''));
        $from = trim((string) ($in['from_email'] ?? ''));
        $fromName = trim((string) preg_replace('/[\r\n\t]+/', ' ', (string) ($in['from_name'] ?? '')));
        $errors = [];
        if ($host !== '' && !preg_match('/^[a-z0-9.-]{1,253}$/i', $host)) {
            $errors[] = t('Servidor SMTP no válido (solo el nombre, p. ej. smtp.ejemplo.es).');
        }
        if ($host !== '' && ($blocked = SmtpHost::blocked($host)) !== null) {
            $errors[] = $blocked;
        }
        if ($port < 1 || $port > 65535) {
            $errors[] = t('Puerto no válido (habitualmente 587 con TLS o 465 con SSL).');
        }
        if (!in_array($encryption, self::ENCRYPTIONS, true)) {
            $errors[] = t('Cifrado no válido.');
        }
        if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $errors[] = t('El remitente debe ser una dirección de correo válida.');
        }
        if ($host !== '' && $from === '') {
            $errors[] = t('Indica la dirección del remitente.');
        }
        if (mb_strlen($username) > 200 || mb_strlen($fromName) > 100) {
            $errors[] = t('Usuario o nombre del remitente demasiado largos.');
        }
        if ($errors !== []) {
            throw new PageException($errors);
        }
        $password = (string) ($in['password'] ?? '');
        $keep = $password === '' && !($in['clear_password'] ?? false);
        $value = ['host' => $host, 'port' => $port, 'encryption' => $encryption, 'username' => $username,
            'password' => $keep ? ($this->settings->get(self::KEY, [])['password'] ?? '') : ($password === '' ? '' : $this->crypto->encrypt($password)),
            'from_email' => $from, 'from_name' => $fromName];
        $this->db->transaction(function () use ($actor, $value, $current, $keep, $password, $ip, $ua): void {
            $this->settings->set(self::KEY, $value, (int) $actor['id']);
            $diff = [];
            foreach (['host', 'port', 'encryption', 'username', 'from_email', 'from_name'] as $k) {
                if ($current[$k] !== $value[$k]) {
                    $diff[$k] = [$current[$k], $value[$k]];
                }
            }
            if (!$keep) {
                $diff['password'] = $password === '' ? 'borrada' : 'cambiada'; // nunca el valor
            }
            $this->audit->record((int) $actor['id'], 'settings.updated', 'setting', self::KEY, $diff, $ip, $ua);
        });
    }
}
