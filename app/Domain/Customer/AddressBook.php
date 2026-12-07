<?php
declare(strict_types=1);

namespace Kalyx\Domain\Customer;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\User\UserManagementException;

defined('KALYX_ENTRY') || exit;

/**
 * Direcciones guardadas de un cliente (v2, comercio C3/C9). Cada consulta va filtrada por el
 * dueño: una dirección de otra cuenta «no existe» (sin IDOR).
 */
final class AddressBook
{
    public const MAX = 20;
    /** campo => longitud máxima */
    public const FIELDS = ['label' => 60, 'full_name' => 160, 'company' => 160, 'tax_id' => 32, 'line1' => 200, 'line2' => 200,
        'city' => 100, 'postal_code' => 16, 'region' => 100, 'country' => 2, 'phone' => 32];
    private const REQUIRED = ['full_name', 'line1', 'city', 'postal_code', 'country'];
    private const COLUMNS = 'id, label, full_name, company, tax_id, line1, line2, city, postal_code, region, country, phone, is_default_shipping, is_default_billing';

    public function __construct(private readonly Connection $db, private readonly AuditTrail $audit)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(int $userId): array
    {
        return array_map(self::typed(...), $this->db->select('SELECT ' . self::COLUMNS . ' FROM customer_addresses WHERE user_id = ? ORDER BY id', [$userId]));
    }

    /** @return array<string, mixed>|null */
    public function get(int $userId, int $id): ?array
    {
        $row = $this->db->selectOne('SELECT ' . self::COLUMNS . ' FROM customer_addresses WHERE id = ? AND user_id = ?', [$id, $userId]);
        return $row === null ? null : self::typed($row);
    }

    /**
     * Crea ($id null) o cambia una dirección. Devuelve su id.
     *
     * @param array<string, mixed> $in
     * @throws UserManagementException
     */
    public function save(int $userId, ?int $id, array $in, string $ip, string $ua): int
    {
        $data = self::clean($in);
        if ($id !== null && $this->get($userId, $id) === null) {
            throw new UserManagementException([t('Esa dirección no existe.')], true);
        }
        if ($id === null && (int) $this->db->scalar('SELECT COUNT(*) FROM customer_addresses WHERE user_id = ?', [$userId]) >= self::MAX) {
            throw new UserManagementException([t('Puedes guardar hasta {n} direcciones.', ['n' => self::MAX])]);
        }
        return $this->db->transaction(function () use ($userId, $id, $data, $ip, $ua): int {
            foreach (['is_default_shipping', 'is_default_billing'] as $flag) {
                if ($data[$flag]) {
                    $this->db->execute("UPDATE customer_addresses SET {$flag} = FALSE WHERE user_id = ?", [$userId]);
                }
            }
            if ($id === null) {
                $id = (int) $this->db->insert('customer_addresses', ['user_id' => $userId] + $data);
            } else {
                $d = $this->db->driver();
                $set = implode(', ', array_map(static fn (string $c): string => $d->quoteIdentifier($c) . ' = ?', array_keys($data)));
                $this->db->execute("UPDATE customer_addresses SET {$set} WHERE id = ? AND user_id = ?", [...array_values($data), $id, $userId]);
            }
            $this->audit->record($userId, 'customer.address_saved', 'customer_address', (string) $id, null, $ip, $ua);
            return $id;
        });
    }

    public function delete(int $userId, int $id, string $ip, string $ua): bool
    {
        return $this->db->transaction(function () use ($userId, $id, $ip, $ua): bool {
            if ($this->db->execute('DELETE FROM customer_addresses WHERE id = ? AND user_id = ?', [$id, $userId]) !== 1) {
                return false;
            }
            $this->audit->record($userId, 'customer.address_deleted', 'customer_address', (string) $id, null, $ip, $ua);
            return true;
        });
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     * @throws UserManagementException
     */
    public static function clean(array $in): array
    {
        $out = [];
        $errors = [];
        foreach (self::FIELDS as $field => $max) {
            $v = trim((string) preg_replace('/\s+/u', ' ', is_scalar($in[$field] ?? null) ? (string) $in[$field] : ''));
            if (!mb_check_encoding($v, 'UTF-8') || preg_match('/[\x00-\x1f\x7f<>]/u', $v) || mb_strlen($v) > $max) {
                $errors[] = t('Hay un campo de la dirección demasiado largo o con caracteres no válidos.');
                $v = '';
            }
            $out[$field] = $v;
        }
        $out['country'] = strtoupper($out['country']);
        $out['tax_id'] = strtoupper(str_replace([' ', '-', '.'], '', $out['tax_id']));
        foreach (self::REQUIRED as $field) {
            if ($out[$field] === '') {
                $errors[] = t('Faltan datos de la dirección: nombre, dirección, ciudad, código postal y país.');
                break;
            }
        }
        if ($out['country'] !== '' && !preg_match('/^[A-Z]{2}$/', $out['country'])) {
            $errors[] = t('El país tiene que ser un código de dos letras (ES, PT, FR…).');
        }
        if ($out['postal_code'] !== '' && !preg_match('/^[A-Za-z0-9 -]{3,16}$/', $out['postal_code'])) {
            $errors[] = t('El código postal no es válido.');
        }
        if ($out['phone'] !== '' && !preg_match('/^\+?[0-9 ().-]*[0-9][0-9 ().-]*$/', $out['phone'])) {
            $errors[] = t('El teléfono solo puede tener números, espacios y los signos + - ( ) . (hasta {n} caracteres).', ['n' => self::FIELDS['phone']]);
        }
        if ($errors !== []) {
            throw new UserManagementException(array_values(array_unique($errors)));
        }
        $out['is_default_shipping'] = ($in['is_default_shipping'] ?? null) === '1' || ($in['is_default_shipping'] ?? null) === true;
        $out['is_default_billing'] = ($in['is_default_billing'] ?? null) === '1' || ($in['is_default_billing'] ?? null) === true;
        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function typed(array $row): array
    {
        $row['id'] = (int) $row['id'];
        foreach (['is_default_shipping', 'is_default_billing'] as $f) {
            $row[$f] = in_array($row[$f], [true, 1, '1', 't', 'true'], true);
        }
        return $row;
    }
}
