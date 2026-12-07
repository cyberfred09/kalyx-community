<?php
declare(strict_types=1);

namespace Kalyx\Domain\Media;

defined('KALYX_ENTRY') || exit;

/**
 * Archivos de medios en disco (ADR-0025): derivados públicos en public/media y maestros en
 * storage/media. Las rutas las genera siempre el servidor (AAAA/MM/<prefijo del sha256>…),
 * nunca a partir del nombre que trae la subida.
 */
final class MediaStorage
{
    /** Extensiones de los archivos de medios (imágenes, vídeos y, desde V3-b2, documentos). */
    public const EXTENSIONS = 'webp|gif|mp4|webm|pdf|docx|xlsx|pptx|odt|ods|odp|csv|txt';
    private const RELATIVE = '#^\d{4}/\d{2}/[a-f0-9]{20}(?:-\d{1,4})?\.(?:' . self::EXTENSIONS . ')$#';

    public function __construct(
        private readonly string $publicDir,
        private readonly string $privateDir,
    ) {
    }

    public static function forRoot(string $root): self
    {
        return new self($root . '/public/media', $root . '/storage/media');
    }

    /** Carpeta relativa y prefijo del nombre para un medio nuevo. */
    public static function base(string $sha256, ?\DateTimeImmutable $now = null): string
    {
        return ($now ?? new \DateTimeImmutable())->format('Y/m') . '/' . substr($sha256, 0, 20);
    }

    public function writePublic(string $relative, string $bytes): int
    {
        return $this->write($this->publicDir, $relative, $bytes);
    }

    public function writePrivate(string $relative, string $bytes): int
    {
        return $this->write($this->privateDir, $relative, $bytes);
    }

    /** @param list<string> $public @param list<string> $private */
    public function delete(array $public, array $private): void
    {
        foreach ([[$this->publicDir, $public], [$this->privateDir, $private]] as [$dir, $paths]) {
            foreach ($paths as $relative) {
                if (preg_match(self::RELATIVE, $relative)) {
                    @unlink($dir . '/' . $relative);
                }
            }
        }
    }

    // ------------------------------------------------------------ Subidas por trozos (vídeo)

    public function uploadPartPath(string $tokenHash): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $tokenHash)) {
            throw new \LogicException('Identificador de subida no válido.');
        }
        return $this->privateDir . '/uploads/' . $tokenHash . '.part';
    }

    public function writeUploadPart(string $tokenHash, string $bytes): void
    {
        $path = $this->uploadPartPath($tokenHash);
        if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 02770, true) && !is_dir(dirname($path))) {
            throw new MediaException([t('No se pudo preparar la subida: revisa los permisos de storage/media.')], 500);
        }
        if (@file_put_contents($path, $bytes, LOCK_EX) === false) {
            throw new MediaException([t('No se pudo preparar la subida.')], 500);
        }
    }

    /** Añade un trozo comprobando que el archivo mide exactamente $offset. Devuelve el tamaño nuevo. */
    public function appendUploadPart(string $tokenHash, string $chunk, int $offset): int
    {
        $path = $this->uploadPartPath($tokenHash);
        $fh = @fopen($path, 'cb');
        if ($fh === false || !flock($fh, LOCK_EX)) {
            throw new MediaException([t('No se pudo continuar la subida.')], 500);
        }
        try {
            if ((int) (fstat($fh)['size'] ?? -1) !== $offset) {
                throw new MediaException([t('La subida está desincronizada: vuelve a empezar.')], 409);
            }
            fseek($fh, $offset);
            if (fwrite($fh, $chunk) !== strlen($chunk) || !fflush($fh)) {
                throw new MediaException([t('No se pudo guardar el trozo: revisa el espacio en disco.')], 500);
            }
            return $offset + strlen($chunk);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * Archivos parciales de subida más antiguos que $seconds (huérfanos o caducados).
     *
     * @return list<string> sha256 de sus tokens
     */
    public function staleUploadParts(int $seconds): array
    {
        $out = [];
        foreach (glob($this->privateDir . '/uploads/*.part') ?: [] as $file) {
            $hash = basename($file, '.part');
            if (preg_match('/^[a-f0-9]{64}$/', $hash) && @filemtime($file) < time() - $seconds) {
                $out[] = $hash;
            }
        }
        return $out;
    }

    public function deleteUploadPart(string $tokenHash): void
    {
        @unlink($this->uploadPartPath($tokenHash));
    }

    /** Mueve un archivo validado (p. ej. un vídeo completo) a public/media. Devuelve su tamaño. */
    public function movePublic(string $source, string $relative): int
    {
        $target = $this->publicDir . '/' . self::check($relative);
        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 02775, true) && !is_dir(dirname($target))) {
            throw new MediaException([t('No se pudo crear la carpeta de medios.')], 500);
        }
        if (!@rename($source, $target) && !(@copy($source, $target) && @unlink($source))) {
            throw new MediaException([t('No se pudo guardar el archivo: revisa los permisos y el espacio en disco.')], 500);
        }
        @chmod($target, 0664);
        clearstatcache(true, $target);
        return (int) filesize($target);
    }

    public function publicPath(string $relative): string
    {
        return $this->publicDir . '/' . self::check($relative);
    }

    private function write(string $dir, string $relative, string $bytes): int
    {
        $target = $dir . '/' . self::check($relative);
        $folder = dirname($target);
        if (!is_dir($folder) && !@mkdir($folder, 02775, true) && !is_dir($folder)) {
            throw new MediaException([t('No se pudo crear la carpeta de medios: revisa los permisos de {dir}.', ['dir' => basename($dir)])], 500);
        }
        $tmp = $folder . '/.tmp-' . bin2hex(random_bytes(8));
        if (@file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes) || !@rename($tmp, $target)) {
            @unlink($tmp);
            throw new MediaException([t('No se pudo guardar el archivo: revisa los permisos y el espacio en disco.')], 500);
        }
        @chmod($target, 0664);
        return strlen($bytes);
    }

    private static function check(string $relative): string
    {
        if (!preg_match(self::RELATIVE, $relative)) {
            throw new \LogicException('Ruta de medio no válida.');
        }
        return $relative;
    }
}
