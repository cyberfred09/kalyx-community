<?php
declare(strict_types=1);

namespace Kalyx\Domain\Media;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;

defined('KALYX_ENTRY') || exit;

/**
 * Subida de vídeos por trozos (ADR-0026): funciona con los límites de cualquier hosting
 * (cada petición ≤ 4 MB) y se puede reanudar. El cliente recibe un token de un solo uso
 * (en la BD solo se guarda su sha256); cada trozo debe empezar exactamente donde acabó el
 * anterior. Al completarse, el archivo se valida (VideoInspector, o DocumentInspector para los
 * documentos de V3-b2) y pasa a public/media.
 */
final class VideoUploadService
{
    public const MAX_BYTES = 100 * 1024 * 1024;
    public const CHUNK_BYTES = 4 * 1024 * 1024;
    public const MAX_ACTIVE = 3;
    public const TTL_HOURS = 24;

    public function __construct(
        private readonly Connection $db,
        private readonly MediaRepository $media,
        private readonly MediaStorage $storage,
        private readonly VideoInspector $inspector,
        private readonly AuditTrail $audit,
        private readonly DocumentInspector $documents = new DocumentInspector(),
    ) {
    }

    /**
     * @param array<string, mixed> $actor
     * @return array{token: string, chunk_bytes: int}
     */
    public function start(array $actor, string $name, int $bytes): array
    {
        if ($bytes < 1) {
            throw new MediaException([t('El archivo está vacío.')]);
        }
        $document = DocumentInspector::extensionOf($name) !== null;
        if ($document && $bytes > DocumentInspector::MAX_BYTES) {
            throw new MediaException([t('El documento supera el máximo de {n} MB.', ['n' => DocumentInspector::MAX_BYTES >> 20])], 413);
        }
        if ($bytes > self::MAX_BYTES) {
            throw new MediaException([t('El vídeo supera el máximo de {n} MB.', ['n' => self::MAX_BYTES >> 20])], 413);
        }
        if (!$document && !preg_match('/\.(mp4|m4v|webm)$/i', $name)) {
            throw new MediaException([t('Tipo de archivo no admitido. Se aceptan vídeos MP4 (H.264) y WebM, y documentos PDF, Word, Excel, PowerPoint, OpenDocument, CSV y texto.')], 415);
        }
        $this->purgeExpired();
        $userId = (int) $actor['id'];
        if ((int) $this->db->scalar('SELECT COUNT(*) FROM media_uploads WHERE user_id = ?', [$userId]) >= self::MAX_ACTIVE) {
            throw new MediaException([t('Ya tienes {n} subidas de vídeo en curso: termina alguna antes.', ['n' => self::MAX_ACTIVE])], 429);
        }
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $this->db->insert('media_uploads', [
            'token_hash' => $hash,
            'user_id' => $userId,
            'original_name' => MediaService::cleanName($name),
            'bytes_expected' => $bytes,
            'expires_at' => $this->db->timestamp(new \DateTimeImmutable('+' . self::TTL_HOURS . ' hours')),
        ], 'token_hash');
        $this->storage->writeUploadPart($hash, '');
        return ['token' => $token, 'chunk_bytes' => self::CHUNK_BYTES];
    }

    /**
     * Añade un trozo. Devuelve el progreso o, con el último, el medio creado.
     *
     * @param array<string, mixed> $actor
     * @return array{received: int, expected: int, media: array<string, mixed>|null, duplicate: bool}
     */
    public function append(array $actor, string $token, int $offset, string $chunk, string $ip, string $ua): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            throw new MediaException([t('Subida no encontrada o caducada.')], 404);
        }
        $hash = hash('sha256', $token);
        // Bloqueo de la fila durante el trozo: dos peticiones simultáneas no pueden escribir a la vez.
        [$size, $expected, $name] = $this->db->transaction(function () use ($actor, $hash, $offset, $chunk): array {
            $row = $this->db->selectOne('SELECT * FROM media_uploads WHERE token_hash = ? AND user_id = ? AND expires_at > CURRENT_TIMESTAMP FOR UPDATE',
                [$hash, (int) $actor['id']]);
            if ($row === null) {
                throw new MediaException([t('Subida no encontrada o caducada.')], 404);
            }
            $received = (int) $row['bytes_received'];
            $expected = (int) $row['bytes_expected'];
            if ($offset !== $received) {
                // El cliente reanuda desde aquí (p. ej. tras perder la conexión).
                throw new MediaException([t('El trozo no continúa la subida: se esperaba la posición {n}.', ['n' => $received])], 409);
            }
            if ($chunk === '' || strlen($chunk) > self::CHUNK_BYTES || $received + strlen($chunk) > $expected) {
                throw new MediaException([t('Trozo de subida no válido.')], 422);
            }
            $size = $this->storage->appendUploadPart($hash, $chunk, $received);
            $this->db->execute('UPDATE media_uploads SET bytes_received = ? WHERE token_hash = ?', [$size, $hash]);
            return [$size, $expected, (string) $row['original_name']];
        });
        if ($size < $expected) {
            return ['received' => $size, 'expected' => $expected, 'media' => null, 'duplicate' => false];
        }
        $result = $this->finish($actor, $hash, $name, $ip, $ua);
        return ['received' => $size, 'expected' => $expected] + $result;
    }

    /**
     * @param array<string, mixed> $actor
     * @return array{media: array<string, mixed>, duplicate: bool}
     */
    private function finish(array $actor, string $hash, string $name, string $ip, string $ua): array
    {
        try {
            return $this->store($actor, $this->storage->uploadPartPath($hash), $name, $ip, $ua);
        } finally {
            $this->db->execute('DELETE FROM media_uploads WHERE token_hash = ?', [$hash]);
            $this->storage->deleteUploadPart($hash);
        }
    }

    /**
     * Añade a la biblioteca un documento que ya está en el servidor (V3-b2: el original de un
     * documento de conocimiento). Se valida igual que una subida; $path no se modifica.
     *
     * @param array<string, mixed> $actor
     * @return array{media: array<string, mixed>, duplicate: bool}
     * @throws MediaException
     */
    public function importDocument(array $actor, string $path, string $name, string $ip, string $ua): array
    {
        if (DocumentInspector::extensionOf($name) === null) {
            throw new MediaException([t('Tipo de documento no admitido.')], 415);
        }
        $copy = $this->storage->uploadPartPath(hash('sha256', random_bytes(32)));
        if (!@copy($path, $copy)) {
            throw new MediaException([t('No se pudo guardar el archivo: revisa los permisos y el espacio en disco.')], 500);
        }
        try {
            return $this->store($actor, $copy, MediaService::cleanName($name), $ip, $ua);
        } finally {
            @unlink($copy);
        }
    }

    /**
     * Valida el archivo completo y lo pasa a public/media (lo mueve: $part deja de existir).
     *
     * @param array<string, mixed> $actor
     * @return array{media: array<string, mixed>, duplicate: bool}
     */
    private function store(array $actor, string $part, string $name, string $ip, string $ua): array
    {
        $document = DocumentInspector::extensionOf($name) !== null;
        $info = $document
            ? $this->documents->inspect($part, $name) + ['width' => null, 'height' => null, 'duration_ms' => null]
            : $this->inspector->inspect($part);
        $kind = $document ? 'document' : 'video';
        $sha = (string) hash_file('sha256', $part);
        $existing = $this->media->findBySha($sha);
        if ($existing !== null) {
            return ['media' => $existing, 'duplicate' => true];
        }
        $relative = MediaStorage::base($sha) . '.' . $info['ext'];
        $bytes = $this->storage->movePublic($part, $relative);
        try {
            $media = $this->db->transaction(function () use ($actor, $info, $kind, $sha, $name, $relative, $bytes, $ip, $ua): array {
                $id = $this->media->insert([
                    'kind' => $kind, 'mime' => $info['mime'], 'width' => $info['width'], 'height' => $info['height'],
                    'duration_ms' => $info['duration_ms'], 'bytes' => $bytes, 'sha256' => $sha, 'original_name' => $name,
                    'variants' => [['w' => $info['width'] ?? 0, 'h' => $info['height'] ?? 0, 'path' => $relative, 'bytes' => $bytes, 'type' => $info['ext']]],
                    'master_path' => '', 'uploaded_by' => (int) $actor['id'],
                ]);
                $this->audit->record((int) $actor['id'], 'media.uploaded', 'media', (string) $id,
                    ['kind' => $kind, 'name' => $name, 'bytes' => $bytes, 'sha256' => $sha], $ip, $ua);
                return $this->media->find($id) ?? throw new \LogicException('Medio recién creado no encontrado.');
            });
        } catch (\Throwable $e) {
            $this->storage->delete([$relative], []);
            throw $e;
        }
        return ['media' => $media, 'duplicate' => false];
    }

    /**
     * Subidas caducadas: fuera la fila y el archivo parcial; y también los parciales huérfanos
     * (sin fila) con más de TTL sin tocarse. Se llama al empezar una subida y desde
     * `php kalyx media:purge-uploads` (cron), para que el disco no dependa de nuevas subidas
     * (revisión de seguridad L3, B2).
     *
     * @return int subidas y archivos eliminados
     */
    public function purgeExpired(): int
    {
        $rows = $this->db->select('SELECT token_hash FROM media_uploads WHERE expires_at <= CURRENT_TIMESTAMP');
        foreach ($rows as $row) {
            $this->storage->deleteUploadPart((string) $row['token_hash']);
        }
        $deleted = $this->db->execute('DELETE FROM media_uploads WHERE expires_at <= CURRENT_TIMESTAMP');
        foreach ($this->storage->staleUploadParts(self::TTL_HOURS * 3600) as $hash) {
            if ($this->db->scalar('SELECT 1 FROM media_uploads WHERE token_hash = ?', [$hash]) === null) {
                $this->storage->deleteUploadPart($hash);
                $deleted++;
            }
        }
        return $deleted;
    }
}
