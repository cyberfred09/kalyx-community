<?php
declare(strict_types=1);

namespace Kalyx\Domain\User;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Modules\ModuleRegistry;
use Kalyx\Core\Security\Rbac;

defined('KALYX_ENTRY') || exit;

/**
 * Roles y permisos nativos de KALYX. Idempotente: puede ejecutarse varias veces
 * (ignora los duplicados en los dos motores) para añadir permisos nuevos en futuras versiones.
 * Solo añade: nunca quita permisos que un administrador haya asignado a mano.
 */
final class RbacSeeder
{
    /** @var array<string, array{0: string, 1: string}> permiso => [módulo, descripción] */
    public const PERMISSIONS = [
        Rbac::WILDCARD     => ['system', /* @t */ 'Acceso total a cualquier acción'],
        'admin.access'     => ['system', /* @t */ 'Entrar al panel de administración'],
        'page.view'        => ['page', /* @t */ 'Ver páginas en el panel (incluidos borradores)'],
        'page.create'      => ['page', /* @t */ 'Crear páginas'],
        'page.edit'        => ['page', /* @t */ 'Editar contenido y layout de páginas'],
        'page.publish'     => ['page', /* @t */ 'Publicar y despublicar páginas'],
        'page.delete'      => ['page', /* @t */ 'Eliminar páginas'],
        'media.upload'     => ['media', /* @t */ 'Subir imágenes, vídeos y archivos'],
        'media.delete'     => ['media', /* @t */ 'Eliminar archivos multimedia'],
        'menu.manage'      => ['menu', /* @t */ 'Gestionar menús y secciones'],
        'layout.manage'    => ['layout', /* @t */ 'Gestionar cabeceras, pies y sidebars reutilizables'],
        'user.manage'      => ['user', /* @t */ 'Gestionar usuarios y roles'],
        'system.settings'  => ['system', /* @t */ 'Configuración general del sistema'],
        'ai.configure'     => ['system', /* @t */ 'Configurar las conexiones de IA (claves, modelos y usos)'],
        'knowledge.manage' => ['system', /* @t */ 'Gestionar la base de conocimiento de los asistentes de IA'],
        'agent.configure'  => ['system', /* @t */ 'Configurar los asistentes de IA (niveles, herramientas y límites)'],
        'agent.conversations' => ['system', /* @t */ 'Leer y borrar las conversaciones de los asistentes de IA (datos personales)'],
        'google.manage' => ['system', /* @t */ 'Conectar el sitio con Google (Calendar, Drive y Gmail) y gestionar sus permisos'],
        'agenda.manage' => ['system', /* @t */ 'Gestionar la agenda interna: horario y citas (datos personales)'],
        'system.update'    => ['system', /* @t */ 'Actualizar la base de datos tras subir una versión'],
        'system.backup'    => ['system', /* @t */ 'Crear, descargar y borrar copias de seguridad'],
        'audit.view'       => ['system', /* @t */ 'Consultar el registro de auditoría'],
        'api.manage'       => ['system', /* @t */ 'Gestionar la API REST: tokens de integración, revocar cualquier token y orígenes CORS'],
    ];

    /** @var array<string, array{0: string, 1: string, 2: list<string>}> slug => [nombre, descripción, permisos] */
    public const ROLES = [
        'reader' => [/* @t */ 'Reader', /* @t */ 'Lectura de contenido en el panel', [
            'admin.access', 'page.view',
        ]],
        'content-editor' => [/* @t */ 'Content Editor', /* @t */ 'Crea y edita contenido sin publicarlo', [
            'admin.access', 'page.view', 'page.create', 'page.edit', 'media.upload',
        ]],
        'publisher' => [/* @t */ 'Publisher', /* @t */ 'Edita, publica y organiza el contenido', [
            'admin.access', 'page.view', 'page.create', 'page.edit', 'page.publish', 'page.delete',
            'media.upload', 'media.delete', 'menu.manage', 'layout.manage',
        ]],
        'full-access' => [/* @t */ 'Full Access', /* @t */ 'Acceso total al sistema', [Rbac::WILDCARD]],
        // Clientes de la tienda (ADR-0051): sin ningún permiso. Rbac::can() los rechaza siempre.
        Rbac::CUSTOMER_ROLE => [/* @t */ 'Cliente', /* @t */ 'Compra en la tienda y gestiona su cuenta en el sitio; sin acceso al panel', []],
    ];

    public static function run(Connection $db, ?ModuleRegistry $modules = null): void
    {
        $modules ??= ModuleRegistry::load(KALYX_ROOT . '/modules');
        $db->transaction(static function (Connection $db) use ($modules): void {
            $ignore = static fn (string $column): string => ' ' . $db->driver()->onConflictIgnore([$column]);
            foreach (self::PERMISSIONS as $name => [$module, $description]) {
                $db->execute(
                    'INSERT INTO permissions (name, module, description) VALUES (?, ?, ?)' . $ignore('name'),
                    [$name, $module, $description]
                );
            }
            foreach (self::ROLES as $slug => [$name, $description, $permissions]) {
                $db->execute(
                    'INSERT INTO roles (name, slug, description) VALUES (?, ?, ?)' . $ignore('slug'),
                    [$name, $slug, $description]
                );
                foreach ($permissions as $permission) {
                    $db->execute(
                        'INSERT INTO role_permissions (role_id, permission_id)
                         SELECT r.id, p.id FROM roles r, permissions p WHERE r.slug = ? AND p.name = ?' . $ignore('role_id'),
                        [$slug, $permission]
                    );
                }
            }
            // Permisos de los módulos (ADR-0031): se crean y se conceden a sus roles por defecto.
            // Después de los roles: en una instalación nueva, antes no existirían.
            foreach ($modules->permissions() as $name => [$module, $description, $roles]) {
                $db->execute('INSERT INTO permissions (name, module, description) VALUES (?, ?, ?)' . $ignore('name'),
                    [$name, $module, $description]);
                foreach ($roles as $slug) {
                    if ($slug === Rbac::CUSTOMER_ROLE) {
                        continue; // un módulo nunca concede permisos a los clientes
                    }
                    $db->execute('INSERT INTO role_permissions (role_id, permission_id)
                         SELECT r.id, p.id FROM roles r, permissions p WHERE r.slug = ? AND p.name = ?' . $ignore('role_id'), [$slug, $name]);
                }
            }
        });
    }
}
