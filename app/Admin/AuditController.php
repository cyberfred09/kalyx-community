<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use DateTimeImmutable;
use DateTimeZone;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Audit\AuditLogRepository;

defined('KALYX_ENTRY') || exit;

/**
 * Visor del registro de auditoría (permiso audit.view). Solo lectura.
 */
final class AuditController
{
    public const PER_PAGE = 50;

    public function __construct(
        private readonly AuditLogRepository $logs,
        private readonly AuditTrail $trail,
        private readonly AdminView $view,
    ) {
    }

    public function index(Request $request): Response
    {
        $actions = $this->logs->actions();
        $entityTypes = $this->logs->entityTypes();
        $action = (string) $request->query('action', '');
        $entityType = (string) $request->query('entity_type', '');
        $from = self::date((string) $request->query('from', ''));
        $to = self::date((string) $request->query('to', ''));

        $filters = [
            'action' => in_array($action, $actions, true) ? $action : '',
            'entity_type' => in_array($entityType, $entityTypes, true) ? $entityType : '',
            'entity_id' => mb_substr(trim((string) $request->query('entity_id', '')), 0, 100),
            'actor' => mb_substr(trim((string) $request->query('actor', '')), 0, 255),
            'from' => $from?->format('Y-m-d') ?? '',
            'to' => $to?->format('Y-m-d') ?? '',
        ];
        $page = max(1, min(100_000, (int) $request->query('page', 1)));
        $result = $this->logs->search(
            // "Hasta" incluye el día completo: límite exclusivo en el día siguiente.
            ['from' => $from, 'to' => $to?->modify('+1 day')] + $filters,
            self::PER_PAGE,
            ($page - 1) * self::PER_PAGE
        );

        return $this->view->page($request, 'audit/index', t('Auditoría'), [
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'filters' => $filters,
            'actions' => $actions,
            'entityTypes' => $entityTypes,
            'broken' => $this->trail->verify(),
        ]);
    }

    /** Fecha Y-m-d válida → medianoche en la zona horaria del sitio; cualquier otra cosa → null. */
    private static function date(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone(date_default_timezone_get()));
        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
