<?php
/**
 * KALYX CMS - Tabla de rutas del Core.
 */
declare(strict_types=1);

use Kalyx\Core\Edition;
use Kalyx\Core\Router\Router;
use Kalyx\Core\Security\Rbac;
use Kalyx\Admin\AuditController;
use Kalyx\Admin\AuthController;
use Kalyx\Admin\AuthenticateMiddleware;
use Kalyx\Admin\DashboardController;
use Kalyx\Admin\LayoutPartController;
use Kalyx\Admin\ThemeController;
use Kalyx\Admin\LayoutPartEditorController;
use Kalyx\Admin\PageController;
use Kalyx\Admin\MediaController;
use Kalyx\Admin\PageEditorController;
use Kalyx\Admin\SettingsController;
use Kalyx\Admin\UpdateController;
use Kalyx\Admin\UiController;
use Kalyx\Admin\ProfileController;
use Kalyx\Admin\MenuController;
use Kalyx\Admin\PageLayoutApiController;
use Kalyx\Admin\UserController;
use Kalyx\Installer\InstallerController;
use Kalyx\Core\Modules\ModuleRegistry;
use Kalyx\Site\SiteController;

defined('KALYX_ENTRY') || exit;

return static function (Router $router, ?ModuleRegistry $modules = null, ?\Kalyx\Core\Container $c = null): void {
    // Wizard de instalación (InstallGuardMiddleware lo desactiva tras instalar).
    $router->group('/install', static function (Router $r): void {
        $r->get('/', [InstallerController::class, 'welcome'], 'install');
        $r->post('/', [InstallerController::class, 'verifyKey']);
        $r->get('/database', [InstallerController::class, 'databaseForm'], 'install.database');
        $r->post('/database', [InstallerController::class, 'databaseSubmit']);
        $r->get('/admin', [InstallerController::class, 'adminForm'], 'install.admin');
        $r->post('/admin', [InstallerController::class, 'adminSubmit']);
        $r->get('/restore', [InstallerController::class, 'restoreForm'], 'install.restore');
        $r->post('/restore', [InstallerController::class, 'restoreInspect']);
        $r->post('/restore/confirm', [InstallerController::class, 'restoreConfirm']);
    });

    if (Edition::has('api')) { // ADR-0059: no en Community
        // API REST /api/v1 (v4, V4-e): token Bearer, sin sesión ni CSRF de sesión (ApiMiddleware).
        \Kalyx\Api\ApiCatalog::register($router);
    }

    // Acceso al panel (públicas).
    $router->get('/admin/login', [AuthController::class, 'showLogin'], 'admin.login');
    $router->post('/admin/login', [AuthController::class, 'login']);
    $router->post('/admin/logout', [AuthController::class, 'logout'], 'admin.logout');
    // Segundo paso del inicio de sesión (ADR-0049).
    $router->get('/admin/login/2fa', [AuthController::class, 'showMfa'], 'admin.login.2fa');
    $router->post('/admin/login/2fa', [AuthController::class, 'mfa']);
    // Recuperar el acceso por correo (ADR-0047): públicas, con CSRF de sesión.
    $router->get('/admin/password/forgot', [\Kalyx\Admin\PasswordController::class, 'showForgot'], 'admin.password.forgot');
    $router->post('/admin/password/forgot', [\Kalyx\Admin\PasswordController::class, 'forgot']);
    $router->get('/admin/password/reset', [\Kalyx\Admin\PasswordController::class, 'showReset'], 'admin.password.reset');
    $router->post('/admin/password/reset', [\Kalyx\Admin\PasswordController::class, 'reset']);
    $router->post('/admin/password/reset/open', [\Kalyx\Admin\PasswordController::class, 'open']);

    // Panel de administración: sesión obligatoria + permiso por ruta.
    $router->group('/admin', static function (Router $r): void {
        $r->get('/', [DashboardController::class, 'index'], 'admin.dashboard')->can('admin.access');

        $r->get('/users', [UserController::class, 'index'], 'admin.users')->can('user.manage');
        $r->get('/users/new', [UserController::class, 'create'], 'admin.users.create')->can('user.manage');
        $r->post('/users', [UserController::class, 'store'])->can('user.manage');
        $r->get('/users/{id:\d+}/edit', [UserController::class, 'edit'], 'admin.users.edit')->can('user.manage');
        $r->post('/users/{id:\d+}', [UserController::class, 'update'], 'admin.users.update')->can('user.manage');
        $r->post('/users/{id:\d+}/status', [UserController::class, 'status'], 'admin.users.status')->can('user.manage');

        $r->get('/audit', [AuditController::class, 'index'], 'admin.audit')->can('audit.view');

        // Ajustes del sistema: correo saliente (F11).
        // Mi perfil: idioma del panel de cada usuario (ADR-0042).
        $r->get('/profile', [ProfileController::class, 'show'], 'admin.profile')->can('admin.access');
        $r->post('/profile/locale', [ProfileController::class, 'saveLocale'])->can('admin.access');
        // Verificación en dos pasos de la propia cuenta (ADR-0049).
        $r->post('/profile/2fa/begin', [ProfileController::class, 'beginMfa'])->can('admin.access');
        $r->post('/profile/2fa/confirm', [ProfileController::class, 'confirmMfa'])->can('admin.access');
        $r->post('/profile/2fa/disable', [ProfileController::class, 'disableMfa'])->can('admin.access');
        $r->post('/profile/2fa/codes', [ProfileController::class, 'regenerateCodes'])->can('admin.access');
        if (Edition::has('api')) {
            // Tokens personales de la API (v4, V4-e1): con los permisos del propio usuario.
            $r->post('/profile/tokens', [\Kalyx\Admin\ApiController::class, 'createPersonal'])->can('admin.access');
            $r->post('/profile/tokens/{id:\d+}/revoke', [\Kalyx\Admin\ApiController::class, 'revokePersonal'])->can('admin.access');
            // Ajustes → API (v4, V4-e1): tokens de integración, todos los tokens, CORS y documentación.
            $r->get('/api', [\Kalyx\Admin\ApiController::class, 'index'], 'admin.api')->can('api.manage');
            $r->post('/api/tokens', [\Kalyx\Admin\ApiController::class, 'createIntegration'])->can('api.manage');
            $r->post('/api/tokens/{id:\d+}/revoke', [\Kalyx\Admin\ApiController::class, 'revoke'])->can('api.manage');
            $r->post('/api/cors', [\Kalyx\Admin\ApiController::class, 'saveCors'])->can('api.manage');
            // Webhooks salientes (V4-e2).
            $r->post('/api/webhooks', [\Kalyx\Admin\WebhookController::class, 'create'])->can('api.manage');
            $r->get('/api/webhooks/{id:\d+}', [\Kalyx\Admin\WebhookController::class, 'show'])->can('api.manage');
            $r->post('/api/webhooks/{id:\d+}', [\Kalyx\Admin\WebhookController::class, 'update'])->can('api.manage');
            $r->post('/api/webhooks/{id:\d+}/secret', [\Kalyx\Admin\WebhookController::class, 'rotate'])->can('api.manage');
            $r->post('/api/webhooks/{id:\d+}/ping', [\Kalyx\Admin\WebhookController::class, 'ping'])->can('api.manage');
            $r->post('/api/webhooks/{id:\d+}/delete', [\Kalyx\Admin\WebhookController::class, 'delete'])->can('api.manage');
            $r->post('/api/webhooks/{id:\d+}/deliveries/{delivery:\d+}/redeliver', [\Kalyx\Admin\WebhookController::class, 'redeliver'])->can('api.manage');
        }
        $r->post('/users/{id:\d+}/2fa/reset', [UserController::class, 'resetMfa'])->can('user.manage');
        $r->post('/settings/security', [SettingsController::class, 'saveSecurity'])->can('system.settings');
        // Copias de seguridad (ADR-0050).
        $r->get('/backups', [\Kalyx\Admin\BackupController::class, 'index'], 'admin.backups')->can('system.backup');
        $r->post('/backups', [\Kalyx\Admin\BackupController::class, 'start'])->can('system.backup');
        $r->post('/backups/keep', [\Kalyx\Admin\BackupController::class, 'saveKeep'])->can('system.backup');
        $r->post('/backups/jobs/{id:[a-f0-9]{16}}/step', [\Kalyx\Admin\BackupController::class, 'step'])->can('system.backup');
        $r->post('/backups/jobs/{id:[a-f0-9]{16}}/cancel', [\Kalyx\Admin\BackupController::class, 'cancel'])->can('system.backup');
        $r->get('/backups/restore', [\Kalyx\Admin\BackupController::class, 'restoreForm'], 'admin.backups.restore')->can('system.backup');
        $r->post('/backups/upload', [\Kalyx\Admin\BackupController::class, 'upload'])->can('system.backup');
        $r->post('/backups/restore/inspect', [\Kalyx\Admin\BackupController::class, 'inspect'])->can('system.backup');
        $r->post('/backups/restore', [\Kalyx\Admin\BackupController::class, 'restore'])->can('system.backup');
        $r->get('/backups/{name:kalyx-[a-z0-9-]+\.kxb}/download', [\Kalyx\Admin\BackupController::class, 'download'])->can('system.backup');
        $r->post('/backups/{name:kalyx-[a-z0-9-]+\.kxb}/delete', [\Kalyx\Admin\BackupController::class, 'delete'])->can('system.backup');
        $r->post('/settings/locale', [SettingsController::class, 'saveLocale'])->can('system.settings');
        $r->post('/settings/languages', [SettingsController::class, 'saveLanguages'])->can('system.settings');
        // Preferencias de interfaz por navegador: tema y barra lateral (ADR-0041).
        $r->post('/ui', [UiController::class, 'save'])->can('admin.access');
        // Menús (L4a, docs/diseno/menus.md).
        $r->get('/menus', [MenuController::class, 'index'], 'admin.menus')->can('menu.manage');
        $r->post('/menus', [MenuController::class, 'store'])->can('menu.manage');
        $r->get('/menus/{id:\d+}/edit', [MenuController::class, 'edit'])->can('menu.manage');
        // Selector del widget «Menú» en el editor visual: lo usa quien edita páginas.
        $r->get('/menus/options', [MenuController::class, 'options'])->can('page.edit');
        // Categorías de entradas y noticias para el widget «Entradas y noticias» (v5, V5-b).
        $r->get('/posts/categories/options', [\Kalyx\Admin\Post\PostOptionsController::class, 'categories'])->can('page.edit');
        $r->put('/menus/{id:\d+}', [MenuController::class, 'save'])->can('menu.manage');
        $r->post('/menus/{id:\d+}/delete', [MenuController::class, 'delete'])->can('menu.manage');
        $r->post('/menus/{id:\d+}/copy', [MenuController::class, 'copyForLocale'])->can('menu.manage');
        $r->post('/menus/{id:\d+}/link', [MenuController::class, 'link'])->can('menu.manage');
        $r->get('/update', [UpdateController::class, 'show'], 'admin.update')->can('admin.access');
        $r->post('/update', [UpdateController::class, 'run'])->can('system.update');
        $r->get('/settings', [SettingsController::class, 'index'], 'admin.settings')->can('system.settings');
        $r->post('/settings/profile', [SettingsController::class, 'saveProfile'])->can('system.settings');
        $r->post('/settings/address', [SettingsController::class, 'saveAddress'])->can('system.settings');
        $r->post('/settings/address/use', [SettingsController::class, 'useObservedAddress'])->can('system.settings');
        $r->post('/settings/https', [SettingsController::class, 'saveHttps'])->can('system.settings');
        $r->post('/settings/mail', [SettingsController::class, 'saveMail'])->can('system.settings');
        $r->post('/settings/mail/test', [SettingsController::class, 'testMail'])->can('system.settings');
        $r->post('/settings/privacy', [SettingsController::class, 'savePrivacy'])->can('system.settings');
        $r->post('/settings/modules', [SettingsController::class, 'saveModules'])->can('system.settings');
        // Conexiones de IA del núcleo (ADR-0045).
        $r->get('/ai', [\Kalyx\Admin\AiController::class, 'index'], 'admin.ai')->can('ai.configure');
        $r->post('/ai/connections', [\Kalyx\Admin\AiController::class, 'store'])->can('ai.configure');
        $r->post('/ai/connections/{id:\d+}', [\Kalyx\Admin\AiController::class, 'update'])->can('ai.configure');
        $r->post('/ai/connections/{id:\d+}/delete', [\Kalyx\Admin\AiController::class, 'delete'])->can('ai.configure');
        $r->post('/ai/connections/{id:\d+}/test', [\Kalyx\Admin\AiController::class, 'test'])->can('ai.configure');
        $r->post('/ai/uses/{use:[a-z][a-z0-9_]{1,49}}/limits', [\Kalyx\Admin\AiController::class, 'limits'])->can('ai.configure');
        // Base de conocimiento de los asistentes (v3, V3-b).
        // Asistentes de IA (v3, V3-c; ADR-0055): niveles, prueba en el panel y conversaciones.
        $r->get('/assistants', [\Kalyx\Admin\AgentController::class, 'index'], 'admin.assistants')->can('agent.configure');
        $r->post('/assistants/levels/{level:[1-3]}', [\Kalyx\Admin\AgentController::class, 'saveLevel'])->can('agent.configure');
        $r->post('/assistants/levels/{level:[1-3]}/test', [\Kalyx\Admin\AgentController::class, 'test'])->can('agent.configure');
        $r->get('/assistants/conversations', [\Kalyx\Admin\AgentController::class, 'conversations'], 'admin.assistants.conversations')->can('agent.conversations');
        $r->get('/assistants/conversations/{id:\d+}', [\Kalyx\Admin\AgentController::class, 'conversation'], 'admin.assistants.conversation')->can('agent.conversations');
        $r->post('/assistants/conversations/{id:\d+}/delete', [\Kalyx\Admin\AgentController::class, 'deleteConversation'])->can('agent.conversations');
        $r->post('/assistants/retention', [\Kalyx\Admin\AgentController::class, 'retention'])->can('agent.configure');
        $r->post('/assistants/levels/{level:[1-3]}/notify-test', [\Kalyx\Admin\AgentController::class, 'notifyTest'])->can('agent.configure');
        if (Edition::has('developer')) {
            // Agente de desarrollo, nivel 3 (V3-f1): acceso total y, además, solo el propietario de config/app.php.
            $r->get('/developer', [\Kalyx\Admin\DeveloperController::class, 'index'], 'admin.developer')->can('*');
            $r->post('/developer/verify', [\Kalyx\Admin\DeveloperController::class, 'verify'])->can('*');
            $r->post('/developer/close', [\Kalyx\Admin\DeveloperController::class, 'close'])->can('*');
            $r->post('/developer/projects', [\Kalyx\Admin\DeveloperController::class, 'create'])->can('*');
            $r->get('/developer/projects/{id:\d+}', [\Kalyx\Admin\DeveloperController::class, 'show'], 'admin.developer.project')->can('*');
            $r->post('/developer/projects/{id:\d+}/message', [\Kalyx\Admin\DeveloperController::class, 'message'])->can('*');
            $r->post('/developer/transcribe', [\Kalyx\Admin\DeveloperController::class, 'transcribe'])->can('*');
            $r->post('/developer/projects/{id:\d+}/files/delete', [\Kalyx\Admin\DeveloperController::class, 'deleteFile'])->can('*');
            $r->post('/developer/projects/{id:\d+}/approve', [\Kalyx\Admin\DeveloperController::class, 'approve'])->can('*');
            $r->post('/developer/projects/{id:\d+}/discard', [\Kalyx\Admin\DeveloperController::class, 'discard'])->can('*');
            $r->post('/developer/projects/{id:\d+}/module/check', [\Kalyx\Admin\DeveloperController::class, 'checkModule'])->can('*');
            $r->post('/developer/modules/uninstall', [\Kalyx\Admin\DeveloperController::class, 'uninstallModule'])->can('*');
            // Paquetes .kxpkg (V4-f): las mismas puertas que el agente (propietario + sesión 2FA).
            $r->post('/developer/projects/{id:\d+}/export', [\Kalyx\Admin\DeveloperPackageController::class, 'export'])->can('*');
            $r->post('/developer/packages/import', [\Kalyx\Admin\DeveloperPackageController::class, 'import'])->can('*');
            $r->post('/developer/packages/key', [\Kalyx\Admin\DeveloperPackageController::class, 'key'])->can('*');
            $r->post('/developer/packages/trust', [\Kalyx\Admin\DeveloperPackageController::class, 'trust'])->can('*');
            $r->post('/developer/packages/trust/{id:\d+}/delete', [\Kalyx\Admin\DeveloperPackageController::class, 'untrust'])->can('*');
            $r->post('/developer/catalog/refresh', [\Kalyx\Admin\DeveloperPackageController::class, 'refreshCatalog'])->can('*');
            $r->post('/developer/catalog/install', [\Kalyx\Admin\DeveloperPackageController::class, 'installFromCatalog'])->can('*');
        }
        if (Edition::has('google')) {
            // Google Workspace (v3, V3-d; R5, R20): conexión del sitio y sincronización de la agenda.
            $r->get('/google', [\Kalyx\Admin\GoogleController::class, 'index'], 'admin.google')->can('google.manage');
            $r->post('/google/settings', [\Kalyx\Admin\GoogleController::class, 'settings'])->can('google.manage');
            $r->get('/google/connect', [\Kalyx\Admin\GoogleController::class, 'connect'])->can('google.manage');
            $r->get('/google/callback', [\Kalyx\Admin\GoogleController::class, 'callback'])->can('google.manage');
            $r->post('/google/disconnect', [\Kalyx\Admin\GoogleController::class, 'disconnect'])->can('google.manage');
            $r->post('/google/retry', [\Kalyx\Admin\GoogleController::class, 'retry'])->can('google.manage');
        }
        if (Edition::has('agenda')) {
            $r->get('/agenda', [\Kalyx\Admin\AgendaController::class, 'index'], 'admin.agenda')->can('agenda.manage');
            $r->post('/agenda/settings', [\Kalyx\Admin\AgendaController::class, 'settings'])->can('agenda.manage');
            $r->post('/agenda/appointments/{id:\d+}/{status:done|cancelled}', [\Kalyx\Admin\AgendaController::class, 'status'])->can('agenda.manage');
        }
        $r->get('/assistants/knowledge', [\Kalyx\Admin\KnowledgeController::class, 'index'], 'admin.knowledge')->can('knowledge.manage');
        $r->post('/assistants/knowledge/collections', [\Kalyx\Admin\KnowledgeController::class, 'storeCollection'])->can('knowledge.manage');
        $r->post('/assistants/knowledge/collections/{id:\d+}', [\Kalyx\Admin\KnowledgeController::class, 'updateCollection'])->can('knowledge.manage');
        $r->post('/assistants/knowledge/collections/{id:\d+}/delete', [\Kalyx\Admin\KnowledgeController::class, 'deleteCollection'])->can('knowledge.manage');
        $r->get('/assistants/knowledge/collections/{id:\d+}', [\Kalyx\Admin\KnowledgeController::class, 'collection'], 'admin.knowledge.collection')->can('knowledge.manage');
        if (Edition::has('google')) {
            $r->post('/assistants/knowledge/collections/{id:\d+}/drive', [\Kalyx\Admin\KnowledgeController::class, 'driveImport'])->can('knowledge.manage');
            $r->post('/assistants/knowledge/documents/{id:\d+}/drive-refresh', [\Kalyx\Admin\KnowledgeController::class, 'driveRefresh'])->can('knowledge.manage');
        }
        $r->post('/assistants/knowledge/collections/{id:\d+}/text', [\Kalyx\Admin\KnowledgeController::class, 'storeText'])->can('knowledge.manage');
        $r->post('/assistants/knowledge/collections/{id:\d+}/uploads', [\Kalyx\Admin\KnowledgeController::class, 'startUpload'])->can('knowledge.manage');
        $r->post('/assistants/knowledge/uploads/{token:[a-f0-9]{64}}', [\Kalyx\Admin\KnowledgeController::class, 'uploadChunk'])->can('knowledge.manage');
        if (Edition::has('ai_convert')) {
            $r->post('/assistants/knowledge/uploads/{token:[a-f0-9]{64}}/ai', [\Kalyx\Admin\KnowledgeController::class, 'startAi'])->can('knowledge.manage');
            $r->post('/assistants/knowledge/uploads/{token:[a-f0-9]{64}}/ai/run', [\Kalyx\Admin\KnowledgeController::class, 'runAi'])->can('knowledge.manage');
        }
        $r->post('/assistants/knowledge/uploads/{token:[a-f0-9]{64}}/discard', [\Kalyx\Admin\KnowledgeController::class, 'discardUpload'])->can('knowledge.manage');
        $r->get('/assistants/knowledge/documents/{id:\d+}/status', [\Kalyx\Admin\KnowledgeController::class, 'documentStatus'])->can('knowledge.manage');
        $r->post('/assistants/knowledge/sources/{source:[a-z]+}/enable', [\Kalyx\Admin\KnowledgeController::class, 'enableSource'])->can('knowledge.manage');
        $r->post('/assistants/knowledge/embeddings/run', [\Kalyx\Admin\KnowledgeController::class, 'runEmbeddings'])->can('knowledge.manage');
        $r->post('/assistants/knowledge/embeddings/settings', [\Kalyx\Admin\KnowledgeController::class, 'embeddingSettings'])->can('knowledge.manage');
        $r->post('/assistants/knowledge/sources/sync', [\Kalyx\Admin\KnowledgeController::class, 'syncSources'])->can('knowledge.manage');
        $r->get('/assistants/knowledge/documents/{id:\d+}/original', [\Kalyx\Admin\KnowledgeController::class, 'downloadOriginal'])->can('knowledge.manage');
        $r->get('/assistants/knowledge/documents/{id:\d+}', [\Kalyx\Admin\KnowledgeController::class, 'document'], 'admin.knowledge.document')->can('knowledge.manage');
        $r->post('/assistants/knowledge/documents/{id:\d+}', [\Kalyx\Admin\KnowledgeController::class, 'updateDocument'])->can('knowledge.manage');
        $r->post('/assistants/knowledge/documents/{id:\d+}/retire', [\Kalyx\Admin\KnowledgeController::class, 'retire'])->can('knowledge.manage');
        $r->post('/assistants/knowledge/documents/{id:\d+}/restore', [\Kalyx\Admin\KnowledgeController::class, 'restore'])->can('knowledge.manage');
        $r->post('/assistants/knowledge/documents/{id:\d+}/delete', [\Kalyx\Admin\KnowledgeController::class, 'deleteDocument'])->can('knowledge.manage');
        $r->post('/settings/privacy/page', [SettingsController::class, 'createPolicy'])->can('system.settings');

        // Páginas (Layout Engine, L1). El editor JSON es solo para acceso total (ADR-0016).
        $r->get('/pages', [PageController::class, 'index'], 'admin.pages')->can('page.view');
        $r->get('/pages/new', [PageController::class, 'create'], 'admin.pages.create')->can('page.create');
        $r->post('/pages', [PageController::class, 'store'])->can('page.create');
        $r->get('/pages/{id:\d+}/edit', [PageController::class, 'edit'], 'admin.pages.edit')->can('page.view');
        $r->post('/pages/{id:\d+}/meta', [PageController::class, 'updateMeta'])->can('page.edit');
        $r->post('/pages/{id:\d+}/regions', [PageController::class, 'updateRegions'])->can('page.edit');
        $r->post('/pages/{id:\d+}/review', [PageController::class, 'review'])->can('page.edit');
        $r->post('/pages/{id:\d+}/withdraw', [PageController::class, 'withdraw'])->can('page.edit');
        $r->post('/pages/{id:\d+}/publish', [PageController::class, 'publish'])->can('page.publish');
        $r->post('/pages/{id:\d+}/unpublish', [PageController::class, 'unpublish'])->can('page.publish');
        $r->post('/pages/{id:\d+}/home', [PageController::class, 'makeHome'])->can('system.settings');
        $r->post('/pages/{id:\d+}/delete', [PageController::class, 'delete'])->can('page.delete');
        $r->post('/pages/{id:\d+}/translate', [PageController::class, 'translate'])->can('page.create');
        $r->get('/pages/{id:\d+}/revisions', [PageController::class, 'revisions'], 'admin.pages.revisions')->can('page.view');
        $r->post('/pages/{id:\d+}/revisions/{revision:\d+}/restore', [PageController::class, 'restore'])->can('page.edit');
        $r->get('/pages/{id:\d+}/preview', [PageController::class, 'preview'], 'admin.pages.preview')->can('page.view');
        $r->get('/pages/{id:\d+}/json', [PageController::class, 'json'], 'admin.pages.json')->can(Rbac::WILDCARD);
        $r->post('/pages/{id:\d+}/json', [PageController::class, 'saveJson'])->can(Rbac::WILDCARD);
        $r->get('/pages/{id:\d+}/layout', [PageLayoutApiController::class, 'show'], 'admin.pages.layout')->can('page.edit');
        $r->put('/pages/{id:\d+}/layout', [PageLayoutApiController::class, 'update'])->can('page.edit');
        // Editor visual (L2, ADR-0018): aplicación, marco del lienzo y vista previa sin guardar.
        $r->get('/pages/{id:\d+}/editor', [PageEditorController::class, 'editor'], 'admin.pages.editor')->can('page.edit');
        $r->get('/pages/{id:\d+}/editor/frame', [PageEditorController::class, 'frame'])->can('page.edit');
        $r->post('/pages/{id:\d+}/render', [PageEditorController::class, 'render'])->can('page.edit');

        // Partes reutilizables: cabeceras, pies y sidebars.
        $r->get('/layout', [LayoutPartController::class, 'index'], 'admin.layout')->can('layout.manage');
        $r->post('/layout/parts', [LayoutPartController::class, 'store'])->can('layout.manage');
        $r->post('/layout/typography', [LayoutPartController::class, 'typography'])->can('layout.manage');
        // Tema del sitio (v4, V4-b).
        $r->get('/layout/theme', [ThemeController::class, 'index'], 'admin.theme')->can('layout.manage');
        $r->post('/layout/theme/activate', [ThemeController::class, 'activate'])->can('layout.manage');
        $r->post('/layout/theme/save', [ThemeController::class, 'save'])->can('layout.manage');
        $r->post('/layout/theme/variables', [ThemeController::class, 'variables'])->can('layout.manage');
        $r->get('/layout/theme/sample', [ThemeController::class, 'sample'])->can('layout.manage');
        $r->get('/layout/theme/export', [ThemeController::class, 'export'])->can('layout.manage');
        $r->post('/layout/theme/import', [ThemeController::class, 'import'])->can('layout.manage');
        $r->post('/layout/theme/{id:\d+}/delete', [ThemeController::class, 'delete'])->can('layout.manage');
        $r->get('/layout/parts/{id:\d+}/edit', [LayoutPartController::class, 'edit'], 'admin.layout.edit')->can('layout.manage');
        $r->post('/layout/parts/{id:\d+}', [LayoutPartController::class, 'update'])->can('layout.manage');
        $r->post('/layout/parts/{id:\d+}/default', [LayoutPartController::class, 'makeDefault'])->can('layout.manage');
        $r->post('/layout/parts/{id:\d+}/undefault', [LayoutPartController::class, 'unsetDefault'])->can('layout.manage');
        $r->post('/layout/parts/{id:\d+}/copy', [LayoutPartController::class, 'copyForLocale'])->can('layout.manage');
        $r->post('/layout/parts/{id:\d+}/delete', [LayoutPartController::class, 'delete'])->can('layout.manage');
        // Biblioteca de medios (L3a, ADR-0025/0027).
        $r->get('/media', [MediaController::class, 'index'], 'admin.media')->can('media.upload');
        $r->get('/media/list', [MediaController::class, 'list'])->can('media.upload');
        $r->post('/media', [MediaController::class, 'upload'])->can('media.upload');
        $r->post('/media/uploads', [MediaController::class, 'startVideo'])->can('media.upload');
        $r->post('/media/uploads/{token:[a-f0-9]+}', [MediaController::class, 'videoChunk'])->can('media.upload');
        $r->get('/media/{id:\d+}/edit', [MediaController::class, 'edit'])->can('media.upload');
        $r->post('/media/{id:\d+}', [MediaController::class, 'update'])->can('media.upload');
        if (Edition::has('ocr')) {
            $r->post('/media/{id:\d+}/alt-ai', [MediaController::class, 'suggestAlt'])->can('media.upload');
        }
        $r->post('/media/{id:\d+}/delete', [MediaController::class, 'delete'])->can('media.delete');
        // Editor visual de partes (L2c, E4): el mismo editor que el de páginas.
        $r->get('/layout/parts/{id:\d+}/editor', [LayoutPartEditorController::class, 'editor'], 'admin.layout.editor')->can('layout.manage');
        $r->get('/layout/parts/{id:\d+}/editor/frame', [LayoutPartEditorController::class, 'frame'])->can('layout.manage');
        $r->post('/layout/parts/{id:\d+}/render', [LayoutPartEditorController::class, 'render'])->can('layout.manage');
        $r->get('/layout/parts/{id:\d+}/structure', [LayoutPartEditorController::class, 'show'], 'admin.layout.structure')->can('layout.manage');
        $r->put('/layout/parts/{id:\d+}/structure', [LayoutPartEditorController::class, 'update'])->can('layout.manage');
    }, [AuthenticateMiddleware::class]);

    // Módulos nativos (ADR-0031): sus rutas del panel (con sesión) y públicas, antes del sitio.
    $modules?->registerRoutes($router, [AuthenticateMiddleware::class], $c);

    // Área de cliente (v2, comercio C3) con los nombres de cada idioma (C8b): /cuenta/entrar,
    // /en/account/login… Solo con la tienda o las membresías activas; antes de las páginas.
    if ($c !== null && Edition::has('commerce')) {
        \Kalyx\Site\AccountRoutes::register($router, $c);
    }

    // Asistente del sitio (v3, V3-c): sin sesión ni CSRF de sesión; lo protege el token firmado
    // sin sesión (GuestFormToken) y los límites del nivel.
    $router->post('/assistant/message', [\Kalyx\Site\AssistantController::class, 'message'])->withoutSessionCsrf();
    $router->post('/assistant/rate', [\Kalyx\Site\AssistantController::class, 'rate'])->withoutSessionCsrf();
    $router->post('/assistant/action', [\Kalyx\Site\AssistantController::class, 'action'])->withoutSessionCsrf();
    if (Edition::has('voice')) {
        $router->post('/assistant/transcribe', [\Kalyx\Site\AssistantController::class, 'transcribe'])->withoutSessionCsrf(); // v4, V4-d2
    }
    if (Edition::has('google')) {
        // Vuelta de la autorización de Google (V3-d1): reenvía al panel, donde se valida con la sesión.
        $router->get('/google/oauth', [\Kalyx\Site\GoogleReturnController::class, 'oauth']);
    }

    // Buscadores (v5, V5-c): los slugs de página no llevan punto, así que no chocan con estas rutas.
    $router->get('/sitemap.xml', [\Kalyx\Site\SitemapController::class, 'sitemap']);
    $router->get('/robots.txt', [\Kalyx\Site\SitemapController::class, 'robots']);

    // Sitio público. Va al final: nunca puede tapar /admin ni /install (además, esos slugs están reservados).
    $router->get('/', [SiteController::class, 'home'], 'home');
    // Idiomas adicionales (ADR-0043): /en y /en/about. Un prefijo que no es un idioma activo
    // se trata como slug (/go) o da 404 (/xx/about).
    $router->get('/{lang:[a-z]{2}(?:-[a-z]{2})?}', [SiteController::class, 'localeHome'], 'home.locale');
    $router->get('/{lang:[a-z]{2}(?:-[a-z]{2})?}/{slug:[a-z0-9]+(?:-[a-z0-9]+)*}', [SiteController::class, 'localePage'], 'page.locale');
    $router->get('/{slug:[a-z0-9]+(?:-[a-z0-9]+)*}', [SiteController::class, 'show'], 'page');
};
