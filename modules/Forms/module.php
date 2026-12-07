<?php
/**
 * Módulo nativo «Formularios» (ADR-0031, ADR-0032; docs/diseno/formularios.md).
 * Manifiesto que carga Kalyx\Core\Modules\ModuleRegistry.
 */
declare(strict_types=1);

use Kalyx\Core\Config;
use Kalyx\Core\Container;
use Kalyx\Core\Router\Router;
use Modules\Forms\Admin\FormsController;
use Modules\Forms\Admin\ResponsesController;
use Modules\Forms\Domain\FormToken;
use Modules\Forms\Domain\SubmissionService;
use Modules\Forms\Site\SubmitController;
use Modules\Forms\Widget\FormWidget;

defined('KALYX_ENTRY') || exit;

return [
    'name' => 'forms',
    'label' => /* @t */ 'Formularios',

    'services' => static function (Container $c): void {
        $c->set(FormToken::class, static fn (Container $c): FormToken => FormToken::fromConfig((string) $c->get(Config::class)->get('app.key', '')));
    },

    'admin' => static function (Router $r): void {
        $r->get('/forms', [FormsController::class, 'index'], 'admin.forms')->can('form.view');
        $r->post('/forms', [FormsController::class, 'store'])->can('form.manage');
        $r->get('/forms/options', [FormsController::class, 'options'])->can('page.edit');
        $r->post('/forms/categories', [FormsController::class, 'saveCategory'])->can('form.manage');
        $r->post('/forms/categories/{id:\d+}', [FormsController::class, 'saveCategory'])->can('form.manage');
        $r->post('/forms/categories/{id:\d+}/delete', [FormsController::class, 'deleteCategory'])->can('form.manage');
        $r->get('/forms/{id:\d+}/edit', [FormsController::class, 'edit'])->can('form.manage');
        $r->put('/forms/{id:\d+}', [FormsController::class, 'save'])->can('form.manage');
        $r->post('/forms/{id:\d+}/preview', [FormsController::class, 'preview'])->can('form.manage');
        $r->post('/forms/{id:\d+}/duplicate', [FormsController::class, 'duplicate'])->can('form.manage');
        $r->post('/forms/{id:\d+}/delete', [FormsController::class, 'delete'])->can('form.manage');
        $r->get('/forms/{id:\d+}/responses', [ResponsesController::class, 'index'])->can('form.view');
        $r->get('/forms/{id:\d+}/summary', [ResponsesController::class, 'summary'])->can('form.view');
        $r->get('/forms/{id:\d+}/responses/{sid:\d+}', [ResponsesController::class, 'show'])->can('form.view');
        $r->post('/forms/{id:\d+}/responses/{sid:\d+}/status', [ResponsesController::class, 'status'])->can('form.view');
        $r->post('/forms/{id:\d+}/responses/{sid:\d+}/delete', [ResponsesController::class, 'delete'])->can('form.delete');
        $r->get('/forms/{id:\d+}/export', [ResponsesController::class, 'export'])->can('form.export');
    },

    'public' => static function (Router $r): void {
        // El token firmado del formulario sustituye al CSRF de sesión (el controlador lo valida).
        $r->post('/forms/{id:\d+}/enviar', [SubmitController::class, 'submit'])->withoutSessionCsrf();
    },

    'nav' => [
        ['label' => /* @t */ 'Formularios', 'path' => '/admin/forms', 'permission' => 'form.view', 'icon' => '✎'],
    ],

    // permiso => [descripción, roles a los que se concede por defecto] (F10)
    'permissions' => [
        'form.manage' => [/* @t */ 'Crear y editar formularios y sus categorías', ['publisher']],
        'form.view' => [/* @t */ 'Ver las respuestas de los formularios', ['publisher']],
        'form.export' => [/* @t */ 'Exportar respuestas a CSV', []],
        'form.delete' => [/* @t */ 'Borrar respuestas de formularios', []],
    ],

    'widgets' => static fn (Container $c): array => [$c->get(FormWidget::class)],

    // php kalyx forms:purge — retención de respuestas (F12); programarlo a diario con cron.
    'commands' => [
        'forms:purge' => ['Borra las respuestas más antiguas que la retención de cada formulario', static function (Container $c, array $options, callable $out): int {
            $done = $c->get(SubmissionService::class)->purge();
            $out($done === [] ? 'Nada que borrar.' : 'Borradas: ' . implode(', ', array_map(static fn (int $id, int $n): string => "formulario {$id}: {$n}", array_keys($done), $done)));
            return 0;
        }],
    ],
    // Planificador interno (ADR-0034): la retención se aplica sola, sin cron.
    'tasks' => [
        'forms.purge' => [/* @t */ 'Retención de respuestas de formularios', 86400, static function (Container $c): string {
            return 'Borradas: ' . array_sum($c->get(SubmissionService::class)->purge());
        }],
    ],
];
