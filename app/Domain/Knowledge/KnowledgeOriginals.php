<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Media\DocumentInspector;
use Kalyx\Domain\Media\MediaException;
use Kalyx\Domain\Media\VideoUploadService;

defined('KALYX_ENTRY') || exit;

/**
 * El archivo original de un documento de conocimiento (v3, V3-b2), opcional al subirlo:
 * - 'public': a la biblioteca de medios (enlace público que los asistentes pueden citar).
 *   Solo formatos que admite la biblioteca y nunca en colecciones internas;
 * - 'private': storage/app/knowledge/{uuid} (0600), fuera de la web; lo descarga quien tenga
 *   knowledge.manage, como los archivos de los productos digitales.
 */
final class KnowledgeOriginals
{
    public const MODES = ['none', 'public', 'private'];

    public function __construct(
        private readonly Connection $db,
        private readonly AuditTrail $audit,
        private readonly VideoUploadService $media,
        private readonly string $dir,
    ) {
    }

    /**
     * Comprueba al empezar la subida que el modo es posible (antes de recibir el archivo).
     *
     * @throws KnowledgeException
     */
    public function check(string $mode, string $filename, int $collectionId): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new KnowledgeException([t('Opción no válida para el original.')]);
        }
        if ($mode !== 'public') {
            return;
        }
        if (DocumentInspector::extensionOf($filename) === null) {
            throw new KnowledgeException([t('Los archivos {tipo} no se pueden publicar en la biblioteca de medios: guárdalo como privado.', ['tipo' => strtoupper(pathinfo($filename, PATHINFO_EXTENSION))])]);
        }
        $internal = $this->db->selectOne('SELECT is_internal FROM kb_collections WHERE id = ?', [$collectionId]);
        if ($internal !== null && in_array($internal['is_internal'], [true, 1, '1', 't'], true)) {
            throw new KnowledgeException([t('La colección es interna: su original solo se puede guardar como privado.')]);
        }
    }

    /**
     * Guarda el original y lo enlaza al documento. Un fallo aquí no deshace el documento: se
     * devuelve el aviso para mostrarlo.
     *
     * @param array<string, mixed> $actor
     * @return string|null aviso si no se pudo guardar
     */
    public function attach(array $actor, int $documentId, string $bytes, string $filename, string $mode, string $ip, string $ua): ?string
    {
        if ($mode === 'none' || !in_array($mode, self::MODES, true)) {
            return null;
        }
        $actorId = isset($actor['id']) ? (int) $actor['id'] : null;
        try {
            if ($mode === 'public') {
                $tmp = $this->folder() . '/.parts/' . bin2hex(random_bytes(16)) . '.orig';
                if (@file_put_contents($tmp, $bytes) === false) {
                    throw new KnowledgeException([t('No se puede guardar el archivo: revisa los permisos de {carpeta}.', ['carpeta' => 'storage/app/knowledge'])], 500);
                }
                try {
                    $media = $this->media->importDocument($actor, $tmp, $filename, $ip, $ua)['media'];
                } finally {
                    @unlink($tmp);
                }
                $this->db->transaction(function () use ($documentId, $media, $actorId, $ip, $ua): void {
                    $this->db->execute('UPDATE kb_documents SET media_id = ? WHERE id = ?', [(int) $media['id'], $documentId]);
                    $this->audit->record($actorId, 'knowledge.original_saved', 'kb_document', (string) $documentId, ['mode' => 'public', 'media' => (int) $media['id']], $ip, $ua);
                });
                return null;
            }
            $uuid = self::uuid();
            $path = $this->folder() . '/' . $uuid;
            if (@file_put_contents($path, $bytes) === false) {
                throw new KnowledgeException([t('No se puede guardar el archivo: revisa los permisos de {carpeta}.', ['carpeta' => 'storage/app/knowledge'])], 500);
            }
            @chmod($path, 0600);
            try {
                $this->db->transaction(function () use ($documentId, $uuid, $bytes, $filename, $actorId, $ip, $ua): void {
                    $old = $this->db->selectOne('SELECT original_path FROM kb_documents WHERE id = ?', [$documentId]);
                    $this->db->execute('UPDATE kb_documents SET original_path = ?, original_mime = ?, original_bytes = ? WHERE id = ?',
                        [$uuid, self::mime($filename), strlen($bytes), $documentId]);
                    $this->audit->record($actorId, 'knowledge.original_saved', 'kb_document', (string) $documentId, ['mode' => 'private', 'bytes' => strlen($bytes)], $ip, $ua);
                    if (is_string($old['original_path'] ?? null)) {
                        $this->removeFile($old['original_path']);
                    }
                });
            } catch (\Throwable $e) {
                @unlink($path);
                throw $e;
            }
            return null;
        } catch (KnowledgeException|MediaException $e) {
            return t('El documento se guardó, pero no su original: {motivo}', ['motivo' => implode(' ', $e->messages())]);
        }
    }

    /**
     * El original privado para descargarlo (el permiso lo comprueba la ruta).
     *
     * @param array<string, mixed> $actor
     * @return array{path: string, name: string, mime: string, bytes: int}|null
     */
    public function download(array $actor, int $documentId, string $ip, string $ua): ?array
    {
        $row = $this->db->selectOne('SELECT original_path, original_mime, original_name, title FROM kb_documents WHERE id = ?', [$documentId]);
        $uuid = (string) ($row['original_path'] ?? '');
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid) || !is_file($path = $this->dir . '/' . $uuid)) {
            return null;
        }
        $this->audit->record(isset($actor['id']) ? (int) $actor['id'] : null, 'knowledge.original_downloaded', 'kb_document', (string) $documentId, [], $ip, $ua);
        $name = (string) $row['original_name'] !== '' ? (string) $row['original_name'] : (string) $row['title'];
        return ['path' => $path, 'name' => $name, 'mime' => (string) ($row['original_mime'] ?? 'application/octet-stream'), 'bytes' => (int) filesize($path)];
    }

    /** El uuid del original privado de un documento, para borrarlo después que el documento. */
    public function privatePath(int $documentId): ?string
    {
        $row = $this->db->selectOne('SELECT original_path FROM kb_documents WHERE id = ?', [$documentId]);
        return is_string($row['original_path'] ?? null) ? $row['original_path'] : null;
    }

    /** Borra el original privado de un documento que se va a borrar o ya se borró. */
    public function removeFile(?string $uuid): void
    {
        if ($uuid !== null && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid)) {
            @unlink($this->dir . '/' . $uuid);
        }
    }

    /**
     * Originales privados sin documento (p. ej. tras borrar una colección entera), con más de un
     * día: se borran. Tarea periódica knowledge.uploads.
     *
     * @return int cuántos
     */
    public function purgeOrphans(): int
    {
        if (!is_dir($this->dir)) {
            return 0;
        }
        $n = 0;
        foreach (scandir($this->dir) ?: [] as $f) {
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $f) || (int) @filemtime($this->dir . '/' . $f) > time() - 86400) {
                continue;
            }
            if ($this->db->selectOne('SELECT id FROM kb_documents WHERE original_path = ?', [$f]) === null && @unlink($this->dir . '/' . $f)) {
                $n++;
            }
        }
        return $n;
    }

    public static function mime(string $filename): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return DocumentInspector::TYPES[$ext] ?? match ($ext) {
            'md', 'markdown' => 'text/markdown',
            'html', 'htm' => 'text/html',
            default => 'application/octet-stream',
        };
    }

    private function folder(): string
    {
        foreach ([$this->dir, $this->dir . '/.parts'] as $d) {
            if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) {
                throw new KnowledgeException([t('No se puede guardar el archivo: revisa los permisos de {carpeta}.', ['carpeta' => 'storage/app/knowledge'])], 500);
            }
        }
        return $this->dir;
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
