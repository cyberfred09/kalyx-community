<?php
declare(strict_types=1);

namespace Modules\Forms\Admin;

use Kalyx\Admin\AdminView;
use Kalyx\Admin\AuthenticateMiddleware;
use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\Csrf;
use Kalyx\Core\Security\Rbac;
use Modules\Forms\Domain\FormException;
use Modules\Forms\Domain\FormFields;
use Modules\Forms\Domain\FormRenderer;
use Modules\Forms\Domain\FormRepository;
use Modules\Forms\Domain\FormService;
use Modules\Forms\Domain\FormTemplates;

defined('KALYX_ENTRY') || exit;

/**
 * Área de administración de formularios (F8): listado, categorías, crear desde plantilla,
 * constructor (guardar por JSON con bloqueo optimista y vista previa), duplicar y borrar.
 */
final class FormsController
{
    private const TEMPLATES = KALYX_ROOT . '/modules/Forms/templates';

    public function __construct(
        private readonly AdminView $view,
        private readonly FormRepository $forms,
        private readonly FormService $service,
        private readonly Rbac $rbac,
        private readonly Csrf $csrf,
    ) {
    }

    public function index(Request $request): Response
    {
        $category = (string) $request->query('category', '');
        $categoryId = ctype_digit($category) ? (int) $category : null;
        return $this->view->page($request, 'index', t('Formularios'), [
            'forms' => $this->forms->all($categoryId),
            'categories' => $this->forms->categories(),
            'category' => $categoryId,
            'templates' => FormTemplates::all(),
            'canManage' => $this->can($request, 'form.manage'),
        ], 200, self::TEMPLATES);
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->service->create($this->actor($request), (string) $request->input('name', ''), (string) $request->input('template', 'blank'),
                ctype_digit((string) $request->input('category_id', '')) ? (int) $request->input('category_id') : null, $request->ip(), $request->userAgent());
        } catch (FormException $e) {
            return $this->back($request, '/admin/forms', $e);
        }
        $this->view->flash('ok', t('Formulario creado. Añade o ajusta sus campos y publícalo cuando esté listo.'));
        return Response::redirect($request->url("/admin/forms/{$id}/edit"));
    }

    public function edit(Request $request): Response
    {
        $form = $this->target($request);
        return $this->view->page($request, 'edit', $form['name'], [
            'form' => $form,
            'config' => [
                'save' => $request->url("/admin/forms/{$form['id']}"),
                'preview' => $request->url("/admin/forms/{$form['id']}/preview"),
                'csrf' => $this->csrf->token(),
                'form' => ['name' => $form['name'], 'category_id' => $form['category_id'], 'status' => $form['status'], 'settings' => $form['settings'],
                    'fields' => $form['fields'], 'revision' => FormService::revision($form), 'version' => $form['version']],
                'categories' => $this->forms->categories(),
                'types' => array_map(static fn (array $t): string => t($t[0]), FormFields::TYPES),
                'standard' => FormTemplates::standard(),
                'maxDataFields' => FormFields::MAX_DATA_FIELDS,
                'submissions' => $this->forms->countSubmissions($form['id']),
            ],
        ], 200, self::TEMPLATES);
    }

    public function save(Request $request): Response
    {
        $form = $this->target($request);
        $input = json_decode($request->body(), true);
        if (!is_array($input)) {
            return self::json(['error' => t('Petición no válida.')], 422);
        }
        try {
            $result = $this->service->save($this->actor($request), $form['id'], $input, $request->ip(), $request->userAgent());
        } catch (FormException $e) {
            return self::json(['error' => $e->getMessage(), 'errors' => (object) $e->errors()], $e->status());
        }
        return self::json(['ok' => true] + $result);
    }

    public function preview(Request $request): Response
    {
        $form = $this->target($request);
        $input = json_decode($request->body(), true);
        try {
            $fields = FormFields::normalize(is_array($input) ? ($input['fields'] ?? []) : []);
            $settings = FormService::settings(is_array($input) ? ($input['settings'] ?? []) : []);
        } catch (FormException $e) {
            return self::json(['html' => '', 'errors' => (object) $e->errors()]);
        }
        $name = is_array($input) && is_string($input['name'] ?? null) ? $input['name'] : $form['name'];
        return self::json(['html' => FormRenderer::render(['id' => $form['id'], 'name' => $name, 'fields' => $fields, 'settings' => $settings], ['preview' => true, 'title' => true]), 'errors' => (object) []]);
    }

    public function duplicate(Request $request): Response
    {
        $form = $this->target($request);
        $copy = $this->service->duplicate($this->actor($request), $form['id'], $request->ip(), $request->userAgent());
        $this->view->flash('ok', t('Formulario duplicado (sin respuestas).'));
        return Response::redirect($request->url("/admin/forms/{$copy}/edit"));
    }

    public function delete(Request $request): Response
    {
        $form = $this->target($request);
        $this->service->delete($this->actor($request), $form['id'], $request->ip(), $request->userAgent());
        $this->view->flash('ok', t('Formulario «{nombre}» eliminado, con sus respuestas.', ['nombre' => $form['name']]));
        return Response::redirect($request->url('/admin/forms'));
    }

    /** Formularios publicados para el widget del editor (permiso page.edit). */
    public function options(Request $request): Response
    {
        $all = $this->can($request, 'form.view');
        return self::json(['items' => $all
            ? array_map(static fn (array $f): array => ['id' => $f['id'], 'name' => $f['name'] . ($f['status'] === 'published' ? '' : ' (' . ($f['status'] === 'draft' ? 'borrador' : 'cerrado') . ')')], $this->forms->all())
            : $this->forms->published()]);
    }

    public function saveCategory(Request $request): Response
    {
        $id = (string) $request->attribute('id', '');
        try {
            $this->service->saveCategory($this->actor($request), ctype_digit($id) ? (int) $id : null, (string) $request->input('name', ''),
                (string) $request->input('color', '#64748b'), $request->ip(), $request->userAgent());
        } catch (FormException $e) {
            return $this->back($request, '/admin/forms', $e);
        }
        $this->view->flash('ok', t('Categoría guardada.'));
        return Response::redirect($request->url('/admin/forms'));
    }

    public function deleteCategory(Request $request): Response
    {
        $id = (string) $request->attribute('id', '');
        try {
            $this->service->deleteCategory($this->actor($request), (int) $id, $request->ip(), $request->userAgent());
        } catch (FormException $e) {
            return $this->back($request, '/admin/forms', $e);
        }
        $this->view->flash('ok', t('Categoría eliminada: sus formularios quedan sin categoría.'));
        return Response::redirect($request->url('/admin/forms'));
    }

    // ------------------------------------------------------------ Apoyo

    /** @return array<string, mixed> */
    private function target(Request $request): array
    {
        $id = (string) $request->attribute('id', '');
        $form = ctype_digit($id) && strlen($id) <= 9 ? $this->forms->find((int) $id) : null;
        return $form ?? throw new HttpException(404);
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }

    private function can(Request $request, string $permission): bool
    {
        return $this->rbac->can((int) ($this->actor($request)['id'] ?? 0), $permission);
    }

    private function back(Request $request, string $path, FormException $e): Response
    {
        foreach ($e->errors() as $message) {
            $this->view->flash('fail', $message);
        }
        return Response::redirect($request->url($path));
    }

    private static function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status)->withHeader('Cache-Control', 'no-store, max-age=0');
    }
}
