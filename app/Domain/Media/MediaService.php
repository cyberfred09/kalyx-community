<?php
declare(strict_types=1);

namespace Kalyx\Domain\Media;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;

defined('KALYX_ENTRY') || exit;

/**
 * Casos de uso de la biblioteca de medios (ADR-0025, ADR-0027): subir, editar el texto
 * alternativo y el título, y borrar (nunca un medio en uso). Cada cambio se audita en la
 * misma transacción. Los archivos se escriben antes de la fila y se limpian si falla.
 */
final class MediaService
{
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
    public const MAX_ALT = 300;
    public const MAX_TITLE = 200;

    public function __construct(
        private readonly Connection $db,
        private readonly MediaRepository $media,
        private readonly MediaStorage $storage,
        private readonly ImageProcessor $images,
        private readonly AuditTrail $audit,
    ) {
    }

    /**
     * Sube una imagen o un GIF.
     *
     * @param array<string, mixed> $actor
     * @return array{media: array<string, mixed>, duplicate: bool}
     * @throws MediaException
     */
    public function upload(array $actor, string $bytes, string $originalName, string $ip, string $ua): array
    {
        if ($bytes === '') {
            throw new MediaException([t('El archivo está vacío.')]);
        }
        if (strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new MediaException([t('El archivo supera el máximo de {n} MB.', ['n' => self::MAX_IMAGE_BYTES >> 20])], 413);
        }
        $sha = hash('sha256', $bytes);
        if (($existing = $this->media->findBySha($sha)) !== null) {
            return ['media' => $existing, 'duplicate' => true];
        }

        $info = $this->images->inspect($bytes);
        $base = MediaStorage::base($sha);
        $written = ['public' => [], 'private' => []];
        try {
            $row = $info['mime'] === 'image/gif' ? $this->storeGif($bytes, $base, $written) : null;
            $row ??= $this->storeImage($bytes, $info['mime'], $base, $written);
            $row += [
                'sha256' => $sha,
                'original_name' => self::cleanName($originalName),
                'uploaded_by' => (int) $actor['id'],
            ];
            $media = $this->db->transaction(function () use ($row, $actor, $ip, $ua): array {
                $id = $this->media->insert($row);
                $this->audit->record((int) $actor['id'], 'media.uploaded', 'media', (string) $id, [
                    'kind' => $row['kind'], 'name' => $row['original_name'], 'bytes' => $row['bytes'], 'sha256' => $row['sha256'],
                ], $ip, $ua);
                return $this->media->find($id) ?? throw new \LogicException('Medio recién creado no encontrado.');
            });
            return ['media' => $media, 'duplicate' => false];
        } catch (\Throwable $e) {
            $this->storage->delete($written['public'], $written['private']);
            // Dos subidas simultáneas del mismo archivo: gana la primera y esta la reutiliza.
            if ($e instanceof \PDOException && ($existing = $this->media->findBySha($sha)) !== null) {
                return ['media' => $existing, 'duplicate' => true];
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $actor
     * @return array<string, mixed> medio actualizado
     */
    public function updateMeta(array $actor, int $id, string $alt, string $title, string $ip, string $ua): array
    {
        $alt = self::cleanText($alt);
        $title = self::cleanText($title);
        $errors = [];
        if (mb_strlen($alt) > self::MAX_ALT) {
            $errors[] = t('El texto alternativo admite como máximo {n} caracteres.', ['n' => self::MAX_ALT]);
        }
        if (mb_strlen($title) > self::MAX_TITLE) {
            $errors[] = t('El título admite como máximo {n} caracteres.', ['n' => self::MAX_TITLE]);
        }
        if ($errors !== []) {
            throw new MediaException($errors);
        }
        return $this->db->transaction(function () use ($actor, $id, $alt, $title, $ip, $ua): array {
            $media = $this->media->find($id, true) ?? throw new MediaException([t('El archivo no existe.')], 404);
            $diff = [];
            foreach (['alt' => $alt, 'title' => $title] as $k => $v) {
                if ($media[$k] !== $v) {
                    $diff[$k] = [$media[$k], $v];
                }
            }
            if ($diff === []) {
                return $media;
            }
            $this->media->updateMeta($id, $alt, $title);
            $this->audit->record((int) $actor['id'], 'media.updated', 'media', (string) $id, $diff, $ip, $ua);
            return $this->media->find($id) ?? $media;
        });
    }

    /**
     * Borra un medio que no esté en uso (borrador, versión publicada o parte).
     *
     * @param array<string, mixed> $actor
     * @throws MediaException 409 con la lista de usos si está en uso
     */
    public function delete(array $actor, int $id, string $ip, string $ua): void
    {
        $media = $this->db->transaction(function () use ($actor, $id, $ip, $ua): array {
            $media = $this->media->find($id, true) ?? throw new MediaException([t('El archivo no existe.')], 404);
            $blocking = array_values(array_filter($this->media->usages($id), static fn (array $u): bool => $u['blocking']));
            if ($blocking !== []) {
                throw new MediaException([t('No se puede borrar: se está usando. Quítalo antes de esas páginas, partes o productos.')], 409, $blocking);
            }
            $this->media->delete($id);
            $this->audit->record((int) $actor['id'], 'media.deleted', 'media', (string) $id, [
                'kind' => $media['kind'], 'name' => $media['original_name'], 'sha256' => $media['sha256'],
            ], $ip, $ua);
            return $media;
        });
        // Tras confirmar: los archivos ya no los referencia nadie.
        $this->storage->delete(array_column($media['variants'], 'path'), [$media['master_path']]);
    }

    /**
     * @param array{public: list<string>, private: list<string>} $written
     * @return array<string, mixed>
     */
    private function storeImage(string $bytes, string $mime, string $base, array &$written): array
    {
        $result = $this->images->process($bytes, $mime);
        $master = $base . '.webp';
        $written['private'][] = $master;
        $this->storage->writePrivate($master, $result['master']);
        $variants = [];
        foreach ($result['variants'] as $v) {
            $path = "{$base}-{$v['w']}.webp";
            $written['public'][] = $path;
            $variants[] = ['w' => $v['w'], 'h' => $v['h'], 'path' => $path, 'bytes' => $this->storage->writePublic($path, $v['bytes']), 'type' => 'webp'];
        }
        return [
            'kind' => 'image', 'mime' => 'image/webp', 'width' => $result['width'], 'height' => $result['height'],
            'bytes' => strlen($result['master']), 'variants' => $variants, 'master_path' => $master,
        ];
    }

    /**
     * GIF: si es animado se reescribe (M3) y se guarda como GIF, con póster WebP del primer
     * fotograma; si tiene un solo fotograma se trata como una imagen más.
     *
     * @param array{public: list<string>, private: list<string>} $written
     * @return array<string, mixed>|null null si es estático
     */
    private function storeGif(string $bytes, string $base, array &$written): ?array
    {
        $gif = GifSanitizer::sanitize($bytes);
        if ($gif['frames'] < 2) {
            return null;
        }
        $poster = $this->images->process($gif['bytes'], 'image/gif');
        $master = $base . '.gif';
        $written['private'][] = $master;
        $this->storage->writePrivate($master, $gif['bytes']);
        $public = $base . '.gif';
        $written['public'][] = $public;
        $variants = [['w' => $gif['width'], 'h' => $gif['height'], 'path' => $public, 'bytes' => $this->storage->writePublic($public, $gif['bytes']), 'type' => 'gif']];
        foreach ($poster['variants'] as $v) {
            $path = "{$base}-{$v['w']}.webp";
            $written['public'][] = $path;
            $variants[] = ['w' => $v['w'], 'h' => $v['h'], 'path' => $path, 'bytes' => $this->storage->writePublic($path, $v['bytes']), 'type' => 'webp'];
        }
        return [
            'kind' => 'gif', 'mime' => 'image/gif', 'width' => $gif['width'], 'height' => $gif['height'],
            'duration_ms' => $gif['duration_ms'], 'bytes' => strlen($gif['bytes']), 'variants' => $variants, 'master_path' => $master,
        ];
    }

    /** Nombre original solo para mostrar: sin rutas, sin caracteres de control, máx. 255. */
    public static function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\x00-\x1F\x7F]+/u', '', mb_scrub($name, 'UTF-8'));
        return mb_substr(trim($name), 0, 255);
    }

    private static function cleanText(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_scrub(str_replace("\0", '', $text), 'UTF-8')));
    }
}
