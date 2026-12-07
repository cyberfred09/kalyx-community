<?php
declare(strict_types=1);

namespace Kalyx\Core\Security;

use Kalyx\Core\Database\Connection;

defined('KALYX_ENTRY') || exit;

/**
 * Evaluador RBAC: usuario → rol → permisos.
 * El permiso '*' (rol Full Access) concede cualquier acción.
 */
final class Rbac
{
    public const WILDCARD = '*';
    /**
     * Rol de los clientes de la tienda (ADR-0051): nunca tiene permisos, aunque alguien se los
     * asigne en la base de datos. El panel y cualquier acción protegida les quedan cerrados.
     */
    public const CUSTOMER_ROLE = 'customer';

    /** @var array<string, bool> */
    private array $cache = [];

    public function __construct(private readonly Connection $db)
    {
    }

    public function can(int $userId, string $permission): bool
    {
        return $this->cache[$userId . '|' . $permission] ??= $this->db->scalar(
            'SELECT 1
               FROM users u
               JOIN roles r ON r.id = u.role_id
               JOIN role_permissions rp ON rp.role_id = u.role_id
               JOIN permissions p ON p.id = rp.permission_id
              WHERE u.id = :uid AND u.is_active = TRUE AND r.slug <> :customer AND p.name IN (:perm, :wildcard)
              LIMIT 1',
            ['uid' => $userId, 'perm' => $permission, 'wildcard' => self::WILDCARD, 'customer' => self::CUSTOMER_ROLE]
        ) !== null;
    }
}
