<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Application;
use Kalyx\Core\Config;
use Kalyx\Core\Database\Connection;
use Kalyx\Core\Database\DatabaseException;
use Kalyx\Core\Database\MigrationRunner;
use Kalyx\Core\Database\SchemaStatus;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Rbac;
use Kalyx\Core\Support\Logger;
use Kalyx\Domain\DatabaseSeeder;

defined('KALYX_ENTRY') || exit;

/**
 * «Actualizar la base de datos» desde el panel (ADR-0035): tras subir una versión nueva, aplica
 * las migraciones pendientes hasta SCHEMA_VERSION y los datos iniciales (idempotentes). Exige
 * system.update (solo el rol de acceso total) y CSRF, y queda auditado. Nunca es automático.
 */
final class UpdateController
{
    public function __construct(
        private readonly Connection $db,
        private readonly Config $config,
        private readonly MigrationRunner $runner,
        private readonly SchemaStatus $schema,
        private readonly AuditTrail $audit,
        private readonly Rbac $rbac,
        private readonly Logger $logger,
        private readonly AdminView $view,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
    ) {
    }

    public function show(Request $request): Response
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        return $this->view->page($request, 'system/update', t('Actualizar la base de datos'), [
            'pending' => $this->schema->pending(),
            'drift' => array_keys($this->runner->drift()),
            'target' => $this->schema->target(),
            'version' => Application::VERSION,
            'canUpdate' => $this->rbac->can((int) $user['id'], 'system.update'),
        ]);
    }

    public function run(Request $request): Response
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        if (!$this->rbac->can((int) $user['id'], 'system.update')) {
            $this->view->flash('fail', t('Solo un administrador con acceso total puede actualizar la base de datos.'));
            return Response::redirect($request->url('/admin/update'));
        }
        if (($drift = $this->runner->drift()) !== []) {
            $this->view->flash('fail', t('Hay migraciones ya aplicadas que han cambiado ({lista}). Revisa los archivos de la versión antes de actualizar.', ['lista' => implode(', ', array_keys($drift))]));
            return Response::redirect($request->url('/admin/update'));
        }
        $ip = $request->ip();
        $ua = $request->userAgent();
        try {
            $applied = $this->runner->migrate($this->schema->target());
            DatabaseSeeder::run($this->db, $this->profile->name());
        } catch (DatabaseException $e) {
            $incident = bin2hex(random_bytes(6));
            $this->logger->error('Actualización de la base de datos fallida', ['incident' => $incident, 'error' => $e->getMessage()]);
            $this->schema->forget();
            $this->audit->record((int) $user['id'], 'system.update_failed', 'schema', $this->schema->target(),
                ['error' => mb_substr($e->getMessage(), 0, 300)], $ip, $ua);
            $this->view->flash('fail', t('La actualización no se completó (referencia {ref}). El sitio sigue en mantenimiento; revisa el registro o ejecuta php kalyx migrate.', ['ref' => $incident]));
            return Response::redirect($request->url('/admin/update'));
        }
        $this->schema->forget();
        $this->audit->record((int) $user['id'], 'system.updated', 'schema', $this->schema->target(),
            ['applied' => $applied, 'version' => Application::VERSION], $ip, $ua);
        $this->view->flash('ok', $applied === []
            ? t('La base de datos ya estaba al día.')
            : t('Base de datos actualizada ({lista}). El sitio vuelve a estar disponible.', ['lista' => implode(', ', $applied)]));
        return Response::redirect($request->url('/admin'));
    }
}
