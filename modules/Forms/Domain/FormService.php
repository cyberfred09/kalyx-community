<?php
declare(strict_types=1);

namespace Modules\Forms\Domain;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;

defined('KALYX_ENTRY') || exit;

/**
 * Casos de uso de los formularios (ADR-0032): crear (desde una plantilla), guardar la
 * definición con versiones, duplicar, borrar y categorías. Todo auditado en la misma
 * transacción. Una definición nueva solo crea versión si la actual ya tiene respuestas.
 */
final class FormService
{
    /** Ajustes por defecto con los textos en el idioma actual (el del panel al crear el formulario). @return array<string, mixed> */
    public static function defaults(): array
    {
        $d = self::DEFAULT_SETTINGS;
        foreach (['submit_label', 'success_message', 'closed_message'] as $k) {
            $d[$k] = t($d[$k]);
        }
        return $d;
    }

    public const DEFAULT_SETTINGS = [
        'submit_label' => /* @t */ 'Enviar',
        'success_message' => /* @t */ 'Gracias, hemos recibido tu respuesta.',
        'closed_message' => /* @t */ 'Este formulario ya no admite respuestas.',
        'rate_per_hour' => 5,
        'closes_at' => '',
        'max_submissions' => 0,
        'notify_emails' => [],
        'copy_to_sender' => false,
        'retention_days' => 0,
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly FormRepository $forms,
        private readonly AuditTrail $audit,
    ) {
    }

    /** @param array<string, mixed> $actor */
    public function create(array $actor, string $name, string $template, ?int $categoryId, string $ip, string $ua): int
    {
        $name = self::name($name);
        $templates = FormTemplates::all();
        if ($name === '' || !isset($templates[$template])) {
            throw new FormException([$name === '' ? t('El nombre es obligatorio (máx. 120 caracteres).') : t('Plantilla no válida.')]);
        }
        $categoryId = $this->category($categoryId);
        $fields = FormFields::normalize(FormTemplates::withKeys($templates[$template][2]));
        return $this->db->transaction(function () use ($actor, $name, $categoryId, $fields, $template, $ip, $ua): int {
            $id = $this->forms->create($name, $categoryId, self::defaults(), (int) $actor['id']);
            $this->forms->addVersion($id, $fields, self::hash($fields), (int) $actor['id']);
            $this->audit->record((int) $actor['id'], 'form.created', 'form', (string) $id, ['name' => $name, 'template' => $template], $ip, $ua);
            return $id;
        });
    }

    /**
     * Guarda nombre, categoría, estado, ajustes y campos (bloqueo optimista por updated_at).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input name, category_id, status, settings, fields, revision
     * @return array{revision: string, version: int, new_version: bool}
     */
    public function save(array $actor, int $id, array $input, string $ip, string $ua): array
    {
        $name = self::name((string) ($input['name'] ?? ''));
        $status = (string) ($input['status'] ?? 'draft');
        $errors = [];
        if ($name === '') {
            $errors['name'] = t('El nombre es obligatorio (máx. 120 caracteres).');
        }
        if (!in_array($status, FormRepository::STATUSES, true)) {
            $errors['status'] = t('Estado no válido.');
        }
        try {
            $fields = FormFields::normalize($input['fields'] ?? null);
        } catch (FormException $e) {
            $errors += $e->errors();
            $fields = [];
        }
        try {
            $settings = self::settings($input['settings'] ?? []);
        } catch (FormException $e) {
            $errors += $e->errors();
            $settings = self::defaults();
        }
        if ($status === 'published' && !array_filter($fields, static fn (array $f): bool => FormFields::storesData($f['type']))) {
            $errors['status'] = t('Para publicarlo, añade al menos un campo que recoja datos.');
        }
        if ($errors !== []) {
            throw new FormException($errors);
        }
        $categoryId = $this->category(isset($input['category_id']) && $input['category_id'] !== '' ? (int) $input['category_id'] : null);
        $hash = self::hash($fields);

        return $this->db->transaction(function () use ($actor, $id, $input, $name, $categoryId, $status, $settings, $fields, $hash, $ip, $ua): array {
            $form = $this->forms->find($id, true) ?? throw new FormException([t('El formulario no existe.')], 404);
            if (!is_string($input['revision'] ?? null) || !hash_equals(self::revision($form), $input['revision'])) {
                throw new FormException([t('El formulario ha cambiado desde que lo abriste (otra persona o pestaña guardó antes). Recarga la página.')], 409);
            }
            $newVersion = false;
            if ($hash !== $form['fields_hash']) {
                if ($form['current_version_id'] !== null && !$this->forms->versionHasSubmissions($form['current_version_id'])) {
                    $this->forms->replaceVersion($form['current_version_id'], $fields, $hash);
                } else {
                    $this->forms->addVersion($id, $fields, $hash, (int) $actor['id']);
                    $newVersion = true;
                }
            }
            $this->forms->updateMeta($id, $name, $categoryId, $status, $settings, (int) $actor['id']);
            $diff = ['fields_hash' => $hash];
            foreach (['name' => $name, 'status' => $status, 'category_id' => $categoryId] as $k => $v) {
                if ($form[$k] !== $v) {
                    $diff[$k] = [$form[$k], $v];
                }
            }
            if ($newVersion) {
                $diff['new_version'] = true;
            }
            $this->audit->record((int) $actor['id'], 'form.updated', 'form', (string) $id, $diff, $ip, $ua);
            $fresh = $this->forms->find($id) ?? $form;
            return ['revision' => self::revision($fresh), 'version' => (int) $fresh['version'], 'new_version' => $newVersion];
        });
    }

    /** @param array<string, mixed> $actor */
    public function duplicate(array $actor, int $id, string $ip, string $ua): int
    {
        return $this->db->transaction(function () use ($actor, $id, $ip, $ua): int {
            $form = $this->forms->find($id) ?? throw new FormException([t('El formulario no existe.')], 404);
            $name = mb_substr($form['name'] . ' (copia)', 0, 120);
            $copy = $this->forms->create($name, $form['category_id'], $form['settings'], (int) $actor['id']);
            $fields = FormTemplates::withKeys(array_map(static function (array $f): array {
                unset($f['key']);
                return $f;
            }, $form['fields']));
            $this->forms->addVersion($copy, $fields, self::hash($fields), (int) $actor['id']);
            $this->audit->record((int) $actor['id'], 'form.created', 'form', (string) $copy, ['name' => $name, 'duplicated_from' => $id], $ip, $ua);
            return $copy;
        });
    }

    /** @param array<string, mixed> $actor */
    public function delete(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $form = $this->forms->find($id, true) ?? throw new FormException([t('El formulario no existe.')], 404);
            $count = $this->forms->countSubmissions($id);
            $this->forms->delete($id);
            $this->audit->record((int) $actor['id'], 'form.deleted', 'form', (string) $id, ['name' => $form['name'], 'submissions' => $count], $ip, $ua);
        });
    }

    /** @param array<string, mixed> $actor */
    public function saveCategory(array $actor, ?int $id, string $name, string $color, string $ip, string $ua): int
    {
        $name = self::name($name, 80);
        $color = strtolower(trim($color));
        if ($name === '' || !preg_match('/^#[0-9a-f]{6}$/', $color)) {
            throw new FormException([$name === '' ? t('La categoría necesita un nombre (máx. 80 caracteres).') : t('Color no válido.')]);
        }
        try {
            return $this->db->transaction(function () use ($actor, $id, $name, $color, $ip, $ua): int {
                if ($id !== null && !$this->forms->categoryExists($id)) {
                    throw new FormException([t('La categoría no existe.')], 404);
                }
                $saved = $this->forms->saveCategory($id, $name, $color);
                $this->audit->record((int) $actor['id'], $id === null ? 'form_category.created' : 'form_category.updated', 'form_category', (string) $saved,
                    ['name' => $name, 'color' => $color], $ip, $ua);
                return $saved;
            });
        } catch (\PDOException) {
            throw new FormException([t('Ya existe una categoría con ese nombre.')]);
        }
    }

    /** @param array<string, mixed> $actor */
    public function deleteCategory(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            if (!$this->forms->categoryExists($id)) {
                throw new FormException([t('La categoría no existe.')], 404);
            }
            $this->forms->deleteCategory($id); // los formularios quedan «sin categoría»
            $this->audit->record((int) $actor['id'], 'form_category.deleted', 'form_category', (string) $id, [], $ip, $ua);
        });
    }

    /**
     * @return array<string, mixed>
     * @throws FormException
     */
    public static function settings(mixed $in): array
    {
        $in = is_array($in) ? $in : [];
        $text = static fn (string $k, int $max): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_string($in[$k] ?? null) ? $in[$k] : (string) self::defaults()[$k])), 0, $max);
        $out = [
            'submit_label' => $text('submit_label', 60) ?: self::defaults()['submit_label'],
            'success_message' => $text('success_message', 500) ?: self::defaults()['success_message'],
            'closed_message' => $text('closed_message', 300) ?: self::defaults()['closed_message'],
            'rate_per_hour' => max(1, min(100, (int) ($in['rate_per_hour'] ?? 5))),
            'closes_at' => '',
            'max_submissions' => max(0, min(1_000_000, (int) ($in['max_submissions'] ?? 0))),
            'notify_emails' => [],
            'copy_to_sender' => (bool) ($in['copy_to_sender'] ?? false),
            'retention_days' => max(0, min(3650, (int) ($in['retention_days'] ?? 0))),
        ];
        // Avisos: hasta 5 direcciones (lista o texto separado por comas, puntos y comas o líneas).
        $emails = is_array($in['notify_emails'] ?? null) ? $in['notify_emails'] : preg_split('/[\s,;]+/', (string) ($in['notify_emails'] ?? ''));
        foreach (array_filter(array_map(static fn ($e): string => mb_strtolower(trim((string) $e)), $emails)) as $email) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
                throw new FormException(['settings.notify_emails' => t('Dirección de aviso no válida: {email}', ['email' => $email])]);
            }
            $out['notify_emails'][] = $email;
        }
        $out['notify_emails'] = array_values(array_unique($out['notify_emails']));
        if (count($out['notify_emails']) > 5) {
            throw new FormException(['settings.notify_emails' => t('Máximo 5 direcciones de aviso.')]);
        }
        $closes = is_string($in['closes_at'] ?? null) ? trim($in['closes_at']) : '';
        if ($closes !== '') {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $closes);
            if ($d === false || $d->format('Y-m-d\TH:i') !== $closes) {
                throw new FormException(['settings.closes_at' => t('Fecha de cierre no válida.')]);
            }
            $out['closes_at'] = $closes;
        }
        return $out;
    }

    /**
     * Revisión para el bloqueo optimista: hash del contenido guardado (datos generales, ajustes y
     * campos). Si otra persona guarda algo distinto, deja de coincidir.
     *
     * @param array<string, mixed> $form
     */
    public static function revision(array $form): string
    {
        return hash('sha256', json_encode([$form['name'], $form['category_id'], $form['status'], $form['settings'], $form['fields_hash'], $form['version']],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @param list<array<string, mixed>> $fields */
    public static function hash(array $fields): string
    {
        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function category(?int $id): ?int
    {
        if ($id === null || $id <= 0) {
            return null;
        }
        return $this->forms->categoryExists($id) ? $id : throw new FormException(['category_id' => t('La categoría no existe.')]);
    }

    private static function name(string $name, int $max = 120): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', mb_scrub(str_replace("\0", '', $name), 'UTF-8')));
        return mb_strlen($name) > $max ? '' : $name;
    }
}
