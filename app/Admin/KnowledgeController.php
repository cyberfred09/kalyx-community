<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Core\Security\Rbac;
use Kalyx\Domain\Knowledge\AiPdfConverter;
use Kalyx\Domain\Knowledge\Converter;
use Kalyx\Domain\Knowledge\KnowledgeBase;
use Kalyx\Domain\Knowledge\KnowledgeException;
use Kalyx\Domain\Knowledge\KnowledgeEmbeddings;
use Kalyx\Domain\Knowledge\KnowledgeOriginals;
use Kalyx\Domain\Knowledge\KnowledgeSources;
use Kalyx\Domain\Knowledge\KnowledgeUploads;
use Kalyx\Domain\Site\SiteLanguages;

defined('KALYX_ENTRY') || exit;

/**
 * Asistentes → Base de conocimiento (knowledge.manage, v3, V3-b, ADR-0056): colecciones,
 * documentos (subidos por trozos o escritos en Markdown) y «Probar búsqueda».
 *
 *   POST /admin/assistants/knowledge/collections/{id}/uploads  JSON {name, bytes, locale} → 201 {token, chunk_bytes}
 *   POST /admin/assistants/knowledge/uploads/{token}           trozo (cuerpo binario, cabecera X-Upload-Offset)
 *
 * «Convertir con IA»: si el último trozo deja el PDF en espera (202 {staged, offer}), la persona
 * ve el coste estimado y confirma:
 *   POST …/uploads/{token}/ai       JSON {confirm: true} → 201 {document, status_url, run_url}
 *   POST …/uploads/{token}/ai/run   la conversión (minutos; sigue aunque se corte la conexión)
 *   GET  …/documents/{id}/status    para seguirla
 *   POST …/uploads/{token}/discard  descartar el archivo en espera
 *
 * Google Drive (V3-d2): con Drive conectado, la colección ofrece el selector de Google (perfil de
 * CSP «google-picker» solo en esa página). El navegador obtiene su propio token con drive.file
 * (Google Identity Services) y envía los id elegidos:
 *   POST …/collections/{id}/drive         JSON {files: [id…], locale} → {results}
 *   POST …/documents/{id}/drive-refresh   «Actualizar desde Drive»
 */
final class KnowledgeController
{
    private const UPLOADS_PER_HOUR = 200;

    public function __construct(
        private readonly AdminView $view,
        private readonly KnowledgeBase $kb,
        private readonly KnowledgeUploads $uploads,
        private readonly SiteLanguages $languages,
        private readonly RateLimiter $limiter,
        // «Convertir con IA», OCR y Google Drive no vienen en Community (ADR-0059): null.
        private readonly ?AiPdfConverter $aiPdf,
        private readonly KnowledgeOriginals $originals,
        private readonly Rbac $rbac,
        private readonly KnowledgeSources $sources,
        private readonly KnowledgeEmbeddings $embeddings,
        private readonly \Kalyx\Core\Modules\ModuleRegistry $modules,
        private readonly ?\Kalyx\Domain\Google\GoogleConnection $google,
        private readonly ?\Kalyx\Domain\Google\GoogleDrive $drive,
    ) {
    }

    public function index(Request $request): Response
    {
        $q = trim((string) $request->query('q', ''));
        $collections = $this->kb->collections();
        $scope = (string) $request->query('c', '');
        $ids = ctype_digit($scope) ? [(int) $scope] : null;
        return $this->view->page($request, 'knowledge/index', t('Base de conocimiento'), [
            'collections' => $collections,
            'q' => mb_substr($q, 0, 300),
            'scope' => $ids !== null ? (int) $scope : null,
            'search' => $q !== '' ? $this->embeddings->search(mb_substr($q, 0, 300), $ids, 8, (int) $this->actor($request)['id']) : null,
            'embeddings' => $this->embeddings->status(),
            'relevant' => KnowledgeBase::RELEVANT,
            'sources' => $this->sourceList(),
        ]);
    }

    /** @return array<string, array{name: string, collection: int|null, available: bool}> fuentes automáticas (V3-b2) */
    private function sourceList(): array
    {
        $enabled = $this->sources->enabled();
        $out = [];
        foreach (KnowledgeSources::SOURCES as $key => $name) {
            $out[$key] = ['name' => t($name), 'collection' => $enabled[$key] ?? null, 'available' => match ($key) {
                'catalog' => $this->modules->isActive('catalog'),
                'posts' => $this->modules->isActive('blog') || $this->modules->isActive('news'),
                default => true,
            }];
        }
        return $out;
    }

    /** Activa una fuente automática: crea su colección y la llena. */
    public function enableSource(Request $request): Response
    {
        $source = (string) $request->attribute('source', '');
        try {
            $st = $this->sources->enable($this->actor($request), $source, $request->ip(), $request->userAgent());
        } catch (KnowledgeException $e) {
            return $this->back($request, '/admin/assistants/knowledge', $e->messages());
        }
        return $this->back($request, '/admin/assistants/knowledge#fuentes', [], t('Fuente activada: {n} documentos.', ['n' => $st['added'] + $st['updated'] + $st['unchanged']]));
    }

    /** «Calcular ahora» los vectores que faltan (un tope por petición; el resto, la tarea periódica). */
    public function runEmbeddings(Request $request): Response
    {
        @set_time_limit(300);
        $r = $this->embeddings->run(1000, (int) $this->actor($request)['id']);
        if ($r['error'] !== null) {
            return $this->back($request, '/admin/assistants/knowledge#significado', [$r['error']]);
        }
        return $this->back($request, '/admin/assistants/knowledge#significado', [], $r['pending'] > 0
            ? t('Calculados {n}; faltan {m}: se seguirán calculando solos.', ['n' => $r['done'], 'm' => $r['pending']])
            : t('Calculados {n}: todos los fragmentos tienen su vector.', ['n' => $r['done']]));
    }

    public function embeddingSettings(Request $request): Response
    {
        try {
            $this->embeddings->setMinSimilarity($this->actor($request), $request->input('min_similarity', ''), $request->ip(), $request->userAgent());
        } catch (KnowledgeException $e) {
            return $this->back($request, '/admin/assistants/knowledge#significado', $e->messages());
        }
        return $this->back($request, '/admin/assistants/knowledge#significado', [], t('Ajuste guardado.'));
    }

    /** «Sincronizar ahora»: sin esperar a la tarea periódica. */
    public function syncSources(Request $request): Response
    {
        $changes = 0;
        foreach ($this->sources->sync(null, (int) $this->actor($request)['id'], $request->ip(), $request->userAgent()) as $st) {
            $changes += $st['added'] + $st['updated'] + $st['removed'];
        }
        return $this->back($request, '/admin/assistants/knowledge#fuentes', [], $changes === 0 ? t('Todo estaba al día.') : t('{n, plural, one {1 documento actualizado} other {{n} documentos actualizados}}.', ['n' => $changes]));
    }

    public function collection(Request $request): Response
    {
        $id = $this->id($request);
        $collection = null;
        foreach ($this->kb->collections() as $c) {
            $collection = $c['id'] === $id ? $c : $collection;
        }
        if ($collection === null) {
            throw new HttpException(404);
        }
        $status = (string) $request->query('estado', '');
        $g = $this->google?->get();
        $drive = $this->google !== null && $collection['source'] === null && $this->google->can('drive') ? ['client_id' => $g['client_id'], 'api_key' => $g['picker_api_key'],
            'app_id' => $g['project_number'], 'hint' => $g['account_email'], 'scope' => \Kalyx\Domain\Google\GoogleConnection::DRIVE_SCOPE,
            'mimes' => \Kalyx\Domain\Google\GoogleDrive::mimeTypes(), 'max' => \Kalyx\Domain\Google\GoogleDrive::MAX_PER_REQUEST] : null;
        $page = $this->view->page($request, 'knowledge/collection', $collection['name'], [
            'drive' => $drive,
            'collection' => $collection,
            'documents' => $this->kb->documents($id, $status, (string) $request->query('q', '')),
            'status' => $status,
            'q' => (string) $request->query('q', ''),
            'languages' => $this->languages->all(),
            'maxMb' => Converter::MAX_BYTES >> 20,
            'extensions' => [...Converter::EXTENSIONS, ...\Kalyx\Domain\Knowledge\KnowledgeUploads::imageExtensions()],
            'aiConvert' => $this->aiPdf?->offer('%PDF-'),
            'aiImages' => $this->aiPdf?->offer("\xFF\xD8\xFF"), // v4, V4-d: hay conexiones que leen imágenes y no PDF
            'canPublishOriginal' => !$collection['is_internal'] && $this->rbac->can((int) $this->actor($request)['id'], 'media.upload'),
            'mediaExtensions' => array_keys(\Kalyx\Domain\Media\DocumentInspector::TYPES),
            'crumbs' => [[t('Base de conocimiento'), '/admin/assistants/knowledge']],
        ]);
        return $drive !== null ? $page->withHeader(\Kalyx\Core\Middleware\SecurityHeadersMiddleware::PROFILE_HEADER, 'google-picker') : $page;
    }

    public function driveImport(Request $request): Response
    {
        $actor = $this->actor($request);
        $key = 'knowledge-upload:' . (int) $actor['id'];
        if ($this->limiter->tooManyAttempts($key, self::UPLOADS_PER_HOUR)) {
            return self::json(['error' => t('Demasiadas subidas seguidas. Espera unos minutos.')], 429);
        }
        $data = json_decode($request->body(), true);
        if (!is_array($data) || !is_array($data['files'] ?? null)) {
            return self::json(['error' => t('Petición no válida: se esperaba {files}.')], 422);
        }
        $collection = $this->id($request);
        $sources = array_column($this->kb->collections(), 'source', 'id');
        if (!array_key_exists($collection, $sources)) {
            return self::json(['error' => t('La colección no existe.')], 404);
        }
        if ($sources[$collection] !== null) {
            return self::json(['error' => t('Esta colección se llena sola desde el sitio: sube los documentos a otra.')], 422);
        }
        $this->limiter->hit($key, 3600);
        @set_time_limit(300);
        try {
            return self::json(['results' => $this->drive->import($actor, $collection, array_values($data['files']),
                is_string($data['locale'] ?? null) ? $data['locale'] : '', $request->ip(), $request->userAgent())]);
        } catch (\Kalyx\Domain\Google\GoogleException $e) {
            return self::json(['error' => $e->getMessage()], 422);
        }
    }

    public function driveRefresh(Request $request): Response
    {
        $id = $this->id($request);
        try {
            $r = $this->drive->refresh($this->actor($request), $id, $request->ip(), $request->userAgent(), $request->input('force') === '1');
        } catch (\Kalyx\Domain\Google\GoogleException | KnowledgeException $e) {
            return $this->back($request, '/admin/assistants/knowledge/documents/' . $id, $e->messages());
        }
        return $this->back($request, '/admin/assistants/knowledge/documents/' . $id, [],
            $r === 'updated' ? t('Documento actualizado desde Drive.') : t('El archivo de Drive no ha cambiado.'));
    }

    public function document(Request $request): Response
    {
        $doc = $this->kb->document($this->id($request));
        if ($doc === null) {
            throw new HttpException(404);
        }
        $collections = $this->kb->collections();
        $name = '';
        foreach ($collections as $c) {
            $name = $c['id'] === $doc['collection_id'] ? $c['name'] : $name;
        }
        return $this->view->page($request, 'knowledge/document', (string) $doc['title'], [
            'doc' => $doc,
            'collections' => $collections,
            'languages' => $this->languages->all(),
            'crumbs' => [[t('Base de conocimiento'), '/admin/assistants/knowledge'], [$name, '/admin/assistants/knowledge/collections/' . $doc['collection_id']]],
        ]);
    }

    public function storeCollection(Request $request): Response
    {
        try {
            $id = $this->kb->saveCollection($this->actor($request), null, $this->collectionInput($request), $request->ip(), $request->userAgent());
        } catch (KnowledgeException $e) {
            return $this->back($request, '/admin/assistants/knowledge', $e->messages());
        }
        $this->view->flash('ok', t('Colección creada.'));
        return Response::redirect($request->url('/admin/assistants/knowledge/collections/' . $id));
    }

    public function updateCollection(Request $request): Response
    {
        $id = $this->id($request);
        try {
            $this->kb->saveCollection($this->actor($request), $id, $this->collectionInput($request), $request->ip(), $request->userAgent());
        } catch (KnowledgeException $e) {
            return $this->back($request, '/admin/assistants/knowledge/collections/' . $id, $e->messages());
        }
        return $this->back($request, '/admin/assistants/knowledge/collections/' . $id, [], t('Colección guardada.'));
    }

    public function deleteCollection(Request $request): Response
    {
        try {
            $this->kb->deleteCollection($this->actor($request), $this->id($request), $request->ip(), $request->userAgent());
        } catch (KnowledgeException $e) {
            return $this->back($request, '/admin/assistants/knowledge', $e->messages());
        }
        return $this->back($request, '/admin/assistants/knowledge', [], t('Colección eliminada.'));
    }

    /** Documento escrito o pegado en Markdown. */
    public function storeText(Request $request): Response
    {
        $collection = $this->id($request);
        try {
            $id = $this->kb->create($this->actor($request), $collection, [
                'title' => (string) $request->input('title', ''), 'markdown' => (string) $request->input('markdown', ''),
                'locale' => (string) $request->input('locale', ''), 'source_type' => 'text', 'format' => 'md',
            ], $request->ip(), $request->userAgent());
        } catch (KnowledgeException $e) {
            return $this->back($request, '/admin/assistants/knowledge/collections/' . $collection, $e->messages());
        }
        $this->view->flash('ok', t('Documento añadido.'));
        return Response::redirect($request->url('/admin/assistants/knowledge/documents/' . $id));
    }

    public function startUpload(Request $request): Response
    {
        $actor = $this->actor($request);
        $key = 'knowledge-upload:' . (int) $actor['id'];
        if ($this->limiter->tooManyAttempts($key, self::UPLOADS_PER_HOUR)) {
            return self::json(['error' => t('Demasiadas subidas seguidas. Espera unos minutos.')], 429)
                ->withHeader('Retry-After', (string) max(1, $this->limiter->availableIn($key)));
        }
        $data = json_decode($request->body(), true);
        if (!is_array($data) || !is_string($data['name'] ?? null) || !is_int($data['bytes'] ?? null)) {
            return self::json(['error' => t('Petición no válida: se esperaba {name, bytes}.')], 422);
        }
        $collection = $this->id($request);
        $sources = array_column($this->kb->collections(), 'source', 'id');
        if (!array_key_exists($collection, $sources)) {
            return self::json(['error' => t('La colección no existe.')], 404);
        }
        if ($sources[$collection] !== null) {
            return self::json(['error' => t('Esta colección se llena sola desde el sitio: sube los documentos a otra.')], 422);
        }
        $locale = is_string($data['locale'] ?? null) ? $data['locale'] : '';
        $keep = is_string($data['keep'] ?? null) ? $data['keep'] : 'none';
        if ($keep === 'public' && !$this->rbac->can((int) $actor['id'], 'media.upload')) {
            return self::json(['error' => t('Para guardar el original en la biblioteca de medios necesitas el permiso de subir medios.')], 403);
        }
        $this->limiter->hit($key, 3600);
        try {
            return self::json($this->uploads->start($actor, $collection, $data['name'], $data['bytes'], $locale, ($data['ai'] ?? false) === true, $keep), 201);
        } catch (KnowledgeException $e) {
            return self::json(['error' => $e->getMessage()], $e->status());
        }
    }

    public function uploadChunk(Request $request): Response
    {
        $offset = (string) $request->header('x-upload-offset', '');
        if (!ctype_digit($offset) || strlen($offset) > 12) {
            return self::json(['error' => t('Falta la cabecera X-Upload-Offset.')], 422);
        }
        try {
            $r = $this->uploads->append($this->actor($request), (string) $request->attribute('token', ''), (int) $offset, $request->body(), $request->ip(), $request->userAgent());
        } catch (KnowledgeException $e) {
            return self::json(['error' => $e->getMessage()], $e->status());
        }
        if ($r['staged'] !== null) {
            $token = (string) $request->attribute('token', '');
            $staged = $this->uploads->staged($this->actor($request), $token);
            $base = '/admin/assistants/knowledge/uploads/' . $token;
            return self::json(['staged' => $r['staged'], 'offer' => $this->aiPdf?->offer($staged['bytes']) ?? ['available' => false, 'problem' => t('No disponible en esta edición.'), 'connection' => '', 'provider' => '', 'type' => null],
                'ai_url' => $request->url($base . '/ai'), 'discard_url' => $request->url($base . '/discard'), 'settings_url' => $request->url('/admin/ai')], 202);
        }
        if ($r['document'] === null) {
            return self::json(['received' => $r['received'], 'expected' => $r['expected']]);
        }
        return self::json(['document' => $r['document'] + ['url' => $request->url('/admin/assistants/knowledge/documents/' . $r['document']['id']), 'warning' => $r['warning'] ?? null]], 201);
    }

    /** Confirma «Convertir con IA»: crea el documento «procesando» (una sola vez por archivo). */
    public function startAi(Request $request): Response
    {
        $data = json_decode($request->body(), true);
        if (!is_array($data) || ($data['confirm'] ?? null) !== true) {
            return self::json(['error' => t('Confirma la conversión con IA: envía el documento al proveedor y tiene coste.')], 422);
        }
        $actor = $this->actor($request);
        $token = (string) $request->attribute('token', '');
        try {
            $id = $this->uploads->claim($actor, $token, function (array $file) use ($actor): int {
                $offer = $this->aiPdf->offer($file['bytes']);
                if (!$offer['available']) {
                    throw new KnowledgeException([$offer['problem']]);
                }
                $title = trim((string) preg_replace('/[_-]+/', ' ', pathinfo($file['name'], PATHINFO_FILENAME)));
                return $this->kb->startProcessing($actor, $file['collection'], $title, $file['name'], $file['locale'], hash('sha256', $file['bytes']),
                    $offer['type'] === 'application/pdf' ? 'pdf' : 'image');
            });
        } catch (KnowledgeException $e) {
            return self::json(['error' => $e->getMessage()], $e->status());
        }
        $base = '/admin/assistants/knowledge/uploads/' . $token;
        return self::json(['document' => $id, 'status_url' => $request->url('/admin/assistants/knowledge/documents/' . $id . '/status'),
            'run_url' => $request->url($base . '/ai/run'), 'url' => $request->url('/admin/assistants/knowledge/documents/' . $id)], 201);
    }

    /** La conversión con IA en sí: larga, y sigue aunque el navegador o el proxy corten la petición. */
    public function runAi(Request $request): Response
    {
        $actor = $this->actor($request);
        $token = (string) $request->attribute('token', '');
        try {
            $file = $this->uploads->beginRun($actor, $token);
        } catch (KnowledgeException $e) {
            return self::json(['error' => $e->getMessage()], $e->status());
        }
        $id = $file['document'];
        if (($this->kb->status($id)['status'] ?? '') !== 'processing') {
            return self::json(['error' => t('Confirma antes la conversión con IA.')], 409);
        }
        @set_time_limit(0);
        ignore_user_abort(true);
        try {
            $md = $this->aiPdf->convert($file['bytes'], (string) ($this->kb->status($id)['title'] ?? ''), (int) $actor['id']);
            $use = $this->aiPdf->offer($file['bytes']);
            $this->kb->finishProcessing($actor, $id, $md, $use['connection'], $request->ip(), $request->userAgent());
            $warning = $this->originals->attach($actor, $id, $file['bytes'], $file['name'], $file['keep'], $request->ip(), $request->userAgent());
        } catch (KnowledgeException $e) {
            $this->kb->failProcessing($id, $e->getMessage());
            return self::json(['error' => $e->getMessage(), 'status' => $this->kb->status($id)], $e->status());
        } catch (\Throwable $e) {
            $this->kb->failProcessing($id, t('La conversión con IA ha fallado.'));
            throw $e;
        } finally {
            try {
                $this->uploads->discard($actor, $token); // el archivo en espera se borra; el original, si se pidió, ya está guardado
            } catch (KnowledgeException) {
            }
        }
        return self::json(['status' => $this->kb->status($id), 'url' => $request->url('/admin/assistants/knowledge/documents/' . $id), 'warning' => $warning]);
    }

    /** Original privado de un documento (V3-b2): solo con knowledge.manage, y se audita. */
    public function downloadOriginal(Request $request): Response
    {
        $file = $this->originals->download($this->actor($request), $this->id($request), $request->ip(), $request->userAgent());
        if ($file === null) {
            throw new HttpException(404);
        }
        return Response::file($file['path'], $file['name'], $file['mime'])
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Content-Security-Policy', "default-src 'none'; sandbox");
    }

    public function documentStatus(Request $request): Response
    {
        $status = $this->kb->status($this->id($request));
        return $status === null ? self::json(['error' => t('El documento no existe.')], 404) : self::json(['status' => $status]);
    }

    public function discardUpload(Request $request): Response
    {
        try {
            $this->uploads->discard($this->actor($request), (string) $request->attribute('token', ''));
        } catch (KnowledgeException $e) {
            return self::json(['error' => $e->getMessage()], $e->status());
        }
        return self::json(['discarded' => true]);
    }

    public function updateDocument(Request $request): Response
    {
        $id = $this->id($request);
        try {
            $this->kb->update($this->actor($request), $id, [
                'title' => (string) $request->input('title', ''), 'markdown' => (string) $request->input('markdown', ''),
                'locale' => (string) $request->input('locale', ''), 'collection_id' => (string) $request->input('collection_id', ''),
            ], $request->ip(), $request->userAgent());
        } catch (KnowledgeException $e) {
            return $this->back($request, '/admin/assistants/knowledge/documents/' . $id, $e->messages());
        }
        return $this->back($request, '/admin/assistants/knowledge/documents/' . $id, [], t('Documento guardado.'));
    }

    public function retire(Request $request): Response
    {
        return $this->setRetired($request, true, t('Documento retirado: ya no se usará para responder.'));
    }

    public function restore(Request $request): Response
    {
        return $this->setRetired($request, false, t('Documento restaurado.'));
    }

    public function deleteDocument(Request $request): Response
    {
        $id = $this->id($request);
        $doc = $this->kb->document($id);
        $private = $this->originals->privatePath($id);
        try {
            $this->kb->delete($this->actor($request), $id, $request->ip(), $request->userAgent());
        } catch (KnowledgeException $e) {
            return $this->back($request, '/admin/assistants/knowledge', $e->messages());
        }
        $this->originals->removeFile($private); // el público sigue en la biblioteca de medios
        return $this->back($request, '/admin/assistants/knowledge/collections/' . (int) ($doc['collection_id'] ?? 0), [], t('Documento eliminado.'));
    }

    private function setRetired(Request $request, bool $retired, string $ok): Response
    {
        $id = $this->id($request);
        try {
            $this->kb->setRetired($this->actor($request), $id, $retired, $request->ip(), $request->userAgent());
        } catch (KnowledgeException $e) {
            return $this->back($request, '/admin/assistants/knowledge', $e->messages());
        }
        return $this->back($request, '/admin/assistants/knowledge/documents/' . $id, [], $ok);
    }

    /** @return array<string, string> */
    private function collectionInput(Request $request): array
    {
        return ['name' => (string) $request->input('name', ''), 'description' => (string) $request->input('description', ''),
            'is_internal' => (string) $request->input('is_internal', '')];
    }

    /** @param list<string> $errors */
    private function back(Request $request, string $path, array $errors, string $ok = ''): Response
    {
        foreach ($errors as $m) {
            $this->view->flash('fail', $m);
        }
        if ($errors === [] && $ok !== '') {
            $this->view->flash('ok', $ok);
        }
        return Response::redirect($request->url($path));
    }

    private function id(Request $request): int
    {
        $id = (string) $request->attribute('id', '');
        return ctype_digit($id) && strlen($id) <= 9 ? (int) $id : 0;
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }

    private static function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status)->withHeader('Cache-Control', 'no-store, max-age=0');
    }
}
