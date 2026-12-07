<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Core\Security\Rbac;
use Kalyx\Domain\Ai\AiException;
use Kalyx\Domain\Ai\Ocr;
use Kalyx\Domain\Media\DocumentInspector;
use Kalyx\Domain\Media\MediaException;
use Kalyx\Domain\Media\MediaRepository;
use Kalyx\Domain\Media\MediaService;
use Kalyx\Domain\Media\MediaStorage;
use Kalyx\Domain\Media\VideoUploadService;
use Kalyx\Domain\Site\Locale;

defined('KALYX_ENTRY') || exit;

/**
 * Biblioteca de medios (L3a, ADR-0025/0027). Permisos de ruta: media.upload (ver, subir,
 * editar) y media.delete (borrar).
 *
 *   GET  /admin/media                 biblioteca (HTML; búsqueda y filtro por tipo)
 *   GET  /admin/media/list            JSON para el selector del editor: {items, total, page, pages}
 *                                     (?q, ?kind, ?page; o ?ids=1,2 para medios concretos)
 *   POST /admin/media                 subida (multipart, campo "file"; varios en el formulario sin JS)
 *                                     → JSON 201 {media, duplicate} si se pide JSON; si no, redirección
 *   GET  /admin/media/{id}/edit       ficha: vista previa, texto alternativo, título, usos y borrar
 *   POST /admin/media/{id}            guardar texto alternativo y título
 *   POST /admin/media/{id}/delete     borrar (409 con la lista de usos si está en uso)
 *   POST /admin/media/uploads         vídeo por trozos: JSON {name, bytes} → 201 {token, chunk_bytes}
 *   POST /admin/media/uploads/{token} trozo (cuerpo binario, cabecera X-Upload-Offset)
 *                                     → 200 {received, expected} · con el último, 201 {media, duplicate}
 */
final class MediaController
{
    private const ALT_AI_PER_HOUR = 60;
    public const UPLOADS_PER_WINDOW = 60;
    public const UPLOAD_WINDOW = 600;
    private const PER_PAGE = 40;
    private const KIND_LABELS = ['' => /* @t */ 'Todos', 'image' => /* @t */ 'Imágenes', 'gif' => /* @t */ 'GIF animados', 'video' => /* @t */ 'Vídeos', 'document' => /* @t */ 'Documentos'];

    public function __construct(
        private readonly AdminView $view,
        private readonly MediaRepository $media,
        private readonly MediaService $service,
        private readonly RateLimiter $limiter,
        private readonly Rbac $rbac,
        private readonly VideoUploadService $videos,
        private readonly ?Ocr $ocr, // sin OCR en Community (ADR-0059)
        private readonly MediaStorage $storage,
        private readonly Locale $locale,
        private readonly AuditTrail $audit,
    ) {
    }

    public function index(Request $request): Response
    {
        [$filters, $page] = self::filters($request);
        $result = $this->media->search($filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $ids = array_column($result['items'], 'id');
        return $this->view->page($request, 'media/index', t('Medios'), [
            'items' => $result['items'],
            'usage' => $this->media->usageCounts($ids),
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'filters' => $filters,
            'kinds' => array_map('t', self::KIND_LABELS),
            'maxMb' => MediaService::MAX_IMAGE_BYTES >> 20,
            'videoMb' => VideoUploadService::MAX_BYTES >> 20,
            'documentMb' => DocumentInspector::MAX_BYTES >> 20,
        ]);
    }

    public function list(Request $request): Response
    {
        // ?ids=1,2,3: datos de medios concretos (miniaturas de lo ya elegido en el editor).
        $ids = (string) $request->query('ids', '');
        if ($ids !== '') {
            $list = preg_match('/^\d{1,18}(,\d{1,18}){0,99}$/', $ids) ? array_map('intval', explode(',', $ids)) : [];
            $items = array_map(fn (array $m): array => $this->publicView($request, $m), $this->media->byIds($list));
            return self::json(['items' => $items, 'total' => count($items), 'page' => 1, 'pages' => 1]);
        }
        [$filters, $page] = self::filters($request);
        $result = $this->media->search($filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        return self::json([
            'items' => array_map(fn (array $m): array => $this->publicView($request, $m), $result['items']),
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
        ]);
    }

    public function upload(Request $request): Response
    {
        $json = $request->wantsJson();
        $files = self::uploadedFiles($request->files()['file'] ?? null);
        if ($files === []) {
            return $this->fail($request, $json, [t('No se ha recibido ningún archivo (o supera el tamaño que admite el servidor).')], 400);
        }
        $actor = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        $key = 'media-upload:' . (int) ($actor['id'] ?? 0);
        $done = [];
        $errors = [];
        foreach ($files as $file) {
            if ($this->limiter->tooManyAttempts($key, self::UPLOADS_PER_WINDOW)) {
                $errors[] = t('Demasiadas subidas seguidas. Espera unos minutos.');
                if ($json) {
                    return self::json(['error' => end($errors)], 429)->withHeader('Retry-After', (string) max(1, $this->limiter->availableIn($key)));
                }
                break;
            }
            $this->limiter->hit($key, self::UPLOAD_WINDOW);
            try {
                $bytes = self::readUpload($file);
                $result = $this->service->upload($actor, $bytes, (string) $file['name'], $request->ip(), $request->userAgent());
                $done[] = $result;
            } catch (MediaException $e) {
                if ($json) {
                    return self::json(['error' => $e->getMessage()], $e->status());
                }
                $errors[] = ($file['name'] !== '' ? "«{$file['name']}»: " : '') . $e->getMessage();
            }
        }
        if ($json) {
            $first = $done[0];
            return self::json(['media' => $this->publicView($request, $first['media']), 'duplicate' => $first['duplicate']], $first['duplicate'] ? 200 : 201);
        }
        if ($done !== []) {
            $dups = count(array_filter($done, static fn (array $d): bool => $d['duplicate']));
            $this->view->flash('ok', t('{n, plural, one {Archivo subido.} other {{n} archivos subidos.}}', ['n' => count($done)])
                . ($dups > 0 ? ' ' . t('{n, plural, one {(1 ya estaba en la biblioteca)} other {({n} ya estaban en la biblioteca)}}', ['n' => $dups]) : ''));
        }
        foreach ($errors as $error) {
            $this->view->flash('fail', $error);
        }
        return Response::redirect($request->url('/admin/media'));
    }

    public function startVideo(Request $request): Response
    {
        $actor = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        $key = 'media-upload:' . (int) ($actor['id'] ?? 0);
        if ($this->limiter->tooManyAttempts($key, self::UPLOADS_PER_WINDOW)) {
            return self::json(['error' => t('Demasiadas subidas seguidas. Espera unos minutos.')], 429)
                ->withHeader('Retry-After', (string) max(1, $this->limiter->availableIn($key)));
        }
        $data = json_decode($request->body(), true);
        if (!is_array($data) || !is_string($data['name'] ?? null) || !is_int($data['bytes'] ?? null)) {
            return self::json(['error' => t('Petición no válida: se esperaba {name, bytes}.')], 422);
        }
        $this->limiter->hit($key, self::UPLOAD_WINDOW);
        try {
            return self::json($this->videos->start($actor, $data['name'], $data['bytes']), 201);
        } catch (MediaException $e) {
            return self::json(['error' => $e->getMessage()], $e->status());
        }
    }

    public function videoChunk(Request $request): Response
    {
        $offset = (string) $request->header('x-upload-offset', '');
        if (!ctype_digit($offset) || strlen($offset) > 12) {
            return self::json(['error' => t('Falta la cabecera X-Upload-Offset.')], 422);
        }
        try {
            $result = $this->videos->append((array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE),
                (string) $request->attribute('token', ''), (int) $offset, $request->body(), $request->ip(), $request->userAgent());
        } catch (MediaException $e) {
            return self::json(['error' => $e->getMessage()], $e->status());
        }
        if ($result['media'] === null) {
            return self::json(['received' => $result['received'], 'expected' => $result['expected']]);
        }
        return self::json(['media' => $this->publicView($request, $result['media']), 'duplicate' => $result['duplicate']], $result['duplicate'] ? 200 : 201);
    }

    public function edit(Request $request): Response
    {
        $media = $this->target($request);
        return $this->view->page($request, 'media/edit', $media['original_name'] !== '' ? $media['original_name'] : t('Archivo #{id}', ['id' => $media['id']]), [
            'media' => $media,
            'usages' => $this->media->usages($media['id']),
            'canDelete' => $this->can($request, 'media.delete'),
            'altAi' => $this->ocr !== null && ($bytes = $this->visionBytes($media)) !== null ? $this->ocr->offer($bytes, 'alt') : null,
        ]);
    }

    /**
     * «Sugerir con IA» el texto alternativo (v4, V4-d): el modelo de visión del uso «ocr» describe
     * la imagen y la sugerencia vuelve al formulario sin guardarse (la revisa quien edita).
     */
    public function suggestAlt(Request $request): Response
    {
        $media = $this->target($request);
        $actor = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        $bytes = $this->visionBytes($media) ?? throw new HttpException(404);
        $key = 'media-alt-ai:' . (int) ($actor['id'] ?? 0);
        if ($this->limiter->tooManyAttempts($key, self::ALT_AI_PER_HOUR)) {
            return self::json(['error' => t('Demasiadas sugerencias seguidas. Espera unos minutos.')], 429)
                ->withHeader('Retry-After', (string) max(1, $this->limiter->availableIn($key)));
        }
        $this->limiter->hit($key, 3600);
        try {
            $alt = $this->ocr->read($bytes, 'alt', (string) $media['original_name'], isset($actor['id']) ? (int) $actor['id'] : null, $this->locale->site()->locale());
        } catch (AiException $e) {
            return self::json(['error' => $e->getMessage()], 502);
        }
        $offer = $this->ocr->offer($bytes, 'alt');
        $this->audit->record(isset($actor['id']) ? (int) $actor['id'] : null, 'media.alt_suggested', 'media', (string) $media['id'],
            ['connection' => $offer['connection']], $request->ip(), $request->userAgent());
        return self::json(['alt' => $alt]);
    }

    /**
     * La imagen que ve el modelo: el derivado más grande hasta 1600 px (ya sin EXIF), o null si
     * no es una imagen.
     *
     * @param array<string, mixed> $media
     */
    private function visionBytes(array $media): ?string
    {
        if (!in_array($media['kind'] ?? '', ['image', 'gif'], true)) {
            return null;
        }
        $variants = array_values(array_filter((array) ($media['variants'] ?? []), static fn (mixed $v): bool => is_array($v) && is_string($v['path'] ?? null)));
        usort($variants, static fn (array $a, array $b): int => (int) ($a['w'] ?? 0) <=> (int) ($b['w'] ?? 0));
        $fit = array_values(array_filter($variants, static fn (array $v): bool => (int) ($v['w'] ?? 0) <= 1600));
        $best = $fit !== [] ? end($fit) : ($variants[0] ?? null);
        if ($best === null) {
            return null;
        }
        try {
            $bytes = @file_get_contents($this->storage->publicPath($best['path']));
        } catch (\Throwable) {
            return null;
        }
        return is_string($bytes) && str_starts_with((string) \Kalyx\Core\Support\FileType::sniff($bytes), 'image/') ? $bytes : null;
    }

    public function update(Request $request): Response
    {
        $media = $this->target($request);
        $json = $request->wantsJson();
        try {
            $updated = $this->service->updateMeta((array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE), $media['id'],
                (string) $request->input('alt', ''), (string) $request->input('title', ''), $request->ip(), $request->userAgent());
        } catch (MediaException $e) {
            return $this->fail($request, $json, $e->messages(), $e->status(), '/admin/media/' . $media['id'] . '/edit');
        }
        if ($json) {
            return self::json(['media' => $this->publicView($request, $updated)]);
        }
        $this->view->flash('ok', t('Datos guardados. Las páginas que usan este archivo ya muestran el nuevo texto alternativo.'));
        return Response::redirect($request->url('/admin/media/' . $media['id'] . '/edit'));
    }

    public function delete(Request $request): Response
    {
        $media = $this->target($request);
        try {
            $this->service->delete((array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE), $media['id'], $request->ip(), $request->userAgent());
        } catch (MediaException $e) {
            $messages = $e->messages();
            foreach ($e->usages() as $usage) {
                $messages[] = '· ' . match ($usage['type']) { 'part' => t('Parte'), 'product' => t('Producto'), 'blog' => t('Entrada'), 'news' => t('Noticia'), default => t('Página') } . ': ' . $usage['title'] . (in_array($usage['type'], ['page', 'blog', 'news'], true) ? ' (' . t($usage['state']) . ')' : '');
            }
            return $this->fail($request, $request->wantsJson(), $messages, $e->status(), '/admin/media/' . $media['id'] . '/edit');
        }
        $this->view->flash('ok', t('Archivo eliminado.'));
        return Response::redirect($request->url('/admin/media'));
    }

    // ------------------------------------------------------------ Apoyo

    /**
     * Lo que ve el cliente de un medio: nunca rutas de disco ni el maestro.
     *
     * @param array<string, mixed> $m
     * @return array<string, mixed>
     */
    private function publicView(Request $request, array $m): array
    {
        $variants = array_values(array_filter($m['variants'], static fn (array $v): bool => ($v['type'] ?? 'webp') === 'webp'));
        usort($variants, static fn (array $a, array $b): int => $a['w'] <=> $b['w']);
        $thumb = $variants[0] ?? null;
        foreach ($variants as $v) {
            if ($v['w'] <= 640) {
                $thumb = $v;
            }
        }
        return [
            'id' => $m['id'],
            'kind' => $m['kind'],
            'width' => $m['width'],
            'height' => $m['height'],
            'bytes' => $m['bytes'],
            'name' => $m['original_name'],
            'alt' => $m['alt'],
            'title' => $m['title'],
            'thumb' => $thumb ? $request->url('/media/' . $thumb['path']) : null,
            // Documentos (V3-b2): enlace público estable para páginas, botones y menús.
            'url' => $m['kind'] === 'document' && isset($m['variants'][0]['path']) ? $request->url('/media/' . $m['variants'][0]['path']) : null,
            'created_at' => $m['created_at'],
        ];
    }

    /** @return array{0: array{q: string, kind: string}, 1: int} */
    private static function filters(Request $request): array
    {
        $kind = (string) $request->query('kind', '');
        $page = (string) $request->query('page', '1');
        return [
            ['q' => mb_substr(trim((string) $request->query('q', '')), 0, 100), 'kind' => isset(self::KIND_LABELS[$kind]) ? $kind : ''],
            ctype_digit($page) && strlen($page) <= 6 ? max(1, (int) $page) : 1,
        ];
    }

    /**
     * Normaliza $_FILES['file'] (uno o varios) a una lista de archivos subidos.
     *
     * @return list<array{name: string, tmp_name: string, error: int, size: int}>
     */
    private static function uploadedFiles(mixed $entry): array
    {
        if (!is_array($entry) || !isset($entry['error'])) {
            return [];
        }
        if (!is_array($entry['error'])) {
            return $entry['error'] === UPLOAD_ERR_NO_FILE ? [] : [self::file($entry)];
        }
        $out = [];
        foreach (array_keys($entry['error']) as $i) {
            if ($entry['error'][$i] !== UPLOAD_ERR_NO_FILE) {
                $out[] = self::file(['name' => $entry['name'][$i] ?? '', 'tmp_name' => $entry['tmp_name'][$i] ?? '',
                    'error' => $entry['error'][$i], 'size' => $entry['size'][$i] ?? 0]);
            }
        }
        return array_slice($out, 0, 20);
    }

    /**
     * @param array<string, mixed> $f
     * @return array{name: string, tmp_name: string, error: int, size: int}
     */
    private static function file(array $f): array
    {
        return ['name' => (string) ($f['name'] ?? ''), 'tmp_name' => (string) ($f['tmp_name'] ?? ''),
            'error' => (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE), 'size' => (int) ($f['size'] ?? 0)];
    }

    /** @param array{name: string, tmp_name: string, error: int, size: int} $file */
    private static function readUpload(array $file): string
    {
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            throw new MediaException([t('El archivo supera el máximo de {n} MB.', ['n' => MediaService::MAX_IMAGE_BYTES >> 20])], 413);
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new MediaException([t('La subida no se completó. Inténtalo de nuevo.')], 400);
        }
        // Solo archivos recién subidos por PHP en esta petición (nunca una ruta arbitraria).
        if (!is_uploaded_file($file['tmp_name']) || $file['size'] > MediaService::MAX_IMAGE_BYTES) {
            throw new MediaException([t('El archivo supera el máximo de {n} MB.', ['n' => MediaService::MAX_IMAGE_BYTES >> 20])], 413);
        }
        $bytes = file_get_contents($file['tmp_name'], false, null, 0, MediaService::MAX_IMAGE_BYTES + 1);
        return $bytes === false ? '' : $bytes;
    }

    /** @param list<string> $messages */
    private function fail(Request $request, bool $json, array $messages, int $status, string $back = '/admin/media'): Response
    {
        if ($json) {
            return self::json(['error' => $messages[0] ?? t('Operación no válida.'), 'errors' => $messages], $status);
        }
        foreach ($messages as $message) {
            $this->view->flash('fail', $message);
        }
        return Response::redirect($request->url($back));
    }

    private function can(Request $request, string $permission): bool
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        return $this->rbac->can((int) ($user['id'] ?? 0), $permission);
    }

    /** @return array<string, mixed> */
    private function target(Request $request): array
    {
        $id = (string) $request->attribute('id', '');
        $media = ctype_digit($id) && strlen($id) <= 18 ? $this->media->find((int) $id) : null;
        return $media ?? throw new HttpException(404);
    }

    private static function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status)->withHeader('Cache-Control', 'no-store, max-age=0');
    }
}
