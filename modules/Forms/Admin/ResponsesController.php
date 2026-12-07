<?php
declare(strict_types=1);

namespace Modules\Forms\Admin;

use Kalyx\Admin\AdminView;
use Kalyx\Admin\AuthenticateMiddleware;
use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Rbac;
use Modules\Forms\Domain\CsvExporter;
use Modules\Forms\Domain\FormException;
use Modules\Forms\Domain\FormFields;
use Modules\Forms\Domain\FormRepository;
use Modules\Forms\Domain\SubmissionService;

defined('KALYX_ENTRY') || exit;

/** Respuestas de un formulario (F8, F9): listado con filtros, detalle, estado, borrado y CSV. */
final class ResponsesController
{
    private const TEMPLATES = KALYX_ROOT . '/modules/Forms/templates';
    private const PER_PAGE = 50;

    public function __construct(
        private readonly AdminView $view,
        private readonly FormRepository $forms,
        private readonly SubmissionService $submissions,
        private readonly AuditTrail $audit,
        private readonly Rbac $rbac,
    ) {
    }

    public function index(Request $request): Response
    {
        $form = $this->target($request);
        $this->submissions->purge($form['id']); // retención (F12): también la aplica forms:purge (cron)
        $filters = self::filters($request);
        $page = max(1, (int) $request->query('page', '1'));
        $result = $this->forms->submissions($form['id'], $filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        return $this->view->page($request, 'responses', t('Respuestas · {nombre}', ['nombre' => $form['name']]), [
            'crumbs' => [[(string) $form['name'], '/admin/forms/' . (int) $form['id'] . '/edit']],
            'form' => $form,
            'columns' => self::columns($form, $this->forms->versions($form['id'])),
            'items' => $result['items'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'filters' => $filters,
            'canExport' => $this->can($request, 'form.export'),
            'canDelete' => $this->can($request, 'form.delete'),
        ], 200, self::TEMPLATES);
    }

    /** Resumen por campo de las respuestas filtradas (F8). */
    public function summary(Request $request): Response
    {
        $form = $this->target($request);
        $this->submissions->purge($form['id']);
        $filters = self::filters($request);
        $total = $this->forms->submissions($form['id'], $filters, 1, 0)['total'];
        $summaries = [];
        foreach (self::columns($form, $this->forms->versions($form['id'])) as $field) {
            $summaries[] = ['field' => $field] + $this->forms->summary($form['id'], $field, $filters);
        }
        return $this->view->page($request, 'summary', t('Resumen · {nombre}', ['nombre' => $form['name']]), [
            'crumbs' => [[(string) $form['name'], '/admin/forms/' . (int) $form['id'] . '/edit'], [t('Respuestas'), '/admin/forms/' . (int) $form['id'] . '/responses']],
            'form' => $form, 'filters' => $filters, 'total' => $total, 'summaries' => $summaries,
        ], 200, self::TEMPLATES);
    }

    public function show(Request $request): Response
    {
        $form = $this->target($request);
        $item = $this->submission($request, $form);
        if ($item['status'] === 'new') {
            $this->submissions->setStatus($form['id'], $item['id'], 'read');
            $item['status'] = 'read';
        }
        $version = $this->forms->version($item['version_id']);
        return $this->view->page($request, 'response', t('Respuesta #{id}', ['id' => $item['id']]), [
            'crumbs' => [[(string) $form['name'], '/admin/forms/' . (int) $form['id'] . '/edit'], [t('Respuestas'), '/admin/forms/' . (int) $form['id'] . '/responses']],
            'form' => $form,
            'item' => $item,
            'fields' => $version['fields'] ?? [],
            'version' => $version['version'] ?? 0,
            'canDelete' => $this->can($request, 'form.delete'),
        ], 200, self::TEMPLATES);
    }

    public function status(Request $request): Response
    {
        $form = $this->target($request);
        $item = $this->submission($request, $form);
        try {
            $this->submissions->setStatus($form['id'], $item['id'], (string) $request->input('status', ''));
        } catch (FormException $e) {
            $this->view->flash('fail', $e->getMessage());
        }
        return Response::redirect($request->url("/admin/forms/{$form['id']}/responses/{$item['id']}"));
    }

    public function delete(Request $request): Response
    {
        $form = $this->target($request);
        $item = $this->submission($request, $form);
        $this->submissions->delete((array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE), $form['id'], $item['id'], $request->ip(), $request->userAgent());
        $this->view->flash('ok', t('Respuesta #{id} eliminada.', ['id' => $item['id']]));
        return Response::redirect($request->url("/admin/forms/{$form['id']}/responses"));
    }

    /** CSV de lo filtrado (form.export), auditado: son datos personales. */
    public function export(Request $request): Response
    {
        $form = $this->target($request);
        $filters = self::filters($request);
        $items = $this->forms->submissions($form['id'], $filters, 0, 0)['items'];
        $csv = CsvExporter::export($form, $this->forms->versions($form['id']), $items, (string) $request->query('sep', ';'));
        $actor = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        $this->audit->record((int) $actor['id'], 'form.exported', 'form', (string) $form['id'], ['rows' => count($items), 'filters' => array_filter($filters)], $request->ip(), $request->userAgent());
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $form['name']))), '-') ?: 'formulario';
        return (new Response($csv, 200))
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $slug . '-' . date('Ymd-His') . '.csv"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Columnas del listado: campos con datos de la versión actual y después los retirados.
     *
     * @param array<string, mixed> $form
     * @param list<array<string, mixed>> $versions
     * @return list<array<string, mixed>>
     */
    private static function columns(array $form, array $versions): array
    {
        $out = [];
        foreach ([$form['fields'], ...array_reverse(array_column($versions, 'fields'))] as $i => $fields) {
            foreach ($fields as $f) {
                if (FormFields::storesData($f['type']) && !isset($out[$f['key']])) {
                    $out[$f['key']] = $f + ['retired' => $i > 0];
                }
            }
        }
        return array_values($out);
    }

    /** @return array{status: string, from: string, to: string, q: string} */
    private static function filters(Request $request): array
    {
        $date = static fn (string $v): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
        $status = (string) $request->query('status', '');
        return [
            'status' => in_array($status, FormRepository::SUBMISSION_STATUSES, true) ? $status : '',
            'from' => $date((string) $request->query('from', '')),
            'to' => $date((string) $request->query('to', '')),
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 100),
        ];
    }

    /** @return array<string, mixed> */
    private function target(Request $request): array
    {
        $id = (string) $request->attribute('id', '');
        $form = ctype_digit($id) && strlen($id) <= 9 ? $this->forms->find((int) $id) : null;
        return $form ?? throw new HttpException(404);
    }

    /** @param array<string, mixed> $form @return array<string, mixed> */
    private function submission(Request $request, array $form): array
    {
        $sid = (string) $request->attribute('sid', '');
        $item = ctype_digit($sid) && strlen($sid) <= 18 ? $this->forms->submission($form['id'], (int) $sid) : null;
        return $item ?? throw new HttpException(404);
    }

    private function can(Request $request, string $permission): bool
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        return $this->rbac->can((int) ($user['id'] ?? 0), $permission);
    }
}
