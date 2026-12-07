<?php
/**
 * KALYX CMS - Servicios del dominio que el autowiring no puede deducir solo
 * (interfaces y objetos con configuración). El Core no conoce el dominio: este
 * archivo lo carga Application, igual que app/routes.php.
 */
declare(strict_types=1);

use Kalyx\Core\Container;
use Kalyx\Core\Mail\Mailer;
use Kalyx\Domain\Site\MailSettings;
use Kalyx\Core\Modules\ModuleRegistry;
use Kalyx\Domain\Layout\LayoutPartRepository;
use Kalyx\Domain\Layout\PartProvider;
use Kalyx\Domain\Layout\MediaProvider;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;
use Kalyx\Domain\Media\MediaRepository;
use Kalyx\Domain\Media\MediaStorage;
use Kalyx\Core\Application;
use Kalyx\Core\Scheduler\Scheduler;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Core\Security\Session;
use Kalyx\Domain\Media\VideoUploadService;

defined('KALYX_ENTRY') || exit;

return static function (Container $c): void {
    // Token de formularios públicos sin sesión (área de cliente, asistente del sitio).
    $c->set(\Kalyx\Core\Security\GuestFormToken::class, static fn (Container $c): \Kalyx\Core\Security\GuestFormToken
        => \Kalyx\Core\Security\GuestFormToken::fromConfig((string) $c->get(\Kalyx\Core\Config::class)->get('app.key', '')));
    // Widgets del núcleo y los que aportan los módulos (ADR-0031).
    $c->set(WidgetRegistry::class, static function (Container $c): WidgetRegistry {
        $registry = WidgetRegistry::withDefaults();
        // Widgets del núcleo que necesitan la BD (L4b).
        $registry->register($c->get(\Kalyx\Domain\Layout\Widget\MenuWidget::class));
        $registry->register($c->get(\Kalyx\Domain\Layout\Widget\LanguageSwitcherWidget::class));
        $registry->register($c->get(\Kalyx\Domain\Layout\Widget\ContactInfoWidget::class));
        $registry->register($c->get(\Kalyx\Domain\Layout\Widget\BreadcrumbsWidget::class));
        if (\Kalyx\Core\Edition::has('commerce')) {
            // «Mi cuenta» (área de cliente del comercio): no en Community (ADR-0059).
            $registry->register($c->get(\Kalyx\Domain\Layout\Widget\AccountMenuWidget::class));
        }
        $registry->register($c->get(\Kalyx\Domain\Layout\Widget\AssistantWidget::class)); // v3, V3-c
        $registry->register($c->get(\Kalyx\Domain\Layout\Widget\ColorSchemeWidget::class)); // v4, V4-b2
        foreach ($c->get(ModuleRegistry::class)->widgets($c) as $widget) {
            $registry->register($widget);
        }
        return $registry;
    });
    // Webhooks (V4-e2): direcciones públicas por HTTPS más los orígenes internos de config/app.php.
    $c->set(\Kalyx\Domain\Api\WebhookSender::class, static fn (Container $c): \Kalyx\Domain\Api\WebhookSender => new \Kalyx\Domain\Api\WebhookSender(
        array_values(array_filter(array_map(static fn (mixed $o): string => strtolower(rtrim(trim((string) $o), '/')), (array) $c->get(\Kalyx\Core\Config::class)->get('app.api.webhook_origins', []))))));
    // Conexiones de IA del núcleo (ADR-0045), con su cliente HTTPS de destinos fijos (y el Ollama
    // propio del archivo de configuración, V3-a).
    $c->set(\Kalyx\Domain\Ai\AiService::class, static fn (Container $c): \Kalyx\Domain\Ai\AiService => new \Kalyx\Domain\Ai\AiService(
        $c->get(\Kalyx\Core\Database\Connection::class), $c->get(\Kalyx\Core\Security\Crypto::class), $c->get(\Kalyx\Core\Security\AuditTrail::class),
        $c->get(\Kalyx\Domain\Site\SiteSettings::class), $c->get(ModuleRegistry::class),
        // Con circuit breaker por proveedor (V4-e2): si uno cae, se falla al momento sin esperar.
        new \Kalyx\Core\Http\GuardedHttpsClient(new \Kalyx\Core\Http\HttpsClient(\Kalyx\Domain\Ai\AiCatalog::hosts(), array_filter([\Kalyx\Domain\Ai\AiCatalog::ollamaOrigin($c->get(\Kalyx\Core\Config::class)->get('app.ai.ollama_url'))])),
            $c->get(\Kalyx\Core\Http\CircuitBreaker::class), 'ai'),
        $c->get(\Kalyx\Core\Security\RateLimiter::class), \Kalyx\Domain\Ai\AiCatalog::ollamaOrigin($c->get(\Kalyx\Core\Config::class)->get('app.ai.ollama_url')),
    ));
    // Google Workspace (V3-d1): conexión con su cliente HTTPS de destinos fijos y la agenda
    // sincronizada con Google Calendar (AgendaSync; enlazada a mano porque es opcional).
    $c->set(\Kalyx\Domain\Google\GoogleConnection::class, static fn (Container $c): \Kalyx\Domain\Google\GoogleConnection => new \Kalyx\Domain\Google\GoogleConnection(
        $c->get(\Kalyx\Core\Database\Connection::class), $c->get(\Kalyx\Core\Security\Crypto::class), $c->get(\Kalyx\Core\Security\AuditTrail::class)));
    // Gmail como envío del correo del sitio (V3-d2): MailSettings lo usa si está activo.
    $c->set(\Kalyx\Domain\Google\GmailMailer::class, static fn (Container $c): \Kalyx\Domain\Google\GmailMailer => new \Kalyx\Domain\Google\GmailMailer(
        $c->get(\Kalyx\Domain\Google\GoogleConnection::class), static fn (): string => $c->get(\Kalyx\Domain\Site\MailSettings::class)->load()['from_name']));
    $c->set(\Kalyx\Domain\Site\MailSettings::class, static fn (Container $c): \Kalyx\Domain\Site\MailSettings => new \Kalyx\Domain\Site\MailSettings(
        $c->get(\Kalyx\Core\Database\Connection::class), $c->get(\Kalyx\Domain\Site\SiteSettings::class), $c->get(\Kalyx\Core\Security\Crypto::class),
        $c->get(\Kalyx\Core\Security\AuditTrail::class), $c->get(\Kalyx\Core\Config::class),
        \Kalyx\Core\Edition::has('google') ? $c->get(\Kalyx\Domain\Google\GmailMailer::class) : null));
    $c->set(\Kalyx\Domain\Agenda\Agenda::class, static fn (Container $c): \Kalyx\Domain\Agenda\Agenda => new \Kalyx\Domain\Agenda\Agenda(
        $c->get(\Kalyx\Core\Database\Connection::class), $c->get(\Kalyx\Domain\Site\SiteSettings::class), $c->get(\Kalyx\Core\Security\AuditTrail::class),
        $c->get(\Kalyx\Domain\Google\GoogleCalendar::class)));
    // Tickets desde el asistente de nivel 2 (V3-e2): sin el módulo «Tickets», ninguno; el módulo
    // la sustituye por la suya en sus servicios (se registran después de estos).
    $c->set(\Kalyx\Domain\Agent\TicketDesk::class, static fn (): \Kalyx\Domain\Agent\TicketDesk => new \Kalyx\Domain\Agent\NullTicketDesk());
    // Agente de desarrollo, nivel 3 (V3-f1): taller fuera de public/ y copia previa con el servicio de copias.
    $c->set(\Kalyx\Domain\Agent\Developer\DeveloperWorkspace::class, static fn (Container $c): \Kalyx\Domain\Agent\Developer\DeveloperWorkspace =>
        new \Kalyx\Domain\Agent\Developer\DeveloperWorkspace($c->get(\Kalyx\Core\Application::class)->root() . '/storage/agent/workspace'));
    $c->set(\Kalyx\Domain\Agent\Developer\DeveloperBackup::class, static fn (Container $c): \Kalyx\Domain\Agent\Developer\DeveloperBackup =>
        $c->get(\Kalyx\Domain\Agent\Developer\ServiceDeveloperBackup::class));
    // Módulos PHP del agente (V3-f2): proceso aislado (php de consola opcional en ai.php_cli),
    // propuesta contra lo instalado e instalación firmada con app.key en storage/modules/Custom.
    $c->set(\Kalyx\Domain\Agent\Developer\Module\IsolatedPhp::class, static fn (Container $c): \Kalyx\Domain\Agent\Developer\Module\IsolatedPhp =>
        new \Kalyx\Domain\Agent\Developer\Module\IsolatedPhp($c->get(\Kalyx\Core\Application::class)->root(),
            is_string($bin = $c->get(\Kalyx\Core\Config::class)->get('app.ai.php_cli')) ? $bin : null));
    $c->set(\Kalyx\Domain\Agent\Developer\Module\ModuleProposal::class, static fn (Container $c): \Kalyx\Domain\Agent\Developer\Module\ModuleProposal =>
        new \Kalyx\Domain\Agent\Developer\Module\ModuleProposal($c->get(\Kalyx\Domain\Agent\Developer\DeveloperWorkspace::class),
            $c->get(\Kalyx\Domain\Agent\Developer\Module\IsolatedPhp::class), $c->get(\Kalyx\Core\Application::class)->root()));
    $c->set(\Kalyx\Domain\Agent\Developer\Module\ModuleInstaller::class, static fn (Container $c): \Kalyx\Domain\Agent\Developer\Module\ModuleInstaller =>
        new \Kalyx\Domain\Agent\Developer\Module\ModuleInstaller($c->get(\Kalyx\Core\Database\Connection::class),
            $c->get(\Kalyx\Domain\Agent\Developer\Module\IsolatedPhp::class), $c->get(\Kalyx\Domain\Site\SiteSettings::class),
            $c->get(\Kalyx\Core\Security\AuditTrail::class), $c->get(\Kalyx\Core\Application::class)->root(),
            (string) $c->get(\Kalyx\Core\Config::class)->get('app.key', '')));
    // Catálogo de la comunidad (V4-f2): solo con ai.package_catalog en config/app.php.
    $c->set(\Kalyx\Domain\Agent\Developer\Package\PackageCatalog::class, static fn (Container $c): \Kalyx\Domain\Agent\Developer\Package\PackageCatalog =>
        new \Kalyx\Domain\Agent\Developer\Package\PackageCatalog((string) $c->get(\Kalyx\Core\Config::class)->get('app.ai.package_catalog', ''),
            $c->get(\Kalyx\Core\Application::class)->root() . '/storage/cache/package-catalog.json', $c->get(\Kalyx\Domain\Agent\Developer\Package\Packages::class)));
    $c->set(\Kalyx\Domain\Agent\Developer\DeveloperAgent::class, static fn (Container $c): \Kalyx\Domain\Agent\Developer\DeveloperAgent => new \Kalyx\Domain\Agent\Developer\DeveloperAgent(
        $c->get(\Kalyx\Domain\Ai\AiService::class), $c->get(\Kalyx\Domain\Agent\Developer\DeveloperWorkspace::class), $c->get(\Kalyx\Domain\Agent\Developer\DeveloperProposal::class),
        $c->get(\Kalyx\Domain\Layout\Widget\WidgetRegistry::class), $c->get(\Kalyx\Domain\Layout\LayoutPartRepository::class), $c->get(\Kalyx\Domain\Page\PageRepository::class),
        $c->get(\Kalyx\Domain\Page\PageService::class), $c->get(\Kalyx\Domain\Layout\LayoutValidator::class), $c->get(\Kalyx\Domain\Site\SiteProfile::class),
        $c->get(\Kalyx\Core\Application::class)->root() . '/docs/diseno/layout-engine.md', $c->get(\Kalyx\Domain\Agent\Developer\Module\ModuleProposal::class)));
    // Avisos del asistente al departamento (V3-c2): correo y Telegram, con su propio cliente de destino fijo.
    $c->set(\Kalyx\Domain\Agent\AgentNotifier::class, static fn (Container $c): \Kalyx\Domain\Agent\AgentNotifier => new \Kalyx\Domain\Agent\AgentNotifier(
        $c->get(Mailer::class), $c->get(\Kalyx\Core\Security\Crypto::class)));
    // Base de conocimiento de los agentes (v3, V3-b): subidas por trozos en storage/app/knowledge.
    $c->set(\Kalyx\Domain\Knowledge\KnowledgeUploads::class, static fn (Container $c): \Kalyx\Domain\Knowledge\KnowledgeUploads => new \Kalyx\Domain\Knowledge\KnowledgeUploads(
        $c->get(\Kalyx\Domain\Knowledge\KnowledgeBase::class), $c->get(Application::class)->root() . '/storage/app/knowledge',
        $c->get(\Kalyx\Domain\Knowledge\KnowledgeOriginals::class)));
    // Originales de la base de conocimiento (V3-b2): privados en storage/app/knowledge/{uuid}.
    $c->set(\Kalyx\Domain\Knowledge\KnowledgeOriginals::class, static fn (Container $c): \Kalyx\Domain\Knowledge\KnowledgeOriginals => new \Kalyx\Domain\Knowledge\KnowledgeOriginals(
        $c->get(\Kalyx\Core\Database\Connection::class), $c->get(\Kalyx\Core\Security\AuditTrail::class),
        $c->get(\Kalyx\Domain\Media\VideoUploadService::class), $c->get(Application::class)->root() . '/storage/app/knowledge'));
    $c->set(PartProvider::class, static fn (Container $c): PartProvider => $c->get(LayoutPartRepository::class));
    // Rutas públicas del comercio traducidas por idioma (v2, C8b). Solo se reservan las de las
    // funciones activas: catálogo (tienda), tienda (carrito, pedido, cuenta) y membresías.
    $c->set(\Kalyx\Domain\Site\PublicRoutes::class, static fn (Container $c): \Kalyx\Domain\Site\PublicRoutes => new \Kalyx\Domain\Site\PublicRoutes(
        $c->get(\Kalyx\Domain\Site\SiteSettings::class), $c->get(\Kalyx\Domain\Site\SiteLanguages::class), $c->get(\Kalyx\Core\Security\AuditTrail::class),
        static function () use ($c): array {
            $m = $c->get(ModuleRegistry::class);
            return array_values(array_unique([
                ...($m->isActive('catalog') ? ['shop'] : []),
                ...($m->isActive('shop') ? ['shop', 'cart', 'checkout', 'account'] : []),
                ...($m->isActive('membership') ? ['memberships', 'account'] : []),
                ...($m->isActive('tickets') ? ['account'] : []),
                ...($m->isActive('blog') ? ['blog'] : []),
                ...($m->isActive('news') ? ['news'] : []),
            ]));
        },
    ));
    // Requisitos para activar módulos (v2, comercio C2): cada comprobación devuelve lo que falta.
    $c->set(\Kalyx\Core\Modules\ModuleRequirements::class, static function (Container $c): \Kalyx\Core\Modules\ModuleRequirements {
        $r = new \Kalyx\Core\Modules\ModuleRequirements($c->get(ModuleRegistry::class));
        $r->check('site.commerce_data', static fn (): array => array_map(
            static fn (string $gap): string => t('completar en Datos del sitio {dato}', ['dato' => $gap]),
            $c->get(\Kalyx\Domain\Site\SiteProfile::class)->commerceGaps()
        ));
        // SMTP o Gmail (V3-d2): los dos son un correo saliente fiable; el del servidor no.
        $r->check('mail.smtp', static fn (): array => in_array($c->get(MailSettings::class)->method(), ['smtp', 'gmail'], true) ? [] : [t('configurar el correo saliente (SMTP o Gmail)')]);
        $r->check('site.url', static fn (): array => $c->get(\Kalyx\Domain\Site\SiteIdentity::class)->url() !== null ? [] : [t('configurar la dirección del sitio')]);
        // HTTPS forzado; la excepción para pruebas solo se puede poner en el archivo de configuración.
        $r->check('site.https', static fn (): array => $c->get(\Kalyx\Domain\Site\SiteIdentity::class)->forceHttps()
            || $c->get(\Kalyx\Core\Config::class)->get('shop.allow_insecure', false) === true ? [] : [t('activar «Forzar HTTPS» en la dirección del sitio')]);
        return $r;
    });
    // Correo saliente con los ajustes SMTP actuales (ADR-0030).
    $c->set(Mailer::class, static fn (Container $c): Mailer => $c->get(MailSettings::class)->mailer());
    $c->set(MediaProvider::class, static fn (Container $c): MediaProvider => $c->get(MediaRepository::class));
    $c->set(MediaStorage::class, static fn (Container $c): MediaStorage => MediaStorage::forRoot($c->get(Application::class)->root()));
    // Tareas periódicas sin cron (ADR-0034): las del núcleo y las de los módulos.
    $c->set(Scheduler::class, static function (Container $c): Scheduler {
        $root = $c->get(Application::class)->root();
        $s = new Scheduler($root . '/storage/cache/scheduler.json');
        $s->add('media.uploads', /* @t */ 'Subidas de vídeo abandonadas', 86400,
            static fn (): string => 'Eliminadas: ' . $c->get(VideoUploadService::class)->purgeExpired());
        $s->add('knowledge.uploads', /* @t */ 'Subidas a la base de conocimiento abandonadas', 86400,
            static fn (): string => 'Eliminadas: ' . $c->get(\Kalyx\Domain\Knowledge\KnowledgeUploads::class)->purgeExpired()
                . ' · conversiones sin terminar: ' . $c->get(\Kalyx\Domain\Knowledge\KnowledgeBase::class)->failStale()
                . ' · originales sin documento: ' . $c->get(\Kalyx\Domain\Knowledge\KnowledgeOriginals::class)->purgeOrphans());
        $s->add('knowledge.sources', /* @t */ 'Base de conocimiento: fuentes automáticas', 3600,
            static function () use ($c): string {
                $parts = [];
                foreach ($c->get(\Kalyx\Domain\Knowledge\KnowledgeSources::class)->sync() as $source => $st) {
                    $parts[] = "{$source}: +{$st['added']} ~{$st['updated']} -{$st['removed']}";
                }
                return $parts === [] ? 'Sin fuentes activadas' : implode(' · ', $parts);
            });
        $s->add('knowledge.embeddings', /* @t */ 'Base de conocimiento: búsqueda por significado', 900,
            static function () use ($c): string {
                $r = $c->get(\Kalyx\Domain\Knowledge\KnowledgeEmbeddings::class)->run(500);
                return "Calculados: {$r['done']} · pendientes: {$r['pending']}" . ($r['error'] !== null ? ' · ' . $r['error'] : '');
            });
        $s->add('agent.conversations', /* @t */ 'Conversaciones de los asistentes caducadas', 86400,
            static fn (): string => 'Eliminadas: ' . $c->get(\Kalyx\Domain\Agent\AgentConversations::class)->purge());
        if (\Kalyx\Core\Edition::has('agenda')) {
            $s->add('agenda.appointments', /* @t */ 'Citas pasadas de la agenda', 86400,
                static fn (): string => 'Eliminadas: ' . $c->get(\Kalyx\Domain\Agenda\Agenda::class)->purge());
        }
        if (\Kalyx\Core\Edition::has('google')) {
            $s->add('google.sync', /* @t */ 'Google Calendar: citas pendientes de sincronizar', 300,
                static function () use ($c): string {
                    $r = $c->get(\Kalyx\Domain\Google\GoogleCalendar::class)->syncPending();
                    return "Sincronizadas: {$r['ok']} · pendientes: {$r['pending']} · con error: {$r['failed']}";
                });
            $s->add('google.drive', /* @t */ 'Google Drive: actualizar los documentos importados', 86400,
                static function () use ($c): string {
                    $r = $c->get(\Kalyx\Domain\Google\GoogleDrive::class)->refreshAll();
                    return "Actualizados: {$r['updated']} · sin cambios: {$r['unchanged']} · con error: {$r['failed']}";
                });
        }
        $s->add('system.sessions', /* @t */ 'Sesiones caducadas', 86400,
            static fn (): string => 'Eliminadas: ' . Session::purgeFiles($root . '/storage/sessions', 86400));
        $s->add('system.ratelimit', /* @t */ 'Contadores del limitador de intentos', 86400,
            static fn (): string => 'Eliminados: ' . $c->get(RateLimiter::class)->purgeExpired());
        $s->add('system.backups', /* @t */ 'Copias de seguridad a medias', 86400,
            static fn (): string => 'Eliminadas: ' . $c->get(\Kalyx\Domain\Backup\BackupService::class)->purgeStale());
        $s->add('system.password_resets', /* @t */ 'Enlaces de recuperación caducados', 86400,
            static fn (): string => 'Eliminados: ' . $c->get(\Kalyx\Domain\User\PasswordReset::class)->purgeExpired());
        $s->add('system.email_verifications', /* @t */ 'Enlaces de verificación del correo caducados', 86400,
            static fn (): string => 'Eliminados: ' . $c->get(\Kalyx\Domain\Customer\EmailVerification::class)->purgeExpired());
        if (\Kalyx\Core\Edition::has('api')) {
            // Webhooks (V4-e2): reintentos (con cron, cada minuto; sin él, tras las visitas) y limpieza.
            $s->add('webhooks.deliver', /* @t */ 'Webhooks: envíos pendientes y reintentos', 60,
                static function () use ($c): string {
                    $r = $c->get(\Kalyx\Domain\Api\Webhooks::class)->deliverDue(100, 60.0);
                    return "Entregados: {$r['delivered']} · reintentos: {$r['retry']} · fallidos: {$r['failed']} · aplazados: {$r['postponed']}";
                });
            $s->add('webhooks.purge', /* @t */ 'Webhooks: entregas antiguas', 86400,
                static fn (): string => 'Eliminadas: ' . $c->get(\Kalyx\Domain\Api\Webhooks::class)->purge());
        }
        $s->add('system.circuits', /* @t */ 'Estados del circuit breaker', 86400,
            static fn (): string => 'Eliminados: ' . $c->get(\Kalyx\Core\Http\CircuitBreaker::class)->purgeStale());
        foreach ($c->get(ModuleRegistry::class)->tasks() as $name => [$label, $every, $run]) {
            $s->add($name, $label, $every, static fn (): string => (string) $run($c));
        }
        return $s;
    });
};
