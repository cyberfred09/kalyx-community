<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent;

use Kalyx\Core\Database\Connection;
use Kalyx\Domain\Customer\CustomerAccounts;
use Kalyx\Domain\Site\PublicRoutes;

defined('KALYX_ENTRY') || exit;

/**
 * Datos del cliente para las herramientas del nivel 2 (v3, V3-e2; A6, R25). Solo lectura y
 * **siempre del usuario de la sesión**: el id lo pone el servidor (AgentContext::userId), nunca el
 * modelo. Devuelve lo mismo que el cliente ve en «Mi cuenta» (sin notas internas, sin
 * comprobantes, sin datos de otros clientes) y lo justo para responder (R25: lo que sale hacia el
 * proveedor de IA es solo lo que devuelve cada herramienta).
 *
 * Las tablas del comercio son del núcleo (0100), así que se leen aquí sin depender de los módulos;
 * cada bloque solo se ofrece si su módulo está activo.
 */
final class CustomerData
{
    public const ORDERS_MAX = 10;
    public const PAID = ['payment_verified', 'completed'];
    /** Estados del pedido explicados al modelo (él responde en el idioma del cliente). */
    public const ORDER_STATUS = [
        'pending_payment' => 'waiting for the customer to pay by transfer or Bizum and upload the receipt',
        'receipt_submitted' => 'receipt uploaded, the shop is checking the payment',
        'payment_verified' => 'payment verified, being prepared',
        'completed' => 'completed (shipped or delivered; digital items available)',
        'cancelled' => 'cancelled',
        'refunded' => 'refunded',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly CustomerAccounts $accounts,
        private readonly PublicRoutes $routes,
    ) {
    }

    public function shopEnabled(): bool
    {
        return $this->accounts->shopEnabled();
    }

    public function membershipsEnabled(): bool
    {
        return $this->accounts->membershipsEnabled();
    }

    /**
     * Pedidos del cliente, los más recientes primero; con $reference, solo ese y con detalle.
     *
     * @return list<array<string, mixed>>
     */
    public function orders(int $userId, string $reference = ''): array
    {
        $where = 'user_id = ?';
        $params = [$userId];
        if ($reference !== '') {
            $where .= ' AND reference = ?';
            $params[] = strtoupper($reference);
        }
        $rows = $this->db->select('SELECT id, reference, locale, status, currency, total_minor, shipping, tracking, created_at, updated_at FROM orders WHERE '
            . $where . ' ORDER BY created_at DESC, id DESC LIMIT ' . self::ORDERS_MAX, $params);
        $out = [];
        foreach ($rows as $o) {
            $shipping = json_decode((string) ($o['shipping'] ?? ''), true);
            $item = [
                'id' => (int) $o['id'],
                'reference' => (string) $o['reference'],
                'status' => (string) $o['status'],
                'total' => self::money((int) $o['total_minor'], (string) $o['currency']),
                'placed' => substr((string) $o['created_at'], 0, 10),
                'updated' => substr((string) $o['updated_at'], 0, 10),
                'shipping' => is_array($shipping) ? (string) ($shipping['name'] ?? '') : '',
                'tracking' => (string) $o['tracking'],
                'items' => [],
                'history' => [],
            ];
            if ($reference !== '') {
                foreach ($this->db->select('SELECT title, variant_name, quantity, is_digital, total_minor FROM order_items WHERE order_id = ? ORDER BY id', [$item['id']]) as $i) {
                    $item['items'][] = trim($i['title'] . ($i['variant_name'] !== '' ? ' (' . $i['variant_name'] . ')' : '')) . ' × ' . (int) $i['quantity']
                        . (in_array($i['is_digital'], [true, 1, '1', 't'], true) ? ' [digital]' : '') . ' — ' . self::money((int) $i['total_minor'], (string) $o['currency']);
                }
                foreach ($this->db->select('SELECT to_status, note, created_at FROM order_events WHERE order_id = ? AND visible_to_customer = TRUE ORDER BY id', [$item['id']]) as $ev) {
                    $item['history'][] = substr((string) $ev['created_at'], 0, 10) . ': ' . $ev['to_status'] . ($ev['note'] !== '' ? ' — ' . $ev['note'] : '');
                }
            }
            $out[] = $item;
        }
        return $out;
    }

    /** Ruta de la ficha del pedido en «Mi cuenta». */
    public function orderPath(string $reference, string $locale): string
    {
        return $this->routes->path('account', $locale, 'orders', $reference);
    }

    /**
     * Productos digitales comprados: pedido, estado del pago y descargas usadas. Lo que queda se ve
     * en la ficha del pedido (el límite es de la tienda).
     *
     * @return list<array{title: string, reference: string, paid: bool, status: string, used: int}>
     */
    public function downloads(int $userId): array
    {
        $rows = $this->db->select('SELECT i.title, i.variant_name, o.reference, o.status, d.downloads FROM order_items i JOIN orders o ON o.id = i.order_id
            LEFT JOIN order_downloads d ON d.order_item_id = i.id WHERE o.user_id = ? AND i.is_digital = TRUE ORDER BY o.created_at DESC, i.id LIMIT 30', [$userId]);
        return array_map(static fn (array $r): array => ['title' => trim($r['title'] . ($r['variant_name'] !== '' ? ' (' . $r['variant_name'] . ')' : '')),
            'reference' => (string) $r['reference'], 'paid' => in_array($r['status'], self::PAID, true), 'status' => (string) $r['status'], 'used' => (int) ($r['downloads'] ?? 0)], $rows);
    }

    /**
     * Membresías del cliente con su plan y sus fechas.
     *
     * @return list<array{plan: string, status: string, since: string, until: string}>
     */
    public function memberships(int $userId, ?int $now = null): array
    {
        $now ??= time();
        $rows = $this->db->select('SELECT p.name, m.status, m.starts_at, m.expires_at FROM user_memberships m JOIN membership_plans p ON p.id = m.plan_id
            WHERE m.user_id = ? ORDER BY m.starts_at DESC LIMIT 20', [$userId]);
        return array_map(static function (array $r) use ($now): array {
            $expires = $r['expires_at'] === null ? null : (int) $r['expires_at'];
            $status = (string) $r['status'];
            if ($status === 'active' && $expires !== null && $expires <= $now) {
                $status = 'expired';
            }
            return ['plan' => (string) $r['name'], 'status' => $status, 'since' => gmdate('Y-m-d', (int) $r['starts_at']),
                'until' => $expires === null ? 'no expiry' : gmdate('Y-m-d', $expires)];
        }, $rows);
    }

    /**
     * Datos de la cuenta y direcciones guardadas, solo lectura (sin NIF ni teléfono: no hacen
     * falta para atender y no deben salir hacia el proveedor).
     *
     * @return array{name: string, email: string, verified: bool, since: string, addresses: list<string>}|null
     */
    public function account(int $userId): ?array
    {
        $u = $this->db->selectOne('SELECT first_name, last_name, email, email_verified_at, created_at FROM users WHERE id = ?', [$userId]);
        if ($u === null) {
            return null;
        }
        $addresses = [];
        foreach ($this->db->select('SELECT label, city, postal_code, country, is_default_shipping, is_default_billing FROM customer_addresses WHERE user_id = ? ORDER BY id LIMIT 10', [$userId]) as $a) {
            $flags = array_keys(array_filter(['default shipping' => $a['is_default_shipping'], 'default billing' => $a['is_default_billing']],
                static fn (mixed $v): bool => in_array($v, [true, 1, '1', 't'], true)));
            $addresses[] = trim(($a['label'] !== '' ? $a['label'] . ': ' : '') . $a['postal_code'] . ' ' . $a['city'] . ', ' . $a['country'] . ($flags !== [] ? ' (' . implode(', ', $flags) . ')' : ''));
        }
        return ['name' => trim($u['first_name'] . ' ' . $u['last_name']), 'email' => (string) $u['email'], 'verified' => $u['email_verified_at'] !== null,
            'since' => substr((string) $u['created_at'], 0, 10), 'addresses' => $addresses];
    }

    private static function money(int $minor, string $currency): string
    {
        return number_format($minor / 100, 2, '.', '') . ' ' . $currency;
    }
}
