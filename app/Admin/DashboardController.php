<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Application;
use Kalyx\Core\Config;
use Kalyx\Core\Database\Connection;
use Kalyx\Core\Database\MigrationRunner;
use Kalyx\Core\Scheduler\Scheduler;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Rbac;
use Kalyx\Installer\Installer;

defined('KALYX_ENTRY') || exit;

final class DashboardController
{
    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly Connection $db,
        private readonly Rbac $rbac,
        private readonly AdminView $view,
        private readonly MigrationRunner $runner,
        private readonly Scheduler $scheduler,
        private readonly \Kalyx\Domain\Site\SiteIdentity $identity,
        private readonly \Kalyx\Domain\Backup\BackupService $backups,
    ) {
    }

    public function index(Request $request): Response
    {
        /** @var array<string, mixed> $user */
        $user = $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        $userId = (int) $user['id'];
        $canSystem = $this->rbac->can($userId, 'system.settings');
        $canAudit = $this->rbac->can($userId, 'audit.view');

        $data = [
            'stats' => [
                t('Usuarios') => (int) $this->db->scalar('SELECT COUNT(*) FROM users WHERE is_active = TRUE'),
                t('Páginas') => (int) $this->db->scalar('SELECT COUNT(*) FROM pages'),
                t('Publicadas') => (int) $this->db->scalar("SELECT COUNT(*) FROM pages WHERE status = 'published'"),
                t('Menús') => (int) $this->db->scalar('SELECT COUNT(*) FROM navigation_menus'),
            ],
            'system' => null,
            'alerts' => [],
            'activity' => null,
            'auditBroken' => null,
            'tasks' => null,
            'cron' => false,
        ];

        if ($canSystem) {
            $drift = $this->runner->drift();
            $data['tasks'] = $this->scheduler->status();
            $data['cron'] = $this->scheduler->cronActive();
            $data['system'] = [
                'KALYX' => Application::VERSION,
                t('Esquema') => Application::SCHEMA_VERSION,
                'PHP' => PHP_VERSION,
                t('Base de datos') => $this->db->server()['engine'] . ' ' . $this->db->server()['version'],
                t('Zona horaria') => date_default_timezone_get(),
            ];
            if (!$request->isSecure()) {
                $data['alerts'][] = ['warn', t('El panel funciona sin HTTPS. Obligatorio antes de publicar en Internet.')];
            }
            // Dirección del sitio (ADR-0046, D3): solo se avisa; se cambia en Ajustes, confirmándolo.
            $siteUrl = $this->identity->url();
            $observed = \Kalyx\Domain\Site\SiteIdentity::observed($request);
            if ($siteUrl === null) {
                $data['alerts'][] = ['warn', t('No hay dirección del sitio configurada: sin ella no hay direcciones canónicas ni enlaces en los correos. Configúrala en Ajustes → Dirección del sitio.')];
            } elseif ($observed !== null && $observed !== $siteUrl) {
                $data['alerts'][] = ['info', t('La dirección del sitio es {url}, pero estás entrando por {actual}. Si has movido el sitio, cámbiala en Ajustes → Dirección del sitio.', ['url' => $siteUrl, 'actual' => $observed])];
            }
            // Tras restaurar una copia (ADR-0050, B7): claves que hay que volver a escribir.
            $notice = $this->backups->restoreNotice();
            if ($notice !== null) {
                $data['alerts'][] = ['info', t('Se restauró una copia el {fecha}. La copia del estado anterior es {copia}.', ['fecha' => tdate(date('c', (int) $notice['at'])), 'copia' => (string) $notice['safety']])];
                if ($notice['unreadable'] !== []) {
                    $data['alerts'][] = ['warn', t('Con la clave de la aplicación actual no se pueden leer estas claves guardadas: {lista}. Vuelve a escribirlas en Ajustes.', ['lista' => implode(', ', $notice['unreadable'])])];
                }
                if ($notice['mfa_reset'] > 0) {
                    $data['alerts'][] = ['warn', t('Se ha desactivado la verificación en dos pasos de {n} cuentas porque su clave no se podía leer: tendrán que volver a activarla.', ['n' => $notice['mfa_reset']])];
                }
            }
            if ($this->config->get('app.debug') === true) {
                $data['alerts'][] = ['fail', t('El modo debug está activo: muestra detalles internos en los errores.')];
            }
            if (is_file($this->app->root() . '/' . Installer::KEY_FILE)) {
                $data['alerts'][] = ['fail', t('Existe storage/install.key tras la instalación: elimínalo.')];
            }
            // MySQL/MariaDB sin privilegio para triggers (ADR-0038): falta la protección extra de la BD.
            if ($this->db->driver()->name() === 'mysql' && (int) $this->db->scalar(
                "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND event_object_table = 'audit_logs'"
            ) < 2) {
                $data['alerts'][] = ['info', t('El servidor de base de datos no permitió crear los triggers que impiden modificar la auditoría. La cadena de hashes sigue detectando cualquier cambio; para la protección completa, activa log_bin_trust_function_creators o concede el privilegio TRIGGER y vuelve a crearlos.')];
            }
            foreach ($data['tasks'] as $task) {
                if ($task['status'] === 'error') {
                    $data['alerts'][] = ['warn', t('La tarea automática «{tarea}» falló: {error}', ['tarea' => t($task['label']), 'error' => $task['message']])];
                }
            }
            if ($drift !== []) {
                $data['alerts'][] = ['fail', t('Migraciones aplicadas que han sido modificadas: {lista}.', ['lista' => implode(', ', array_keys($drift))])];
            }
        }

        if ($canAudit) {
            $data['auditBroken'] = (new AuditTrail($this->db))->verify();
            if ($data['auditBroken'] !== null) {
                $data['alerts'][] = ['fail', t('La cadena de auditoría está rota en el registro #{id}: posible manipulación.', ['id' => $data['auditBroken']])];
            }
            $data['activity'] = $this->db->select(
                'SELECT a.action, a.entity_type, a.entity_id, a.ip_address, a.created_at, u.email AS actor
                   FROM audit_logs a
                   LEFT JOIN users u ON u.id = a.actor_id
                  ORDER BY a.id DESC
                  LIMIT 8'
            );
        }

        return $this->view->page($request, 'dashboard', t('Escritorio'), $data);
    }
}
