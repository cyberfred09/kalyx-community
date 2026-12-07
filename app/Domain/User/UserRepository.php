<?php
declare(strict_types=1);

namespace Kalyx\Domain\User;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\Rbac;

defined('KALYX_ENTRY') || exit;

/**
 * Acceso a usuarios. Los arrays devueltos incluyen el rol (role_name, role_slug)
 * e is_full_access (el rol tiene el permiso comodín).
 */
final class UserRepository
{
    private const FULL_ACCESS = "EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                                          WHERE rp.role_id = u.role_id AND p.name = '" . Rbac::WILDCARD . "')";

    private const SELECT = 'SELECT u.id, u.role_id, u.email, u.password_hash, u.first_name, u.last_name,
                                   u.is_active, u.locale, u.created_at, u.updated_at, r.name AS role_name, r.slug AS role_slug,
                                   ' . self::FULL_ACCESS . ' AS is_full_access
                              FROM users u
                              JOIN roles r ON r.id = u.role_id';

    /** Columnas editables desde la gestión de usuarios. */
    private const WRITABLE = ['role_id', 'email', 'password_hash', 'first_name', 'last_name', 'is_active'];

    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function findByEmail(string $email): ?array
    {
        return self::typed($this->db->selectOne(self::SELECT . ' WHERE u.email = ?', [self::normalizeEmail($email)]));
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        return self::typed($this->db->selectOne(self::SELECT . ' WHERE u.id = ?', [$id]));
    }

    /** @return array<string, mixed>|null */
    public function findActiveById(int $id): ?array
    {
        return self::typed($this->db->selectOne(self::SELECT . ' WHERE u.id = ? AND u.is_active = TRUE', [$id]));
    }

    /**
     * Listado filtrado y paginado (sin password_hash).
     *
     * @param array{q?: string, role?: int|null, status?: string, kind?: string} $filters status: '', 'active', 'inactive'; kind: '', 'team', 'customers'
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function search(array $filters, int $limit, int $offset): array
    {
        $where = [];
        $params = [];
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = "(LOWER(u.email) LIKE ? ESCAPE '!' OR LOWER(CONCAT_WS(' ', u.first_name, u.last_name)) LIKE ? ESCAPE '!')";
            $like = '%' . self::escapeLike(mb_strtolower($q)) . '%';
            array_push($params, $like, $like);
        }
        if (($filters['role'] ?? null) !== null) {
            $where[] = 'u.role_id = ?';
            $params[] = (int) $filters['role'];
        }
        // Clientes de la tienda o equipo (v2, ADR-0051).
        if (($filters['kind'] ?? '') === 'customers' || ($filters['kind'] ?? '') === 'team') {
            $where[] = 'u.role_id ' . ($filters['kind'] === 'customers' ? '=' : '<>') . ' (SELECT id FROM roles WHERE slug = ?)';
            $params[] = Rbac::CUSTOMER_ROLE;
        }
        if (($filters['status'] ?? '') === 'active' || ($filters['status'] ?? '') === 'inactive') {
            $where[] = 'u.is_active = ?';
            $params[] = $filters['status'] === 'active';
        }
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

        $total = (int) $this->db->scalar('SELECT COUNT(*) FROM users u' . $whereSql, $params);
        $rows = $this->db->select(
            'SELECT u.id, u.email, u.first_name, u.last_name, u.is_active, u.created_at, u.updated_at,
                    r.name AS role_name, r.slug AS role_slug, ' . self::FULL_ACCESS . ' AS is_full_access
               FROM users u JOIN roles r ON r.id = u.role_id' . $whereSql . '
              ORDER BY u.is_active DESC, LOWER(u.email)
              LIMIT ? OFFSET ?',
            [...$params, $limit, $offset]
        );
        return ['rows' => array_map(self::typed(...), $rows), 'total' => $total];
    }

    /**
     * Roles disponibles con su marca de acceso total y nº de usuarios.
     *
     * @return list<array<string, mixed>> id, name, slug, description, is_full_access, users
     */
    public function roles(): array
    {
        return array_map(self::typed(...), $this->db->select(
            'SELECT r.id, r.name, r.slug, r.description,
                    EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                             WHERE rp.role_id = r.id AND p.name = ?) AS is_full_access,
                    (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id) AS users
               FROM roles r
              ORDER BY is_full_access, r.id',
            [Rbac::WILDCARD]
        ));
    }

    /**
     * EXISTS(...) llega como entero en MySQL/MariaDB: mismos tipos que en PostgreSQL (ADR-0038).
     *
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>|null
     */
    private static function typed(?array $row): ?array
    {
        if ($row !== null && array_key_exists('is_full_access', $row)) {
            $row['is_full_access'] = (bool) $row['is_full_access'];
        }
        return $row;
    }

    /** Idioma del panel del propio usuario (null = el del sitio). El llamador valida el código. */
    public function setLocale(int $id, ?string $locale): void
    {
        $this->db->execute('UPDATE users SET locale = ? WHERE id = ?', [$locale, $id]);
    }

    public function emailTaken(string $email, ?int $exceptId = null): bool
    {
        return $this->db->scalar(
            'SELECT 1 FROM users WHERE email = ? AND id <> ?',
            [self::normalizeEmail($email), $exceptId ?? 0]
        ) !== null;
    }

    /** Usuarios activos con un rol de acceso total. */
    public function countActiveFullAccess(): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM users u WHERE u.is_active = TRUE AND ' . self::FULL_ACCESS);
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): int
    {
        return (int) $this->db->insert('users', self::writable($data));
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        $data = self::writable($data);
        if ($data === []) {
            return;
        }
        $driver = $this->db->driver();
        $set = implode(', ', array_map(static fn (string $c): string => $driver->quoteIdentifier($c) . ' = ?', array_keys($data)));
        $this->db->execute("UPDATE users SET {$set} WHERE id = ?", [...array_values($data), $id]);
        // Cambiar la contraseña o el correo, o desactivar la cuenta, anula el enlace de recuperación (D13).
        if (array_intersect_key($data, ['password_hash' => 1, 'email' => 1, 'is_active' => 1]) !== []) {
            $this->db->execute('DELETE FROM password_resets WHERE user_id = ?', [$id]);
        }
    }

    public function updatePasswordHash(int $id, string $hash): void
    {
        $this->db->execute('UPDATE users SET password_hash = ? WHERE id = ?', [$hash, $id]);
    }

    public function count(): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM users');
    }

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /** @param array<string, mixed> $user */
    public static function displayName(array $user): string
    {
        $name = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
        return $name !== '' ? $name : (string) $user['email'];
    }

    /** Escapa los comodines de LIKE usando '!' como carácter de escape (portable Pg/MySQL). */
    public static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function writable(array $data): array
    {
        return array_intersect_key($data, array_flip(self::WRITABLE));
    }
}
