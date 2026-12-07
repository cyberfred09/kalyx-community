<?php
declare(strict_types=1);

namespace Kalyx\Domain\Customer;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Mail\Mailer;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Core\Support\Logger;
use Kalyx\Domain\Site\PublicRoutes;
use Kalyx\Domain\Site\SiteIdentity;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Domain\Site\SiteProfile;
use Kalyx\Domain\User\LoginService;
use Kalyx\Domain\User\UserRepository;

defined('KALYX_ENTRY') || exit;

/**
 * Verificación del correo de los clientes (v2, comercio C3). Mismo diseño que la recuperación
 * del acceso (ADR-0047):
 *
 * - token de 256 bits; en la BD solo su SHA-256; un enlace activo por cuenta, 24 horas;
 * - el token va en el fragmento (#token=…), que el navegador no envía: no queda en los registros;
 * - el enlace se forma con la dirección del sitio, nunca con la cabecera Host, y con la ruta
 *   «verificar» en el idioma de la cuenta;
 * - reenvíos limitados (3 por cuenta y hora); los tokens no válidos cuentan para el límite por IP
 *   del inicio de sesión.
 */
final class EmailVerification
{
    public const TTL = 86400;
    public const MAX_SENDS = 3;
    public const WINDOW = 3600;

    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $users,
        private readonly RateLimiter $limiter,
        private readonly AuditTrail $audit,
        private readonly SiteIdentity $identity,
        private readonly SiteProfile $profile,
        private readonly SiteLanguages $languages,
        private readonly PublicRoutes $routes,
        private readonly Logger $logger,
        private readonly Mailer $mailer,
    ) {
    }

    /**
     * Crea el enlace y lo envía. Devuelve false si se ha superado el límite de reenvíos o no se
     * puede formar el enlace (sin dirección del sitio).
     *
     * @param array<string, mixed> $user
     */
    public function send(array $user, string $pageLocale, string $ip, string $ua): bool
    {
        $id = (int) $user['id'];
        if ($this->limiter->hit('verify:account:' . $id, self::WINDOW) > self::MAX_SENDS) {
            return false;
        }
        $token = self::base64url(random_bytes(32));
        $link = $this->identity->absolute($this->routes->path('account', $pageLocale, 'verify'));
        if ($link === null) {
            return false;
        }
        $this->db->transaction(function () use ($id, $token, $ip, $ua): void {
            $this->db->execute('DELETE FROM email_verifications WHERE user_id = ?', [$id]);
            $this->db->insert('email_verifications', ['user_id' => $id, 'token_hash' => hash('sha256', $token), 'expires_at' => time() + self::TTL], 'user_id');
            $this->audit->record($id, 'customer.verification_sent', 'user', (string) $id, null, $ip, $ua);
        });
        $tr = $this->languages->translator($pageLocale);
        $site = $this->profile->name();
        try {
            $this->mailer->send([(string) $user['email']], $tr->t('Confirma tu correo en {sitio}', ['sitio' => $site]), implode("\n", [
                $tr->t('Hola, {nombre}:', ['nombre' => UserRepository::displayName($user)]),
                '',
                $tr->t('Para terminar de crear tu cuenta en {sitio}, confirma tu correo abriendo este enlace:', ['sitio' => $site]),
                '',
                $link . '#token=' . $token,
                '',
                $tr->t('El enlace sirve una sola vez y caduca en {n} horas.', ['n' => intdiv(self::TTL, 3600)]),
                $tr->t('Si no has creado tú esta cuenta, ignora este correo.'),
            ]));
        } catch (\Throwable $e) {
            $this->logger->error('Verificación del correo: no se pudo enviar el enlace', ['error' => $e::class . ': ' . $e->getMessage()]);
            return false;
        }
        return true;
    }

    /**
     * Confirma el correo con un token vigente: un solo uso, también con dos peticiones a la vez.
     * Devuelve el id de la cuenta, o null si el token no vale.
     */
    public function confirm(string $token, string $ip, string $ua): ?int
    {
        $id = null;
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            $hash = hash('sha256', $token);
            $row = $this->db->selectOne('SELECT user_id, token_hash, expires_at FROM email_verifications WHERE token_hash = ?', [$hash]);
            if ($row !== null && hash_equals((string) $row['token_hash'], $hash) && (int) $row['expires_at'] > time()
                && $this->users->findActiveById((int) $row['user_id']) !== null) {
                $id = (int) $row['user_id'];
                $done = $this->db->transaction(function () use ($id, $hash, $ip, $ua): bool {
                    if ($this->db->execute('DELETE FROM email_verifications WHERE token_hash = ?', [$hash]) !== 1) {
                        return false;
                    }
                    $this->db->execute('UPDATE users SET email_verified_at = ? WHERE id = ?', [$this->db->timestamp(), $id]);
                    $this->audit->record($id, 'customer.email_verified', 'user', (string) $id, null, $ip, $ua);
                    return true;
                });
                $id = $done ? $id : null;
            }
        }
        if ($id === null) {
            $this->limiter->hit('login:ip:' . $ip, LoginService::DECAY_SECONDS);
            $this->logger->warning('Verificación del correo: enlace no válido o caducado', ['ip' => $ip]);
        }
        return $id;
    }

    public function isVerified(int $userId): bool
    {
        return $this->db->scalar('SELECT email_verified_at FROM users WHERE id = ?', [$userId]) !== null;
    }

    /** Tarea diaria: borra los enlaces caducados. */
    public function purgeExpired(): int
    {
        return $this->db->execute('DELETE FROM email_verifications WHERE expires_at <= ?', [time()]);
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
