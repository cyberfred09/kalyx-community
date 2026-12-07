<?php
declare(strict_types=1);

namespace Kalyx\Domain\Customer;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Mail\Mailer;
use Kalyx\Core\Modules\ModuleRegistry;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Auth;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Core\Security\Rbac;
use Kalyx\Core\Support\Logger;
use Kalyx\Domain\Site\PublicRoutes;
use Kalyx\Domain\Site\SiteIdentity;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Domain\Site\SiteProfile;
use Kalyx\Domain\User\PasswordPolicy;
use Kalyx\Domain\User\UserManagementException;
use Kalyx\Domain\User\UserRepository;

defined('KALYX_ENTRY') || exit;

/**
 * Cuentas de cliente en el sitio público (v2, comercio C3, ADR-0051).
 *
 * - Los clientes son usuarios con el rol `customer`: sin permisos del panel (Rbac lo garantiza).
 * - El área de cliente existe si la tienda o las membresías están activas (enabled()).
 * - Registro sin enumeración: si el correo ya tiene cuenta, la respuesta es la misma y a esa
 *   dirección le llega un aviso («ya tienes una cuenta»), no un enlace de verificación.
 * - Hasta verificar el correo se puede entrar, pero no comprar (lo comprueba el pedido).
 * - Baja: los datos de la cuenta se anonimizan y la cuenta se desactiva; los pedidos se conservan
 *   con su «foto» de los datos del momento (plazo legal, C13).
 */
final class CustomerAccounts
{
    public const MAX_REGISTER_PER_IP = 5;
    public const WINDOW = 3600;
    public const NAME_MAX = 100;

    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $users,
        private readonly RateLimiter $limiter,
        private readonly AuditTrail $audit,
        private readonly ModuleRegistry $modules,
        private readonly SiteLanguages $languages,
        private readonly SiteIdentity $identity,
        private readonly SiteProfile $profile,
        private readonly PublicRoutes $routes,
        private readonly Mailer $mailer,
        private readonly Logger $logger,
        private readonly CustomerConsents $consents,
    ) {
    }

    /** ¿Está activa la tienda? (pedidos en el área de cliente) */
    public function shopEnabled(): bool
    {
        return $this->modules->isActive('shop');
    }

    /** Módulo «Tickets» (v3, V3-e1): «Mis tickets» en el área de cliente. */
    public function ticketsEnabled(): bool
    {
        return $this->modules->isActive('tickets');
    }

    /** ¿Están activas las membresías? («Mis membresías» en el área de cliente) */
    public function membershipsEnabled(): bool
    {
        return $this->modules->isActive('membership');
    }

    /** ¿Hay área de cliente? Solo con la tienda o las membresías activas. */
    public function enabled(): bool
    {
        return $this->modules->isActive('shop') || $this->modules->isActive('membership') || $this->modules->isActive('tickets');
    }

    /**
     * Crea la cuenta. Devuelve el usuario nuevo, o null si el correo ya tenía cuenta (la respuesta
     * al visitante es la misma en los dos casos; el aviso se manda con noticeExisting()).
     *
     * @param array<string, mixed> $in first_name, last_name, email, password, password_confirm, accept
     * @return array<string, mixed>|null
     * @throws UserManagementException con los errores de validación o el límite de intentos
     */
    public function register(array $in, string $pageLocale, string $ip, string $ua): ?array
    {
        $first = self::line((string) ($in['first_name'] ?? ''));
        $last = self::line((string) ($in['last_name'] ?? ''));
        $email = UserRepository::normalizeEmail((string) ($in['email'] ?? ''));
        $password = (string) ($in['password'] ?? '');
        $errors = [];
        if ($first === '' || mb_strlen($first) > self::NAME_MAX || mb_strlen($last) > self::NAME_MAX) {
            $errors[] = t('Escribe tu nombre (hasta {n} caracteres).', ['n' => self::NAME_MAX]);
        }
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = t('El correo no es válido.');
        }
        foreach (PasswordPolicy::validate($password, (string) ($in['password_confirm'] ?? ''), $email, \Kalyx\Core\I18n\Translator::current()) as $e) {
            $errors[] = $e;
        }
        if (($in['accept'] ?? null) !== '1') {
            $errors[] = t('Tienes que aceptar la política de privacidad para crear la cuenta.');
        }
        if ($errors !== []) {
            throw new UserManagementException($errors);
        }
        if ($this->limiter->hit('register:ip:' . $ip, self::WINDOW) > self::MAX_REGISTER_PER_IP) {
            throw new UserManagementException([t('Demasiados registros desde esta conexión. Vuelve a intentarlo más tarde.')]);
        }
        if ($this->users->findByEmail($email) !== null) {
            // Mismo trabajo que con una cuenta nueva (Argon2id): el tiempo de respuesta no dice
            // si el correo ya está registrado.
            Auth::hashPassword($password);
            return null;
        }
        $role = (int) $this->db->scalar('SELECT id FROM roles WHERE slug = ?', [Rbac::CUSTOMER_ROLE]);
        if ($role === 0) {
            throw new \RuntimeException('Falta el rol de cliente: ejecuta las migraciones y los seeders.');
        }
        try {
            $id = $this->db->transaction(function () use ($role, $email, $password, $first, $last, $pageLocale, $ip, $ua): int {
                $id = $this->users->create(['role_id' => $role, 'email' => $email, 'password_hash' => Auth::hashPassword($password),
                    'first_name' => $first, 'last_name' => $last === '' ? null : $last, 'is_active' => true]);
                $this->users->setLocale($id, $this->languages->languageOf($pageLocale));
                // La versión de la política aceptada queda en la auditoría («Políticas aceptadas», C13).
                $this->audit->record($id, 'customer.registered', 'user', (string) $id, ['locale' => $pageLocale, 'privacy' => $this->consents->privacyVersion()], $ip, $ua);
                return $id;
            });
        } catch (\PDOException) {
            return null; // dos registros a la vez con el mismo correo: el otro ganó
        }
        return $this->users->findById($id);
    }

    /** Aviso a quien ya tiene cuenta y ha intentado registrarse otra vez. Tras la respuesta. */
    public function noticeExisting(string $email, string $pageLocale): void
    {
        $user = $this->users->findByEmail($email);
        if ($user === null) {
            return;
        }
        try {
            $tr = $this->languages->translator($pageLocale);
            $site = $this->profile->name();
            $isCustomer = $user['role_slug'] === Rbac::CUSTOMER_ROLE;
            $login = $this->identity->absolute($isCustomer ? $this->routes->path('account', $pageLocale, 'login') : '/admin/login');
            $recover = $this->identity->absolute($isCustomer ? $this->routes->path('account', $pageLocale, 'recover') : '/admin/password/forgot');
            $this->mailer->send([(string) $user['email']], $tr->t('Ya tienes una cuenta en {sitio}', ['sitio' => $site]), implode("\n", [
                $tr->t('Hola:'),
                '',
                $tr->t('Alguien (seguramente tú) ha intentado crear una cuenta en {sitio} con este correo, pero ya tienes una.', ['sitio' => $site]),
                '',
                $tr->t('Para entrar: {enlace}', ['enlace' => (string) $login]),
                $tr->t('Si no recuerdas la contraseña: {enlace}', ['enlace' => (string) $recover]),
                '',
                $tr->t('Si no has sido tú, ignora este correo: tu cuenta no cambia.'),
            ]));
        } catch (\Throwable $e) {
            $this->logger->error('Registro: no se pudo enviar el aviso de cuenta existente', ['error' => $e::class . ': ' . $e->getMessage()]);
        }
    }

    /**
     * @param array<string, mixed> $user
     * @throws UserManagementException
     */
    public function updateProfile(array $user, string $first, string $last, string $ip, string $ua): void
    {
        $first = self::line($first);
        $last = self::line($last);
        if ($first === '' || mb_strlen($first) > self::NAME_MAX || mb_strlen($last) > self::NAME_MAX) {
            throw new UserManagementException([t('Escribe tu nombre (hasta {n} caracteres).', ['n' => self::NAME_MAX])]);
        }
        $diff = [];
        if ($first !== (string) $user['first_name']) {
            $diff['first_name'] = [$user['first_name'], $first];
        }
        if (($last === '' ? null : $last) !== $user['last_name']) {
            $diff['last_name'] = [$user['last_name'], $last];
        }
        if ($diff === []) {
            return;
        }
        $this->db->transaction(function () use ($user, $first, $last, $diff, $ip, $ua): void {
            $this->users->update((int) $user['id'], ['first_name' => $first, 'last_name' => $last === '' ? null : $last]);
            $this->audit->record((int) $user['id'], 'customer.profile_changed', 'user', (string) $user['id'], $diff, $ip, $ua);
        });
    }

    /**
     * Cambia la contraseña comprobando la actual. Devuelve el hash nuevo (para renovar la sesión).
     *
     * @param array<string, mixed> $user
     * @throws UserManagementException
     */
    public function changePassword(array $user, string $current, string $new, string $confirm, string $ip, string $ua): string
    {
        $fresh = $this->verifiedPassword($user, $current, t('La contraseña actual no es correcta.'));
        $errors = PasswordPolicy::validate($new, $confirm, (string) $fresh['email'], \Kalyx\Core\I18n\Translator::current());
        if ($errors !== []) {
            throw new UserManagementException($errors);
        }
        $hash = Auth::hashPassword($new);
        $this->db->transaction(function () use ($fresh, $hash, $ip, $ua): void {
            $this->users->update((int) $fresh['id'], ['password_hash' => $hash]);
            $this->audit->record((int) $fresh['id'], 'user.password_changed', 'user', (string) $fresh['id'], ['origin' => 'account'], $ip, $ua);
        });
        return $hash;
    }

    /**
     * Baja de la cuenta (C13): con la contraseña. Anonimiza nombre y correo, borra direcciones,
     * enlaces, membresías activas y tickets, y desactiva la cuenta. Los pedidos quedan con sus datos.
     *
     * @param array<string, mixed> $user
     * @throws UserManagementException
     */
    public function delete(array $user, string $password, string $ip, string $ua): void
    {
        $fresh = $this->verifiedPassword($user, $password, t('La contraseña no es correcta.'));
        if ($fresh['role_slug'] !== Rbac::CUSTOMER_ROLE) {
            throw new UserManagementException([t('La contraseña no es correcta.')]);
        }
        $id = (int) $fresh['id'];
        $this->db->transaction(function () use ($id, $ip, $ua): void {
            $this->db->execute('DELETE FROM customer_addresses WHERE user_id = ?', [$id]);
            $this->db->execute('DELETE FROM email_verifications WHERE user_id = ?', [$id]);
            $this->db->execute("UPDATE user_memberships SET status = 'revoked' WHERE user_id = ? AND status = 'active'", [$id]);
            // Tickets (V3-e1): se borran con sus mensajes; los archivos los retira la tarea tickets.purge.
            if ($this->db->tableExists('tickets')) {
                $this->db->execute('DELETE FROM tickets WHERE user_id = ?', [$id]);
            }
            // Conversaciones con el asistente de nivel 2 (V3-e2), con sus mensajes y acciones.
            $this->db->execute('DELETE FROM agent_conversations WHERE user_id = ?', [$id]);
            $this->users->update($id, [
                'email' => 'deleted-' . $id . '-' . bin2hex(random_bytes(4)) . '@invalid.invalid',
                'first_name' => null, 'last_name' => null,
                'password_hash' => Auth::hashPassword(bin2hex(random_bytes(32))),
                'is_active' => false,
            ]);
            $this->audit->record($id, 'customer.deleted', 'user', (string) $id, null, $ip, $ua);
        });
    }

    /**
     * Últimos pedidos de la cuenta, para el resumen de «Mi cuenta» (el detalle y su historial están
     * en «Mis pedidos»).
     *
     * @return list<array{reference: string, status: string, created_at: string, total_minor: int, currency: string}>
     */
    public function recentOrders(int $userId, int $limit = 5): array
    {
        if (!$this->shopEnabled() || !$this->db->tableExists('orders')) {
            return [];
        }
        return array_map(static fn (array $o): array => [
            'reference' => (string) $o['reference'], 'status' => (string) $o['status'], 'created_at' => (string) $o['created_at'],
            'total_minor' => (int) $o['total_minor'], 'currency' => (string) $o['currency'],
        ], $this->db->select('SELECT reference, status, created_at, total_minor, currency FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, min(50, $limit)), [$userId]));
    }

    /**
     * Comprueba la contraseña de la cuenta con sesión (cambio de contraseña, baja) con el mismo
     * límite que el inicio de sesión: 5 fallos por cuenta en 15 min. Cada fallo cuenta también para
     * entrar, así que con una sesión robada no se pueden probar contraseñas sin tope.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed> la cuenta recién leída
     * @throws UserManagementException
     */
    private function verifiedPassword(array $user, string $password, string $wrong): array
    {
        $key = 'login:account:' . UserRepository::normalizeEmail((string) $user['email']);
        if ($this->limiter->tooManyAttempts($key, \Kalyx\Domain\User\LoginService::MAX_ATTEMPTS_PER_ACCOUNT)) {
            throw new UserManagementException([t('Demasiados intentos fallidos. Vuelve a intentarlo en {n} min.', ['n' => (int) ceil($this->limiter->availableIn($key) / 60)])]);
        }
        $fresh = $this->users->findActiveById((int) $user['id']);
        if ($fresh === null || !password_verify($password, (string) $fresh['password_hash'])) {
            $this->limiter->hit($key, \Kalyx\Domain\User\LoginService::DECAY_SECONDS);
            throw new UserManagementException([$wrong]);
        }
        return $fresh;
    }

    /** Idioma de página que corresponde a la cuenta ('' = principal). */
    public function pageLocaleOf(array $user): string
    {
        $locale = (string) ($user['locale'] ?? '');
        return in_array($locale, $this->languages->additional(), true) ? $locale : '';
    }

    /**
     * Cliente con la sesión iniciada y vigente (misma huella de contraseña), o null. Lo usan el
     * área de cliente y la tienda.
     *
     * @return array<string, mixed>|null
     */
    public static function current(Auth $auth, UserRepository $users): ?array
    {
        $id = $auth->id();
        $user = $id !== null ? $users->findActiveById($id) : null;
        if ($user === null || !hash_equals(Auth::credentialStamp((string) $user['password_hash']), (string) $auth->stamp()) || !self::isCustomer($user)) {
            return null;
        }
        return $user;
    }

    public static function isCustomer(?array $user): bool
    {
        return $user !== null && ($user['role_slug'] ?? null) === Rbac::CUSTOMER_ROLE;
    }

    private static function line(string $v): string
    {
        $v = trim((string) preg_replace('/\s+/u', ' ', $v));
        return mb_check_encoding($v, 'UTF-8') && !preg_match('/[\x00-\x1f\x7f<>]/u', $v) ? $v : '';
    }
}
