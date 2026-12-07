<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;

defined('KALYX_ENTRY') || exit;

/**
 * Base de conocimiento de los agentes (v3, V3-b, ADR-0056): colecciones, documentos guardados
 * en Markdown, fragmentos por encabezados y búsqueda de texto completo en los tres motores.
 *
 * - Todo cambio se audita en la misma transacción (sin contenido: título, colección, huella).
 * - La búsqueda pide candidatos al motor (cualquier término, por prefijo) y los ordena aquí por
 *   la cobertura de los términos, para que el umbral «relevante» signifique lo mismo en
 *   PostgreSQL, MySQL y MariaDB. Por debajo del umbral, el agente no debe responder con eso.
 * - Solo cuentan los documentos «listos»: los retirados se conservan, pero no se buscan.
 */
final class KnowledgeBase
{
    public const RELEVANT = 0.5;
    /** Tipos de documento que se llenan solos desde el sitio (V3-b2): no se editan a mano. */
    public const AUTOMATIC = ['page', 'product', 'category', 'plan', 'post'];
    private const CANDIDATES = 60;

    public function __construct(
        private readonly Connection $db,
        private readonly AuditTrail $audit,
    ) {
    }

    // ------------------------------------------------------------------ colecciones

    /** @return list<array{id: int, slug: string, name: string, description: string, is_internal: bool, documents: int, chunks: int, source: string|null}> */
    public function collections(): array
    {
        $counts = [];
        foreach ($this->db->select("SELECT collection_id, COUNT(*) AS n, COALESCE(SUM(chunk_count), 0) AS c FROM kb_documents WHERE status <> 'retired' GROUP BY collection_id") as $r) {
            $counts[(int) $r['collection_id']] = [(int) $r['n'], (int) $r['c']];
        }
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'slug' => (string) $r['slug'], 'name' => (string) $r['name'], 'description' => (string) $r['description'],
            'is_internal' => (bool) $r['is_internal'], 'documents' => $counts[(int) $r['id']][0] ?? 0, 'chunks' => $counts[(int) $r['id']][1] ?? 0,
            'source' => $r['source'] !== null ? (string) $r['source'] : null,
        ], $this->db->select('SELECT id, slug, name, description, is_internal, source FROM kb_collections ORDER BY name, id'));
    }

    /**
     * Crea (sin $id) o cambia una colección.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input name, description, is_internal ('1')
     * @throws KnowledgeException
     */
    public function saveCollection(array $actor, ?int $id, array $input, string $ip, string $ua): int
    {
        $name = trim((string) ($input['name'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $internal = ($input['is_internal'] ?? '') === '1';
        $errors = [];
        if ($name === '' || mb_strlen($name) > 120) {
            $errors[] = t('El nombre es obligatorio (máx. 120 caracteres).');
        }
        if (mb_strlen($description) > 500) {
            $errors[] = t('La descripción admite como mucho 500 caracteres.');
        }
        if ($errors !== []) {
            throw new KnowledgeException($errors);
        }
        $actorId = isset($actor['id']) ? (int) $actor['id'] : null;
        return $this->db->transaction(function () use ($id, $name, $description, $internal, $actorId, $ip, $ua): int {
            if ($id === null) {
                $slug = $this->uniqueSlug($name);
                $new = (int) $this->db->insert('kb_collections', ['slug' => $slug, 'name' => $name, 'description' => $description,
                    'is_internal' => $internal, 'created_by' => $actorId]);
                $this->audit->record($actorId, 'knowledge.collection_created', 'kb_collection', (string) $new, ['name' => $name, 'internal' => $internal], $ip, $ua);
                return $new;
            }
            $row = $this->db->selectOne('SELECT name, description, is_internal FROM kb_collections WHERE id = ?', [$id]) ?? throw new KnowledgeException([t('La colección no existe.')], 404);
            $diff = [];
            foreach (['name' => $name, 'description' => $description] as $k => $v) {
                if ((string) $row[$k] !== $v) {
                    $diff[$k] = [(string) $row[$k], $v];
                }
            }
            if ((bool) $row['is_internal'] !== $internal) {
                $diff['internal'] = [(bool) $row['is_internal'], $internal];
            }
            if ($diff !== []) {
                $this->db->execute('UPDATE kb_collections SET name = ?, description = ?, is_internal = ' . ($internal ? 'TRUE' : 'FALSE') . ', updated_at = CURRENT_TIMESTAMP WHERE id = ?',
                    [$name, $description, $id]);
                $this->audit->record($actorId, 'knowledge.collection_updated', 'kb_collection', (string) $id, $diff, $ip, $ua);
            }
            return $id;
        });
    }

    /** Borra una colección con todos sus documentos y fragmentos. @param array<string, mixed> $actor */
    public function deleteCollection(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $row = $this->db->selectOne('SELECT name FROM kb_collections WHERE id = ?', [$id]) ?? throw new KnowledgeException([t('La colección no existe.')], 404);
            $docs = (int) $this->db->scalar('SELECT COUNT(*) FROM kb_documents WHERE collection_id = ?', [$id]);
            $this->db->execute('DELETE FROM kb_chunks WHERE collection_id = ?', [$id]);
            $this->db->execute('DELETE FROM kb_documents WHERE collection_id = ?', [$id]);
            $this->db->execute('DELETE FROM kb_collections WHERE id = ?', [$id]);
            $this->audit->record(isset($actor['id']) ? (int) $actor['id'] : null, 'knowledge.collection_deleted', 'kb_collection', (string) $id,
                ['name' => (string) $row['name'], 'documents' => $docs], $ip, $ua);
        });
    }

    // ------------------------------------------------------------------ documentos

    /**
     * @return list<array{id: int, collection_id: int, title: string, source_type: string, original_name: string, format: string, locale: string,
     *     status: string, error: string, version: int, chunk_count: int, bytes: int, updated_at: string}>
     */
    public function documents(?int $collectionId = null, string $status = '', string $q = '', int $limit = 300): array
    {
        $where = [];
        $params = [];
        if ($collectionId !== null) {
            $where[] = 'collection_id = ?';
            $params[] = $collectionId;
        }
        if (in_array($status, ['ready', 'error', 'retired', 'processing'], true)) {
            $where[] = 'status = ?';
            $params[] = $status;
        }
        if (trim($q) !== '') {
            $where[] = 'LOWER(title) LIKE ?';
            $params[] = '%' . addcslashes(mb_strtolower(trim($q)), '%_\\') . '%';
        }
        $sql = 'SELECT id, collection_id, title, source_type, original_name, format, locale, status, error, version, chunk_count, LENGTH(markdown) AS bytes, updated_at FROM kb_documents'
            . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY updated_at DESC, id DESC LIMIT ' . max(1, min($limit, 1000));
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'collection_id' => (int) $r['collection_id'], 'title' => (string) $r['title'], 'source_type' => (string) $r['source_type'],
            'original_name' => (string) $r['original_name'], 'format' => (string) $r['format'], 'locale' => (string) $r['locale'], 'status' => (string) $r['status'],
            'error' => (string) ($r['error'] ?? ''), 'version' => (int) $r['version'], 'chunk_count' => (int) $r['chunk_count'], 'bytes' => (int) $r['bytes'],
            'updated_at' => (string) $r['updated_at'],
        ], $this->db->select($sql, $params));
    }

    /** @return array<string, mixed>|null el documento con su Markdown y sus fragmentos */
    public function document(int $id): ?array
    {
        $r = $this->db->selectOne('SELECT d.id, d.collection_id, d.title, d.source_type, d.source_ref, d.original_name, d.format, d.locale, d.status, d.error, d.markdown, d.sha256,
                d.version, d.chunk_count, d.created_at, d.updated_at, d.source_url, d.media_id, d.original_path, d.original_mime, d.original_bytes, m.variants
            FROM kb_documents d LEFT JOIN media m ON m.id = d.media_id WHERE d.id = ?', [$id]);
        if ($r === null) {
            return null;
        }
        // Original guardado (V3-b2): público en la biblioteca de medios o privado en storage.
        $variants = is_string($r['variants']) ? json_decode($r['variants'], true) : $r['variants'];
        $r['original'] = match (true) {
            $r['media_id'] !== null && isset($variants[0]['path']) => ['mode' => 'public', 'media_id' => (int) $r['media_id'], 'url' => '/media/' . $variants[0]['path']],
            $r['original_path'] !== null => ['mode' => 'private', 'mime' => (string) $r['original_mime'], 'bytes' => (int) $r['original_bytes']],
            default => null,
        };
        unset($r['variants'], $r['original_path']);
        $r['id'] = (int) $r['id'];
        $r['collection_id'] = (int) $r['collection_id'];
        $r['version'] = (int) $r['version'];
        $r['chunk_count'] = (int) $r['chunk_count'];
        $r['chunks'] = array_map(static fn (array $c): array => ['position' => (int) $c['position'], 'heading_path' => (string) $c['heading_path'],
            'content' => (string) $c['content'], 'tokens' => (int) $c['tokens']],
            $this->db->select('SELECT position, heading_path, content, tokens FROM kb_chunks WHERE document_id = ? ORDER BY position', [$id]));
        return $r;
    }

    /**
     * Un archivo subido: se convierte a Markdown y se indexa.
     *
     * @param array<string, mixed> $actor
     * @throws KnowledgeException
     */
    public function importFile(array $actor, int $collectionId, string $bytes, string $filename, string $locale, string $ip, string $ua): int
    {
        $doc = Converter::convert($bytes, $filename);
        return $this->create($actor, $collectionId, ['title' => $doc['title'], 'markdown' => $doc['markdown'], 'format' => $doc['format'],
            'source_type' => 'upload', 'original_name' => self::cleanName($filename), 'locale' => $locale], $ip, $ua);
    }

    /**
     * @param array<string, mixed> $actor
     * @param array{title?: string, markdown: string, format?: string, source_type?: string, original_name?: string, locale?: string, source_ref?: string|null, source_version?: string|null} $data
     * @throws KnowledgeException
     */
    public function create(array $actor, int $collectionId, array $data, string $ip, string $ua): int
    {
        $markdown = trim(MarkdownChunker::clean((string) $data['markdown'])) . "\n";
        $title = trim((string) ($data['title'] ?? ''));
        $title = mb_substr($title !== '' ? $title : (MarkdownChunker::title($markdown) ?: t('Documento')), 0, 200);
        $locale = (string) ($data['locale'] ?? '');
        $this->check($collectionId, $markdown, $locale);
        $sha = hash('sha256', $markdown);
        $actorId = isset($actor['id']) ? (int) $actor['id'] : null;
        return $this->db->transaction(function () use ($collectionId, $data, $markdown, $title, $locale, $sha, $actorId, $ip, $ua): int {
            $dup = $this->db->selectOne("SELECT title FROM kb_documents WHERE collection_id = ? AND sha256 = ? AND status <> 'retired'", [$collectionId, $sha]);
            if ($dup !== null) {
                throw new KnowledgeException([t('Ese documento ya está en la colección: «{titulo}».', ['titulo' => (string) $dup['title']])], 409);
            }
            $id = (int) $this->db->insert('kb_documents', [
                'collection_id' => $collectionId, 'title' => $title, 'source_type' => (string) ($data['source_type'] ?? 'text'),
                'source_ref' => $data['source_ref'] ?? null, 'source_version' => $data['source_version'] ?? null, 'original_name' => (string) ($data['original_name'] ?? ''), 'format' => (string) ($data['format'] ?? 'md'),
                'locale' => $locale, 'status' => 'ready', 'markdown' => $markdown, 'sha256' => $sha, 'created_by' => $actorId, 'updated_by' => $actorId,
            ]);
            $chunks = $this->index($id, $collectionId, $title, $markdown);
            $this->audit->record($actorId, 'knowledge.document_added', 'kb_document', (string) $id, ['title' => $title, 'collection' => $collectionId,
                'format' => (string) ($data['format'] ?? 'md'), 'source' => (string) ($data['source_type'] ?? 'text'), 'chunks' => $chunks, 'sha256' => $sha], $ip, $ua);
            return $id;
        });
    }

    /**
     * Documento que se está convirtiendo con IA (V3-b): existe ya, «procesando», para que el panel
     * siga su estado aunque la petición larga se corte. No se busca hasta que está listo.
     *
     * @param array<string, mixed> $actor
     */
    public function startProcessing(array $actor, int $collectionId, string $title, string $originalName, string $locale, string $pdfSha, string $format = 'pdf'): int
    {
        $format = in_array($format, ['pdf', 'image'], true) ? $format : 'pdf';
        $this->check($collectionId, "pendiente\n", $locale);
        $actorId = isset($actor['id']) ? (int) $actor['id'] : null;
        return (int) $this->db->insert('kb_documents', ['collection_id' => $collectionId, 'title' => mb_substr($title !== '' ? $title : t('Documento'), 0, 200),
            'source_type' => 'upload', 'original_name' => self::cleanName($originalName), 'format' => $format, 'locale' => $locale, 'status' => 'processing',
            'markdown' => '', 'sha256' => $pdfSha, 'created_by' => $actorId, 'updated_by' => $actorId]);
    }

    /**
     * Termina una conversión con IA: guarda el Markdown, lo indexa y lo audita (con la conexión
     * usada, nunca el contenido).
     *
     * @param array<string, mixed> $actor
     */
    public function finishProcessing(array $actor, int $id, string $markdown, string $connection, string $ip, string $ua): void
    {
        $markdown = trim(MarkdownChunker::clean($markdown)) . "\n";
        $actorId = isset($actor['id']) ? (int) $actor['id'] : null;
        $this->db->transaction(function () use ($id, $markdown, $connection, $actorId, $ip, $ua): void {
            $row = $this->db->selectOne("SELECT collection_id, title, sha256, format FROM kb_documents WHERE id = ? AND status = 'processing'", [$id])
                ?? throw new KnowledgeException([t('El documento no existe.')], 404);
            if (strlen($markdown) > Converter::MAX_MARKDOWN) {
                throw new KnowledgeException([t('El texto del documento supera {n} MB: divídelo en varios.', ['n' => Converter::MAX_MARKDOWN >> 20])]);
            }
            $title = MarkdownChunker::title($markdown) ?: (string) $row['title'];
            $sha = hash('sha256', $markdown);
            $dup = $this->db->selectOne("SELECT title FROM kb_documents WHERE collection_id = ? AND sha256 = ? AND status <> 'retired' AND id <> ?", [(int) $row['collection_id'], $sha, $id]);
            if ($dup !== null) {
                throw new KnowledgeException([t('Ese documento ya está en la colección: «{titulo}».', ['titulo' => (string) $dup['title']])], 409);
            }
            $this->db->execute("UPDATE kb_documents SET title = ?, markdown = ?, sha256 = ?, status = 'ready', error = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = ?",
                [mb_substr($title, 0, 200), $markdown, $sha, $id]);
            $chunks = $this->index($id, (int) $row['collection_id'], $title, $markdown);
            $this->audit->record($actorId, 'knowledge.document_added', 'kb_document', (string) $id, ['title' => $title, 'collection' => (int) $row['collection_id'],
                'format' => (string) $row['format'], 'source' => 'upload', 'converted_with_ai' => $connection, 'chunks' => $chunks, 'sha256' => $sha], $ip, $ua);
        });
    }

    /** La conversión falló: el documento queda en «error» con el motivo (se puede borrar). */
    public function failProcessing(int $id, string $error): void
    {
        $this->db->execute("UPDATE kb_documents SET status = 'error', error = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'processing'",
            [mb_substr($error, 0, 1000), $id]);
    }

    /** Conversiones que no terminaron (el proceso murió): a «error» tras $minutes. @return int cuántas */
    public function failStale(int $minutes = 60): int
    {
        $stale = $this->db->select("SELECT id FROM kb_documents WHERE status = 'processing' AND updated_at < ?", [$this->db->timestamp(new \DateTimeImmutable('@' . (time() - $minutes * 60)))]);
        foreach ($stale as $r) {
            $this->failProcessing((int) $r['id'], t('La conversión no terminó. Bórralo y vuelve a subir el archivo.'));
        }
        return count($stale);
    }

    /** @return array{status: string, error: string, title: string, chunks: int}|null */
    public function status(int $id): ?array
    {
        $r = $this->db->selectOne('SELECT status, error, title, chunk_count FROM kb_documents WHERE id = ?', [$id]);
        return $r === null ? null : ['status' => (string) $r['status'], 'error' => (string) ($r['error'] ?? ''), 'title' => (string) $r['title'], 'chunks' => (int) $r['chunk_count']];
    }

    /**
     * Cambia el título, la colección, el idioma o el Markdown (este último, versión nueva y
     * fragmentos nuevos).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input title, markdown, locale, collection_id
     * @throws KnowledgeException
     */
    public function update(array $actor, int $id, array $input, string $ip, string $ua): void
    {
        $actorId = isset($actor['id']) ? (int) $actor['id'] : null;
        $this->db->transaction(function () use ($id, $input, $actorId, $ip, $ua): void {
            $row = $this->db->selectOne('SELECT title, collection_id, locale, markdown, sha256, version, status, source_type FROM kb_documents WHERE id = ?', [$id])
                ?? throw new KnowledgeException([t('El documento no existe.')], 404);
            if ((string) $row['status'] === 'processing') {
                throw new KnowledgeException([t('El documento aún se está convirtiendo: espera a que termine.')], 409);
            }
            if (in_array((string) $row['source_type'], self::AUTOMATIC, true)) {
                throw new KnowledgeException([t('Este documento se actualiza solo desde el sitio: edita la página o el producto.')], 409);
            }
            $markdown = trim(MarkdownChunker::clean((string) ($input['markdown'] ?? $row['markdown']))) . "\n";
            $title = mb_substr(trim((string) ($input['title'] ?? '')) ?: (string) $row['title'], 0, 200);
            $collection = isset($input['collection_id']) && ctype_digit((string) $input['collection_id']) ? (int) $input['collection_id'] : (int) $row['collection_id'];
            $locale = (string) ($input['locale'] ?? $row['locale']);
            $this->check($collection, $markdown, $locale);
            $sha = hash('sha256', $markdown);
            $diff = [];
            foreach (['title' => $title, 'locale' => $locale] as $k => $v) {
                if ((string) $row[$k] !== $v) {
                    $diff[$k] = [(string) $row[$k], $v];
                }
            }
            if ((int) $row['collection_id'] !== $collection) {
                $diff['collection'] = [(int) $row['collection_id'], $collection];
            }
            $changed = $sha !== (string) $row['sha256'];
            if ($changed) {
                $diff['sha256'] = [(string) $row['sha256'], $sha];
                $diff['version'] = (int) $row['version'] + 1;
            }
            if ($diff === []) {
                return;
            }
            $this->db->execute('UPDATE kb_documents SET title = ?, collection_id = ?, locale = ?, markdown = ?, sha256 = ?, version = version + ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP, error = NULL WHERE id = ?',
                [$title, $collection, $locale, $markdown, $sha, $changed ? 1 : 0, $actorId, $id]);
            $chunks = $this->index($id, $collection, $title, $markdown);
            $diff['chunks'] = $chunks;
            $this->audit->record($actorId, 'knowledge.document_updated', 'kb_document', (string) $id, $diff, $ip, $ua);
        });
    }

    /** Retira (no se busca, se conserva) o vuelve a poner en uso. @param array<string, mixed> $actor */
    public function setRetired(array $actor, int $id, bool $retired, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $retired, $ip, $ua): void {
            $row = $this->db->selectOne('SELECT title, status FROM kb_documents WHERE id = ?', [$id]) ?? throw new KnowledgeException([t('El documento no existe.')], 404);
            $to = $retired ? 'retired' : 'ready';
            if ((string) $row['status'] === $to || (!$retired && (string) $row['status'] !== 'retired')) {
                return;
            }
            $this->db->execute('UPDATE kb_documents SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?', [$to, $id]);
            $this->audit->record(isset($actor['id']) ? (int) $actor['id'] : null, $retired ? 'knowledge.document_retired' : 'knowledge.document_restored',
                'kb_document', (string) $id, ['title' => (string) $row['title']], $ip, $ua);
        });
    }

    /** @param array<string, mixed> $actor */
    public function delete(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $row = $this->db->selectOne('SELECT title, collection_id FROM kb_documents WHERE id = ?', [$id]) ?? throw new KnowledgeException([t('El documento no existe.')], 404);
            $this->db->execute('DELETE FROM kb_chunks WHERE document_id = ?', [$id]);
            $this->db->execute('DELETE FROM kb_documents WHERE id = ?', [$id]);
            $this->audit->record(isset($actor['id']) ? (int) $actor['id'] : null, 'knowledge.document_deleted', 'kb_document', (string) $id,
                ['title' => (string) $row['title'], 'collection' => (int) $row['collection_id']], $ip, $ua);
        });
    }

    // ------------------------------------------------------------------ búsqueda

    /**
     * Los fragmentos que mejor responden a una pregunta.
     * - Texto completo: score de texto (0–1) = cobertura de los términos en el fragmento (85 %) y
     *   en su título y encabezados (15 %); relevante si la cobertura ≥ RELEVANT.
     * - Con $vector (V3-b2): se suman los vecinos por significado y cada candidato tiene su
     *   similitud coseno; relevante también si similitud ≥ $minSimilarity. score = el mayor de los dos.
     *
     * @param list<int>|null $collectionIds null = todas
     * @param list<float>|null $vector la pregunta como vector normalizado (KnowledgeEmbeddings)
     * @return array{terms: list<string>, results: list<array{chunk_id: int, document_id: int, collection_id: int, title: string, heading_path: string, content: string, score: float, text_score: float, similarity: float|null, relevant: bool, source_url: string|null}>}
     */
    public function search(string $query, ?array $collectionIds = null, int $limit = 5, ?array $vector = null, ?string $model = null, float $minSimilarity = 0.5): array
    {
        $terms = SearchText::terms($query);
        $semantic = $vector !== null && $model !== null;
        if (($terms === [] && !$semantic) || $collectionIds === []) {
            return ['terms' => $terms, 'results' => []];
        }
        $ids = $collectionIds === null ? null : array_values(array_unique(array_map('intval', $collectionIds)));
        $in = $ids === null ? '' : ' AND c.collection_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $d = $this->db->driver();
        $rows = [];
        if ($terms !== []) {
            $q = $d->fullTextQuery($terms);
            foreach ($this->db->select('SELECT c.id, c.document_id, c.collection_id, c.heading_path, c.content, c.search_text, d.title, ' . $d->fullTextRank('c.search_text') . ' AS rank_score
                FROM kb_chunks c JOIN kb_documents d ON d.id = c.document_id WHERE ' . $d->fullTextMatch('c.search_text') . " AND d.status = 'ready'" . $in
                . ' ORDER BY rank_score DESC, c.id LIMIT ' . self::CANDIDATES, array_merge([$q, $q], $ids ?? [])) as $r) {
                $rows[(int) $r['id']] = $r;
            }
        }
        $sims = [];
        if ($semantic) {
            $sims = $this->nearest($vector, $model, $ids);
            $missing = array_values(array_diff(array_keys($sims), array_keys($rows)));
            if ($missing !== []) {
                foreach ($this->db->select('SELECT c.id, c.document_id, c.collection_id, c.heading_path, c.content, c.search_text, d.title, 0 AS rank_score
                    FROM kb_chunks c JOIN kb_documents d ON d.id = c.document_id WHERE c.id IN (' . implode(',', array_fill(0, count($missing), '?')) . ")
                    AND d.status = 'ready'", $missing) as $r) {
                    $rows[(int) $r['id']] = $r;
                }
            }
            // Candidatos del texto completo que no están entre los vecinos: su similitud, de su vector guardado.
            $other = array_values(array_diff(array_keys($rows), array_keys($sims)));
            if ($other !== []) {
                foreach ($this->db->select('SELECT chunk_id, vec FROM kb_embeddings WHERE model = ? AND chunk_id IN (' . implode(',', array_fill(0, count($other), '?')) . ')',
                    array_merge([$model], $other)) as $e) {
                    $sims[(int) $e['chunk_id']] = Vectors::dot($vector, Vectors::decode((string) $e['vec']));
                }
            }
        }
        $out = [];
        foreach ($rows as $id => $r) {
            $cover = $terms === [] ? 0.0 : SearchText::coverage($terms, (string) $r['search_text']);
            $head = $terms === [] ? 0.0 : SearchText::coverage($terms, SearchText::normalize((string) $r['title'] . ' ' . (string) $r['heading_path']));
            $text = round(0.85 * $cover + 0.15 * $head, 3);
            $sim = isset($sims[$id]) ? round(max(0.0, min(1.0, $sims[$id])), 3) : null;
            $out[] = ['chunk_id' => $id, 'document_id' => (int) $r['document_id'], 'collection_id' => (int) $r['collection_id'], 'title' => (string) $r['title'],
                'heading_path' => (string) $r['heading_path'], 'content' => (string) $r['content'], 'score' => max($text, $sim ?? 0.0), 'text_score' => $text,
                'similarity' => $sim, 'relevant' => $cover >= self::RELEVANT || ($sim !== null && $sim >= $minSimilarity), '_rank' => (float) $r['rank_score']];
        }
        usort($out, static fn (array $a, array $b): int => [$b['score'], $b['_rank'], $a['chunk_id']] <=> [$a['score'], $a['_rank'], $b['chunk_id']]);
        $out = array_map(static function (array $r): array {
            unset($r['_rank']);
            return $r;
        }, array_slice($out, 0, max(1, min($limit, 20))));
        return ['terms' => $terms, 'results' => $this->withSources($out)];
    }

    /**
     * Los fragmentos más parecidos a un vector: en SQL con pgvector (índice HNSW) o, si no, en
     * PHP con los vectores guardados.
     *
     * @param list<float> $vector
     * @param list<int>|null $ids colecciones
     * @return array<int, float> chunk_id => similitud coseno, de mayor a menor
     */
    private function nearest(array $vector, string $model, ?array $ids): array
    {
        $in = $ids === null ? '' : ' AND e.collection_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $from = " FROM kb_embeddings e JOIN kb_chunks c ON c.id = e.chunk_id JOIN kb_documents d ON d.id = c.document_id WHERE e.model = ? AND d.status = 'ready'" . $in;
        $d = $this->db->driver();
        $out = [];
        if ($d->vectorIndex($this->db)) {
            foreach ($this->db->select('SELECT e.chunk_id, ' . $d->vectorDistance('e.vec') . ' AS dist' . $from . ' ORDER BY dist LIMIT ' . self::CANDIDATES,
                array_merge([Vectors::encode($vector), $model], $ids ?? [])) as $r) {
                $out[(int) $r['chunk_id']] = 1.0 - (float) $r['dist'];
            }
            return $out;
        }
        foreach ($this->db->select('SELECT e.chunk_id, e.vec' . $from, array_merge([$model], $ids ?? [])) as $r) {
            $out[(int) $r['chunk_id']] = Vectors::dot($vector, Vectors::decode((string) $r['vec']));
        }
        arsort($out);
        return array_slice($out, 0, self::CANDIDATES, true);
    }

    // ------------------------------------------------------------------ fuentes automáticas (V3-b2)

    /**
     * Crea o actualiza un documento automático por su source_ref. Solo se reescribe (versión +1 y
     * nuevos fragmentos) si cambian el texto, el título, el idioma o la ruta.
     *
     * @param array{type: string, title: string, markdown: string, locale: string, url: string} $doc
     * @return 'added'|'updated'|'unchanged'
     */
    public function syncSource(int $collectionId, string $ref, array $doc): string
    {
        $markdown = trim(MarkdownChunker::clean($doc['markdown'])) . "\n";
        if (strlen($markdown) > Converter::MAX_MARKDOWN) {
            $markdown = mb_strcut($markdown, 0, Converter::MAX_MARKDOWN) . "\n";
        }
        $title = mb_substr(trim($doc['title']) !== '' ? trim($doc['title']) : t('Documento'), 0, 200);
        $sha = hash('sha256', $markdown);
        return $this->db->transaction(function () use ($collectionId, $ref, $doc, $markdown, $title, $sha): string {
            $row = $this->db->selectOne('SELECT id, collection_id, title, sha256, locale, source_url, version FROM kb_documents WHERE source_ref = ?', [$ref]);
            if ($row === null) {
                $id = (int) $this->db->insert('kb_documents', ['collection_id' => $collectionId, 'title' => $title, 'source_type' => $doc['type'], 'source_ref' => $ref,
                    'source_url' => $doc['url'], 'format' => 'md', 'locale' => $doc['locale'], 'status' => 'ready', 'markdown' => $markdown, 'sha256' => $sha]);
                $this->index($id, $collectionId, $title, $markdown);
                return 'added';
            }
            $id = (int) $row['id'];
            if ((string) $row['sha256'] === $sha && (string) $row['title'] === $title && (string) $row['locale'] === $doc['locale']
                && (string) $row['source_url'] === $doc['url'] && (int) $row['collection_id'] === $collectionId) {
                return 'unchanged';
            }
            $this->db->execute('UPDATE kb_documents SET collection_id = ?, title = ?, markdown = ?, sha256 = ?, locale = ?, source_url = ?, version = ? WHERE id = ?',
                [$collectionId, $title, $markdown, $sha, $doc['locale'], $doc['url'], (int) $row['version'] + 1, $id]); // un documento retirado sigue retirado
            $this->index($id, $collectionId, $title, $markdown);
            return 'updated';
        });
    }

    /**
     * Borra los documentos automáticos de una colección que ya no están en el sitio.
     *
     * @param list<string> $keep source_ref vigentes
     * @return int cuántos
     */
    public function pruneSources(int $collectionId, array $keep): int
    {
        $keep = array_flip($keep);
        $n = 0;
        foreach ($this->db->select('SELECT id, source_ref FROM kb_documents WHERE collection_id = ? AND source_ref IS NOT NULL', [$collectionId]) as $row) {
            if (!isset($keep[(string) $row['source_ref']])) {
                $this->db->transaction(function () use ($row): void {
                    $this->db->execute('DELETE FROM kb_chunks WHERE document_id = ?', [(int) $row['id']]);
                    $this->db->execute('DELETE FROM kb_documents WHERE id = ?', [(int) $row['id']]);
                });
                $n++;
            }
        }
        return $n;
    }

    // ------------------------------------------------------------------ interno

    /**
     * Enlace público de la fuente de cada resultado (V3-b2), relativo a la raíz del sitio, para que
     * el asistente cite con enlace: el original en la biblioteca de medios o la página o ficha de
     * una fuente automática. Nunca los originales privados.
     *
     * @param list<array<string, mixed>> $results
     * @return list<array<string, mixed>>
     */
    private function withSources(array $results): array
    {
        $ids = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['document_id'], $results)));
        $urls = [];
        if ($ids !== []) {
            foreach ($this->db->select('SELECT d.id, d.source_url, m.variants FROM kb_documents d LEFT JOIN media m ON m.id = d.media_id WHERE d.id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $row) {
                $variants = is_string($row['variants']) ? json_decode($row['variants'], true) : $row['variants'];
                $urls[(int) $row['id']] = isset($variants[0]['path']) ? '/media/' . $variants[0]['path'] : ($row['source_url'] !== null && $row['source_url'] !== '' ? (string) $row['source_url'] : null);
            }
        }
        return array_map(static fn (array $r): array => $r + ['source_url' => $urls[(int) $r['document_id']] ?? null], $results);
    }

    private function check(int $collectionId, string $markdown, string $locale): void
    {
        $errors = [];
        $collection = $this->db->selectOne('SELECT id, source FROM kb_collections WHERE id = ?', [$collectionId]);
        if ($collection === null) {
            $errors[] = t('La colección no existe.');
        } elseif ($collection['source'] !== null) {
            $errors[] = t('Esta colección se llena sola desde el sitio: sube los documentos a otra.');
        }
        if (trim($markdown) === '') {
            $errors[] = t('El documento está vacío.');
        } elseif (strlen($markdown) > Converter::MAX_MARKDOWN) {
            $errors[] = t('El texto del documento supera {n} MB: divídelo en varios.', ['n' => Converter::MAX_MARKDOWN >> 20]);
        }
        if ($locale !== '' && !preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $locale)) {
            $errors[] = t('Idioma no válido.');
        }
        if ($errors !== []) {
            throw new KnowledgeException($errors);
        }
    }

    /** Vuelve a partir el documento en fragmentos. @return int cuántos */
    private function index(int $documentId, int $collectionId, string $title, string $markdown): int
    {
        $chunks = MarkdownChunker::chunk($markdown);
        $this->db->execute('DELETE FROM kb_chunks WHERE document_id = ?', [$documentId]);
        foreach ($chunks as $i => $c) {
            $this->db->insert('kb_chunks', ['document_id' => $documentId, 'collection_id' => $collectionId, 'position' => $i, 'heading_path' => $c['heading_path'],
                'content' => $c['content'], 'tokens' => $c['tokens'], 'search_text' => SearchText::normalize($title . ' ' . $c['heading_path'] . ' ' . $c['content'])]);
        }
        $this->db->execute('UPDATE kb_documents SET chunk_count = ? WHERE id = ?', [count($chunks), $documentId]);
        return count($chunks);
    }

    private function uniqueSlug(string $name): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', str_replace(' ', '-', SearchText::normalize($name))), '-');
        $base = substr($base !== '' && preg_match('/^[a-z0-9]/', $base) ? $base : 'coleccion', 0, 50);
        $slug = $base;
        for ($n = 2; $this->db->selectOne('SELECT id FROM kb_collections WHERE slug = ?', [$slug]) !== null; $n++) {
            $slug = $base . '-' . $n;
        }
        return $slug;
    }

    public static function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        return mb_substr($name !== '' ? $name : 'archivo', 0, 200);
    }
}
