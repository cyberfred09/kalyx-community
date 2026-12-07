<?php
declare(strict_types=1);

namespace Modules\Forms\Domain;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\RateLimiter;

defined('KALYX_ENTRY') || exit;

/**
 * Envío público de respuestas y su gestión en el panel (ADR-0032).
 *
 * El envío no abre sesión: lo protege el token firmado (FormToken), el campo trampa, el tiempo
 * mínimo y el límite por huella de IP y formulario. Se valida siempre contra la versión
 * guardada. Los envíos de visitantes no van a la auditoría (la inundarían); sí los borrados y
 * las exportaciones del panel.
 */
final class SubmissionService
{
    public const HONEYPOT = 'website';

    public function __construct(
        private readonly Connection $db,
        private readonly FormRepository $forms,
        private readonly FormToken $tokens,
        private readonly RateLimiter $limiter,
        private readonly AuditTrail $audit,
        private readonly ?FormNotifier $notifier = null,
        private readonly ?\Kalyx\Domain\Api\Webhooks $webhooks = null,
    ) {
    }

    /**
     * @param array<string, mixed> $input campos del formulario + _v (versión) y _t (token)
     * @return string mensaje de agradecimiento
     * @throws FormException 404/410 (no existe o cerrado), 403 (token), 429 (límite), 422 (campos)
     */
    public function submit(int $formId, array $input, string $ip, ?int $pageId = null, ?int $now = null, bool $skipRateLimit = false): string
    {
        $form = $this->forms->find($formId);
        if ($form === null || $form['status'] === 'draft') {
            throw new FormException(['_form' => t('Este formulario no existe.')], 404);
        }
        $closed = $this->closedReason($form, $now);
        if ($closed !== null) {
            throw new FormException(['_form' => $closed], 410);
        }
        $versionId = is_string($input['_v'] ?? null) && ctype_digit($input['_v']) ? (int) $input['_v'] : 0;
        $version = $versionId > 0 ? $this->forms->version($versionId) : null;
        if ($version === null || $version['form_id'] !== $formId) {
            throw new FormException(['_form' => t('El formulario ha cambiado. Recarga la página y vuelve a enviarlo.')], 403);
        }
        $check = $this->tokens->check(is_string($input['_t'] ?? null) ? $input['_t'] : '', $formId, $versionId, $now);
        if ($check === 'invalid' || $check === 'expired') {
            throw new FormException(['_form' => t('El formulario ha caducado. Recarga la página y vuelve a enviarlo.')], 403);
        }
        if ($check === 'too_fast') {
            throw new FormException(['_form' => t('Lo has enviado demasiado rápido. Espera un momento y vuelve a intentarlo.')], 422);
        }
        // Campo trampa relleno: un robot. Se responde como si todo fuera bien y no se guarda.
        if (($input[self::HONEYPOT] ?? '') !== '') {
            return (string) $form['settings']['success_message'];
        }
        $key = 'form:' . $formId . ':' . $this->tokens->fingerprint($ip, $formId);
        // $skipRateLimit: quien gestiona formularios con la sesión del panel abierta (pruebas).
        if (!$skipRateLimit && $this->limiter->tooManyAttempts($key, (int) $form['settings']['rate_per_hour'])) {
            throw new FormException(['_form' => t('Has enviado este formulario demasiadas veces. Inténtalo más tarde.')], 429);
        }
        $data = FormFields::validate($version['fields'], $input);
        $pageId = $pageId !== null && $this->db->scalar('SELECT 1 FROM pages WHERE id = ?', [$pageId]) !== null ? $pageId : null;
        $submissionId = $this->db->transaction(function () use ($formId, $versionId, $data, $pageId, $form): int {
            $id = $this->forms->addSubmission($formId, $versionId, $data, $pageId);
            // Webhook (V4-e2): solo qué formulario y qué respuesta; los datos, por la API.
            $this->webhooks?->emit('form.submitted', ['id' => $id, 'form_id' => $formId, 'form' => (string) $form['name'], 'resource' => '/api/v1/forms/' . $formId . '/submissions']);
            return $id;
        });
        if (!$skipRateLimit) {
            $this->limiter->hit($key, 3600);
        }
        $this->notifier?->submitted($form, $version['fields'], $data, $submissionId);
        return (string) $form['settings']['success_message'];
    }

    /** Motivo por el que no admite respuestas (cerrado, fecha pasada, cupo lleno) o null. */
    public function closedReason(array $form, ?int $now = null): ?string
    {
        $message = (string) ($form['settings']['closed_message'] ?? t(FormService::DEFAULT_SETTINGS['closed_message']));
        if ($form['status'] === 'closed') {
            return $message;
        }
        $closes = (string) ($form['settings']['closes_at'] ?? '');
        if ($closes !== '' && ($d = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $closes)) !== false && ($now ?? time()) >= $d->getTimestamp()) {
            return $message;
        }
        $max = (int) ($form['settings']['max_submissions'] ?? 0);
        if ($max > 0 && $this->forms->countSubmissions((int) $form['id']) >= $max) {
            return $message;
        }
        return null;
    }

    public function setStatus(int $formId, int $id, string $status): void
    {
        if (!in_array($status, FormRepository::SUBMISSION_STATUSES, true)) {
            throw new FormException([t('Estado no válido.')]);
        }
        if ($this->forms->submission($formId, $id) === null) {
            throw new FormException([t('La respuesta no existe.')], 404);
        }
        $this->forms->setSubmissionStatus($id, $status);
    }

    /**
     * Retención (F12): borra las respuestas más antiguas que los días configurados en cada
     * formulario (o solo en $formId). Auditado como acción del sistema cuando borra algo.
     *
     * @return array<int, int> formulario => respuestas borradas
     */
    public function purge(?int $formId = null): array
    {
        $done = [];
        foreach ($this->forms->retentionPolicies($formId) as $id => $days) {
            $deleted = $this->forms->deleteOlderThan($id, $days);
            if ($deleted > 0) {
                $done[$id] = $deleted;
                $this->audit->record(null, 'form.purged', 'form', (string) $id, ['deleted' => $deleted, 'retention_days' => $days], '127.0.0.1', 'kalyx');
            }
        }
        return $done;
    }

    /** Borrado de una respuesta (derecho de supresión), auditado. @param array<string, mixed> $actor */
    public function delete(array $actor, int $formId, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $formId, $id, $ip, $ua): void {
            if ($this->forms->submission($formId, $id) === null) {
                throw new FormException([t('La respuesta no existe.')], 404);
            }
            $this->forms->deleteSubmission($id);
            $this->audit->record((int) $actor['id'], 'form_submission.deleted', 'form', (string) $formId, ['submission_id' => $id], $ip, $ua);
        });
    }
}
