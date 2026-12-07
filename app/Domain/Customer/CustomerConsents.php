<?php
declare(strict_types=1);

namespace Kalyx\Domain\Customer;

use Kalyx\Core\Database\Connection;
use Kalyx\Domain\Page\PageRepository;
use Kalyx\Domain\Site\PrivacySettings;
use Kalyx\Domain\Site\SiteLanguages;

defined('KALYX_ENTRY') || exit;

/**
 * «Políticas aceptadas» del área de cliente (v2, comercio C13): qué aceptó la cuenta, cuándo y
 * qué versión. Sin tabla propia: lo que ya consta de forma fiable.
 * - Privacidad: el alta de la cuenta (customer.registered en la auditoría, encadenada e inmutable).
 *   Desde esta versión el alta guarda también la versión de la política (privacy).
 * - Condiciones de venta: cada pedido (orders.terms_accepted_at y terms_version).
 * Versión «page:ID:rev:N»: la revisión publicada de esa página al aceptar.
 */
final class CustomerConsents
{
    public function __construct(
        private readonly Connection $db,
        private readonly PrivacySettings $privacy,
        private readonly PageRepository $pages,
        private readonly SiteLanguages $languages,
    ) {
    }

    /** Versión vigente de la política de privacidad (la que se acepta al crear la cuenta). */
    public function privacyVersion(): string
    {
        $page = $this->privacy->page();
        return $page !== null && ($page['published_revision_id'] ?? null) !== null ? 'page:' . $page['id'] . ':rev:' . $page['published_revision_id'] : 'none';
    }

    /**
     * @return list<array{kind: 'privacy'|'terms', at: string, path: string|null, current: bool|null, order: string|null}>
     *         path: la página publicada (en su idioma) o null; current: si la versión aceptada es la
     *         vigente (null si no consta la versión)
     */
    public function forUser(int $userId): array
    {
        $out = [];
        $row = $this->db->selectOne("SELECT created_at, diff_payload FROM audit_logs WHERE action = 'customer.registered' AND entity_type = 'user' AND entity_id = ? ORDER BY id LIMIT 1", [(string) $userId]);
        if ($row !== null) {
            $diff = is_string($row['diff_payload']) ? json_decode($row['diff_payload'], true) : $row['diff_payload'];
            $version = is_array($diff) && is_string($diff['privacy'] ?? null) ? $diff['privacy'] : null;
            $page = $this->privacy->page();
            $out[] = ['kind' => 'privacy', 'at' => (string) $row['created_at'], 'order' => null] + ($version !== null
                ? $this->resolve($version)
                : ['path' => $page !== null ? $this->pathOf((int) $page['id']) : null, 'current' => null]);
        }
        if ($this->db->tableExists('orders')) {
            foreach ($this->db->select('SELECT reference, terms_accepted_at, terms_version FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$userId]) as $o) {
                $out[] = ['kind' => 'terms', 'at' => (string) $o['terms_accepted_at'], 'order' => (string) $o['reference']] + $this->resolve((string) $o['terms_version']);
            }
        }
        return $out;
    }

    /** @return array{path: string|null, current: bool|null} */
    private function resolve(string $version): array
    {
        if (!preg_match('/^page:(\d+):rev:(\d+)$/', $version, $m)) {
            return ['path' => null, 'current' => null];
        }
        $page = $this->pages->findById((int) $m[1]);
        return [
            'path' => $this->pathOf((int) $m[1]),
            'current' => $page !== null && (int) ($page['published_revision_id'] ?? 0) === (int) $m[2],
        ];
    }

    private function pathOf(int $pageId): ?string
    {
        $page = $this->pages->findPublishedById($pageId);
        return $page === null ? null : $this->languages->path((string) $page['locale'], (string) $page['slug']);
    }
}
