<?php
declare(strict_types=1);

namespace Kalyx\Domain\User;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Mail\Mailer;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Auth;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Core\Support\Logger;
use Kalyx\Domain\Site\Locale;
use Kalyx\Domain\Site\MailSettings;
use Kalyx\Domain\Site\SiteIdentity;
use Kalyx\Domain\Site\SiteProfile;

defined('KALYX_ENTRY') || exit;

/**
 * Recuperación del acceso (ADR-0047, D12–D16).
 *
 * - Solo con correo SMTP y dirección del sitio configurados (available()).
 * - Token de 256 bits; en la BD solo su SHA-256. Un enlace activo por cuenta, 30 minutos.
 * - El enlace se forma con la dirección del sitio, nunca con la cabecera Host.
 * - Límites: 3 peticiones por correo y hora, 10 por IP y hora. Los tokens no válidos cuentan
 *   para el límite por IP del inicio de sesión, y una IP bloqueada no puede usar enlaces.
 * - Cambiar la contraseña cierra todas las sesiones (huella de credenciales de Auth) y avisa por
 *   correo; no se entra automáticamente.
 */
final class PasswordReset
{
    public const TTL = 1800;
    public const MAX_PER_EMAIL = 3;
    public const MAX_PER_IP = 10;
    public const WINDOW = 3600;
    /** Si no se puede cerrar la conexión antes del envío, el trabajo dura al menos esto (D14). */
    public const MIN_SECONDS = 2.0;

    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $users,
        private readonly RateLimiter $limiter,
        private readonly AuditTrail $audit,
        private readonly MailSettings $mail,
        private readonly SiteIdentity $identity,
        private readonly SiteProfile $profile,
        private readonly Locale $locale,
        private readonly Logger $logger,
        private readonly Mailer $mailer,
        private readonly ?\Kalyx\Domain\Site\PublicRoutes $routes = null,
        private readonly ?\Kalyx\Domain\Site\SiteLanguages $languages = null,
    ) {
    }

    /** ¿Se ofrece «¿Has olvidado tu contraseña?»? (D12) */
    public function available(): bool
    {
        try {
            return $this->identity->url() !== null && $this->mail->method() === 'smtp';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Cuenta la petición contra los límites. Devuelve false si se han superado: la respuesta es
     * la misma, pero no se envía nada (D14).
     */
    public function allow(string $email, string $ip): bool
    {
        $email = UserRepository::normalizeEmail($email);
        $byEmail = $this->limiter->hit('pwreset:email:' . $email, self::WINDOW);
        $byIp = $this->limiter->hit('pwreset:ip:' . $ip, self::WINDOW);
        return $byEmail <= self::MAX_PER_EMAIL && $byIp <= self::MAX_PER_IP;
    }

    /**
     * Crea el enlace y lo envía si la cuenta existe y está activa. Se llama después de entregar
     * la respuesta: ni el resultado ni el tiempo dicen si la cuenta existe.
     */
    public function send(string $email, string $ip, string $ua): void
    {
        $start = microtime(true);
        try {
            $this->deliver($email, $ip, $ua);
        } catch (\Throwable $e) {
            $this->logger->error('Recuperación de contraseña: no se pudo enviar el enlace', ['error' => $e::class . ': ' . $e->getMessage()]);
        }
        if (!function_exists('fastcgi_finish_request') && PHP_SAPI !== 'cli') {
            $left = self::MIN_SECONDS - (microtime(true) - $start);
            if ($left > 0) {
                usleep((int) ($left * 1_000_000));
            }
        }
    }

    private function deliver(string $email, string $ip, string $ua): void
    {
        $email = UserRepository::normalizeEmail($email);
        if ($email === '' || strlen($email) > 255 || !$this->available()) {
            return;
        }
        $user = $this->users->findByEmail($email);
        if ($user === null || $user['is_active'] !== true) {
            return;
        }
        $token = self::base64url(random_bytes(32));
        $id = (int) $user['id'];
        $this->db->transaction(function () use ($id, $token, $ip, $ua): void {
            $this->db->execute('DELETE FROM password_resets WHERE user_id = ?', [$id]);
            $this->db->insert('password_resets', ['user_id' => $id, 'token_hash' => hash('sha256', $token), 'expires_at' => time() + self::TTL], 'user_id');
            $this->audit->record(null, 'user.password_reset_requested', 'user', (string) $id, null, $ip, $ua);
        });
        // En el fragmento: el navegador no lo envía al servidor, así que no queda en los registros.
        // Los clientes (v2, C3) recuperan el acceso en el área de cliente, en su idioma.
        $path = '/admin/password/reset';
        if (($user['role_slug'] ?? null) === \Kalyx\Core\Security\Rbac::CUSTOMER_ROLE && $this->routes !== null && $this->languages !== null) {
            $locale = (string) ($user['locale'] ?? '');
            $path = $this->routes->path('account', in_array($locale, $this->languages->additional(), true) ? $locale : '', 'recover');
        }
        $link = (string) $this->identity->absolute($path) . '#token=' . $token;
        $tr = $this->locale->forUser($user);
        $site = $this->profile->name();
        $this->mailer->send([$email], $tr->t('Recupera el acceso a {sitio}', ['sitio' => $site]), implode("\n", [
            $tr->t('Hola, {nombre}:', ['nombre' => UserRepository::displayName($user)]),
            '',
            $tr->t('Alguien (seguramente tú) ha pedido elegir una contraseña nueva para tu cuenta en {sitio}. Abre este enlace para hacerlo:', ['sitio' => $site]),
            '',
            $link,
            '',
            $tr->t('El enlace sirve una sola vez y caduca en {n} minutos.', ['n' => intdiv(self::TTL, 60)]),
            $tr->t('Si no lo has pedido tú, ignora este correo: tu contraseña no cambia.'),
        ]));
    }

    /**
     * Usuario activo al que pertenece un token vigente, o null. Los tokens no válidos se
     * registran en el log (no en la auditoría) y cuentan para el límite por IP del login.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $token, string $ip): ?array
    {
        $user = null;
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            $hash = hash('sha256', $token);
            $row = $this->db->selectOne('SELECT user_id, token_hash, expires_at FROM password_resets WHERE token_hash = ?', [$hash]);
            if ($row !== null && hash_equals((string) $row['token_hash'], $hash) && (int) $row['expires_at'] > time()) {
                $user = $this->users->findActiveById((int) $row['user_id']);
            }
        }
        if ($user === null) {
            $this->limiter->hit('login:ip:' . $ip, LoginService::DECAY_SECONDS);
            $this->logger->warning('Recuperación de contraseña: enlace no válido o caducado', ['ip' => $ip]);
        }
        return $user;
    }

    /** ¿Ha superado esta IP el límite de intentos del inicio de sesión? */
    public function throttled(string $ip): bool
    {
        return $this->limiter->tooManyAttempts('login:ip:' . $ip, LoginService::MAX_ATTEMPTS_PER_IP);
    }

    /**
     * Cambia la contraseña con un token vigente (D12): anula el enlace, cierra las sesiones de la
     * cuenta y devuelve el usuario para avisarle (notify()).
     *
     * @return array<string, mixed>
     * @throws UserManagementException con los errores (token no válido o contraseña que no cumple)
     */
    public function complete(string $token, string $password, string $confirm, string $ip, string $ua): array
    {
        $user = $this->find($token, $ip);
        if ($user === null) {
            throw new UserManagementException([t('El enlace no es válido o ha caducado. Pide otro.')]);
        }
        $errors = PasswordPolicy::validate($password, $confirm, (string) $user['email']);
        if ($errors !== []) {
            throw new UserManagementException($errors);
        }
        $this->db->transaction(function () use ($user, $password, $token, $ip, $ua): void {
            // Un solo uso, también con dos peticiones a la vez: solo sigue quien borra la fila.
            if ($this->db->execute('DELETE FROM password_resets WHERE token_hash = ?', [hash('sha256', $token)]) !== 1) {
                throw new UserManagementException([t('El enlace no es válido o ha caducado. Pide otro.')]);
            }
            $this->users->updatePasswordHash((int) $user['id'], Auth::hashPassword($password));
            $this->audit->record((int) $user['id'], 'user.password_reset', 'user', (string) $user['id'], ['origin' => 'link'], $ip, $ua);
        });
        // Ha demostrado que controla el correo: puede volver a intentar entrar.
        $this->limiter->clear('login:account:' . UserRepository::normalizeEmail((string) $user['email']));
        return $user;
    }

    /**
     * Rescate por consola (D15): sin correo ni enlace. Aplica la política y cierra las sesiones.
     *
     * @throws UserManagementException
     */
    public function resetFromCli(string $email, string $password, string $confirm): void
    {
        $user = $this->users->findByEmail($email);
        if ($user === null) {
            throw new UserManagementException([t('No hay ninguna cuenta con ese correo.')]);
        }
        $errors = PasswordPolicy::validate($password, $confirm, (string) $user['email']);
        if ($errors !== []) {
            throw new UserManagementException($errors);
        }
        $this->db->transaction(function () use ($user, $password): void {
            $this->db->execute('DELETE FROM password_resets WHERE user_id = ?', [(int) $user['id']]);
            $this->users->updatePasswordHash((int) $user['id'], Auth::hashPassword($password));
            $this->audit->record(null, 'user.password_reset', 'user', (string) $user['id'], ['origin' => 'cli'], '127.0.0.1', 'kalyx-cli');
        });
        $this->limiter->clear('login:account:' . UserRepository::normalizeEmail((string) $user['email']));
    }

    /**
     * Aviso «Tu contraseña se ha cambiado», con la hora y la IP (D12). Tras la respuesta.
     *
     * @param array<string, mixed> $user
     */
    public function notify(array $user, string $ip): void
    {
        try {
            $tr = $this->locale->forUser($user);
            $site = $this->profile->name();
            $this->mailer->send([(string) $user['email']], $tr->t('Tu contraseña de {sitio} se ha cambiado', ['sitio' => $site]), implode("\n", [
                $tr->t('Hola, {nombre}:', ['nombre' => UserRepository::displayName($user)]),
                '',
                $tr->t('La contraseña de tu cuenta en {sitio} se ha cambiado el {fecha} desde la IP {ip}. Se han cerrado todas las sesiones abiertas.', ['sitio' => $site, 'fecha' => date('Y-m-d H:i T'), 'ip' => $ip]),
                '',
                $tr->t('Si no has sido tú, avisa cuanto antes a quien administra el sitio.'),
            ]));
        } catch (\Throwable $e) {
            $this->logger->error('Recuperación de contraseña: no se pudo enviar el aviso', ['error' => $e::class . ': ' . $e->getMessage()]);
        }
    }

    /** Tarea diaria: borra los enlaces caducados. */
    public function purgeExpired(): int
    {
        return $this->db->execute('DELETE FROM password_resets WHERE expires_at <= ?', [time()]);
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
