<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

defined('KALYX_ENTRY') || exit;

/**
 * Subida por trozos de los archivos de la base de conocimiento (v3, V3-b), como los vídeos y
 * los productos digitales (ADR-0026): cada petición ≤ 4 MB, para cualquier hosting. El estado
 * vive en storage/app/knowledge/.parts/{sha256(token)}.{json,part} con un bloqueo por trozo.
 * Al llegar el último trozo, el archivo se convierte a Markdown y se borra: no se guarda el
 * original. Las subidas a medias caducan en 24 h y se limpian al empezar otra.
 *
 * «Convertir con IA» (V3-b): un PDF sin texto, o cualquier PDF si se pidió con 'ai', queda en
 * espera (completo, sin convertir) hasta que la persona confirma la conversión con IA o lo
 * descarta. Nada sale hacia el proveedor sin esa confirmación.
 */
final class KnowledgeUploads
{
    public const CHUNK_BYTES = 4 * 1024 * 1024;
    public const TTL_SECONDS = 86400;
    public const MAX_ACTIVE = 10;
    /** Imágenes (v4, V4-d): solo se pueden pasar a texto con IA (OCR). */
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /** Imágenes admitidas: solo si este paquete trae el OCR (no en Community, ADR-0059). @return list<string> */
    public static function imageExtensions(): array
    {
        return \Kalyx\Core\Edition::has('ocr') ? self::IMAGE_EXTENSIONS : [];
    }

    public function __construct(
        private readonly KnowledgeBase $kb,
        private readonly string $dir,
        private readonly ?KnowledgeOriginals $originals = null,
    ) {
    }

    /**
     * @param array<string, mixed> $actor
     * @param string $keep qué hacer con el original (KnowledgeOriginals::MODES, V3-b2)
     * @return array{token: string, chunk_bytes: int}
     * @throws KnowledgeException
     */
    public function start(array $actor, int $collectionId, string $name, int $bytes, string $locale, bool $ai = false, string $keep = 'none'): array
    {
        if ($bytes < 1) {
            throw new KnowledgeException([t('El archivo está vacío.')]);
        }
        if ($bytes > Converter::MAX_BYTES) {
            throw new KnowledgeException([t('El archivo supera el máximo de {n} MB.', ['n' => Converter::MAX_BYTES >> 20])], 413);
        }
        if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), [...Converter::EXTENSIONS, ...self::imageExtensions()], true)) {
            throw new KnowledgeException([self::imageExtensions() === [] ? t('Tipo de archivo no admitido. Se aceptan Markdown, texto, HTML, CSV, PDF y DOCX.')
                : t('Tipo de archivo no admitido. Se aceptan Markdown, texto, HTML, CSV, PDF, DOCX e imágenes (estas, solo con IA).')], 415);
        }
        if ($locale !== '' && !preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $locale)) {
            throw new KnowledgeException([t('Idioma no válido.')]);
        }
        if ($this->originals === null && $keep !== 'none') {
            throw new KnowledgeException([t('Opción no válida para el original.')]);
        }
        $this->originals?->check($keep, $name, $collectionId);
        $parts = $this->partsDir();
        $this->purgeExpired();
        $mine = 0;
        foreach (glob($parts . '/*.json') ?: [] as $f) {
            $s = json_decode((string) @file_get_contents($f), true);
            $mine += is_array($s) && ($s['user'] ?? null) === (int) $actor['id'] ? 1 : 0;
        }
        if ($mine >= self::MAX_ACTIVE) {
            throw new KnowledgeException([t('Ya tienes {n} subidas en curso: termina alguna antes.', ['n' => self::MAX_ACTIVE])], 429);
        }
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $state = ['user' => (int) $actor['id'], 'collection' => $collectionId, 'name' => KnowledgeBase::cleanName($name), 'expected' => $bytes,
            'locale' => $locale, 'ai' => $ai, 'keep' => $keep, 'complete' => false, 'document' => null, 'expires' => time() + self::TTL_SECONDS];
        if (@file_put_contents($parts . '/' . $hash . '.json', json_encode($state, JSON_THROW_ON_ERROR)) === false || @file_put_contents($parts . '/' . $hash . '.part', '') === false) {
            throw new KnowledgeException([t('No se puede guardar el archivo: revisa los permisos de {carpeta}.', ['carpeta' => 'storage/app/knowledge'])], 500);
        }
        @chmod($parts . '/' . $hash . '.part', 0600);
        @chmod($parts . '/' . $hash . '.json', 0600);
        return ['token' => $token, 'chunk_bytes' => self::CHUNK_BYTES];
    }

    /**
     * Añade un trozo; con el último, convierte e indexa el documento.
     *
     * @param array<string, mixed> $actor
     * @return array{received: int, expected: int, document: array{id: int, title: string, chunks: int}|null, staged: array{message: string, requested: bool}|null, warning?: string|null}
     * @throws KnowledgeException
     */
    public function append(array $actor, string $token, int $offset, string $chunk, string $ip, string $ua): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            throw new KnowledgeException([t('Subida no encontrada o caducada.')], 404);
        }
        $hash = hash('sha256', $token);
        $statePath = $this->partsDir() . '/' . $hash . '.json';
        $partPath = $this->partsDir() . '/' . $hash . '.part';
        $lock = @fopen($statePath, 'r+');
        if ($lock === false) {
            throw new KnowledgeException([t('Subida no encontrada o caducada.')], 404);
        }
        try {
            flock($lock, LOCK_EX);
            $state = json_decode((string) stream_get_contents($lock), true);
            if (!is_array($state) || ($state['user'] ?? null) !== (int) $actor['id'] || (int) ($state['expires'] ?? 0) < time() || ($state['complete'] ?? false)) {
                throw new KnowledgeException([t('Subida no encontrada o caducada.')], 404);
            }
            clearstatcache(true, $partPath);
            $received = (int) @filesize($partPath);
            $expected = (int) $state['expected'];
            if ($offset !== $received) {
                throw new KnowledgeException([t('El trozo no continúa la subida: se esperaba la posición {n}.', ['n' => $received])], 409);
            }
            if ($chunk === '' || strlen($chunk) > self::CHUNK_BYTES || $received + strlen($chunk) > $expected) {
                throw new KnowledgeException([t('Trozo de subida no válido.')], 422);
            }
            if (@file_put_contents($partPath, $chunk, FILE_APPEND) === false) {
                throw new KnowledgeException([t('No se puede guardar el archivo: revisa los permisos de {carpeta}.', ['carpeta' => 'storage/app/knowledge'])], 500);
            }
            $size = $received + strlen($chunk);
            if ($size < $expected) {
                return ['received' => $size, 'expected' => $expected, 'document' => null, 'staged' => null];
            }
            $bytes = (string) file_get_contents($partPath);
            $staged = null;
            if (($state['ai'] ?? false) && \Kalyx\Core\Edition::has('ai_convert') && str_starts_with($bytes, '%PDF-')) {
                $staged = ['message' => t('Listo para convertir con IA.'), 'requested' => true];
            } elseif (in_array(strtolower(pathinfo((string) $state['name'], PATHINFO_EXTENSION)), self::imageExtensions(), true)) {
                if (!str_starts_with((string) \Kalyx\Core\Support\FileType::sniff($bytes), 'image/')) {
                    $this->remove($hash);
                    throw new KnowledgeException([t('El archivo no es una imagen JPEG, PNG, WebP o GIF.')], 415);
                }
                $staged = ['message' => t('Imagen: se puede pasar a texto con IA.'), 'requested' => false];
            } else {
                try {
                    $id = $this->kb->importFile($actor, (int) $state['collection'], $bytes, (string) $state['name'], (string) $state['locale'], $ip, $ua);
                } catch (KnowledgeException $e) {
                    // Un PDF sin texto espera a «Convertir con IA»; sin ella (Community), es un error más.
                    if ($e->reason !== KnowledgeException::PDF_NO_TEXT || !\Kalyx\Core\Edition::has('ai_convert')) {
                        $this->remove($hash);
                        throw $e;
                    }
                    $staged = ['message' => $e->getMessage(), 'requested' => false];
                }
            }
            if ($staged !== null) { // en espera: completo, hasta que se confirme la conversión con IA o se descarte
                $state['complete'] = true;
                self::save($lock, $state);
                return ['received' => $expected, 'expected' => $expected, 'document' => null, 'staged' => $staged];
            }
            $warning = $this->originals?->attach($actor, $id, $bytes, (string) $state['name'], (string) ($state['keep'] ?? 'none'), $ip, $ua);
            $this->remove($hash);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $doc = $this->kb->document($id);
        return ['received' => $expected, 'expected' => $expected, 'document' => ['id' => $id, 'title' => (string) ($doc['title'] ?? ''), 'chunks' => (int) ($doc['chunk_count'] ?? 0)],
            'staged' => null, 'warning' => $warning];
    }

    /**
     * Un PDF o una imagen en espera, para estimar o convertir con IA.
     *
     * @param array<string, mixed> $actor
     * @return array{bytes: string, name: string, collection: int, locale: string, document: int|null}
     * @throws KnowledgeException
     */
    public function staged(array $actor, string $token): array
    {
        $state = $this->stagedState($actor, $token);
        $bytes = (string) @file_get_contents($this->partsDir() . '/' . hash('sha256', $token) . '.part');
        return ['bytes' => $bytes, 'name' => (string) $state['name'], 'collection' => (int) $state['collection'], 'locale' => (string) $state['locale'],
            'document' => isset($state['document']) ? (int) $state['document'] : null];
    }

    /**
     * Reserva la conversión de un PDF en espera para un documento (una sola vez: un segundo clic
     * o una segunda pestaña no la repiten ni la cobran dos veces).
     *
     * @param array<string, mixed> $actor
     * @param callable(array{bytes: string, name: string, collection: int, locale: string}): int $create crea el documento «procesando»
     * @throws KnowledgeException
     */
    public function claim(array $actor, string $token, callable $create): int
    {
        $lock = $this->lock($token);
        try {
            $state = json_decode((string) stream_get_contents($lock), true);
            if (!$this->isStaged($actor, $state)) {
                throw new KnowledgeException([t('Subida no encontrada o caducada.')], 404);
            }
            if (($state['document'] ?? null) !== null) {
                throw new KnowledgeException([t('Este archivo ya se está convirtiendo.')], 409);
            }
            $bytes = (string) @file_get_contents($this->partsDir() . '/' . hash('sha256', $token) . '.part');
            $state['document'] = $create(['bytes' => $bytes, 'name' => (string) $state['name'], 'collection' => (int) $state['collection'], 'locale' => (string) $state['locale']]);
            self::save($lock, $state);
            return (int) $state['document'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Empieza la conversión ya confirmada: una sola vez (la marca 'running' impide repetirla).
     *
     * @param array<string, mixed> $actor
     * @return array{bytes: string, name: string, collection: int, locale: string, document: int, keep: string}
     * @throws KnowledgeException
     */
    public function beginRun(array $actor, string $token): array
    {
        $lock = $this->lock($token);
        try {
            $state = json_decode((string) stream_get_contents($lock), true);
            if (!$this->isStaged($actor, $state) || ($state['document'] ?? null) === null) {
                throw new KnowledgeException([t('Confirma antes la conversión con IA.')], 409);
            }
            if ($state['running'] ?? false) {
                throw new KnowledgeException([t('Este archivo ya se está convirtiendo.')], 409);
            }
            $state['running'] = true;
            self::save($lock, $state);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $bytes = (string) @file_get_contents($this->partsDir() . '/' . hash('sha256', $token) . '.part');
        return ['bytes' => $bytes, 'name' => (string) $state['name'], 'collection' => (int) $state['collection'], 'locale' => (string) $state['locale'], 'document' => (int) $state['document'],
            'keep' => (string) ($state['keep'] ?? 'none')];
    }

    /** Borra un archivo en espera (descartado o ya convertido). @param array<string, mixed> $actor */
    public function discard(array $actor, string $token): void
    {
        $this->stagedState($actor, $token);
        $this->remove(hash('sha256', $token));
    }

    /** @param array<string, mixed> $actor @return array<string, mixed> */
    private function stagedState(array $actor, string $token): array
    {
        $state = preg_match('/^[a-f0-9]{64}$/', $token) ? json_decode((string) @file_get_contents($this->partsDir() . '/' . hash('sha256', $token) . '.json'), true) : null;
        if (!$this->isStaged($actor, $state)) {
            throw new KnowledgeException([t('Subida no encontrada o caducada.')], 404);
        }
        return $state;
    }

    /** @param array<string, mixed> $actor */
    private function isStaged(array $actor, mixed $state): bool
    {
        return is_array($state) && ($state['user'] ?? null) === (int) $actor['id'] && (int) ($state['expires'] ?? 0) >= time() && ($state['complete'] ?? false) === true;
    }

    /** @return resource */
    private function lock(string $token)
    {
        $lock = preg_match('/^[a-f0-9]{64}$/', $token) ? @fopen($this->partsDir() . '/' . hash('sha256', $token) . '.json', 'r+') : false;
        if ($lock === false) {
            throw new KnowledgeException([t('Subida no encontrada o caducada.')], 404);
        }
        flock($lock, LOCK_EX);
        return $lock;
    }

    /** @param resource $lock @param array<string, mixed> $state */
    private static function save($lock, array $state): void
    {
        ftruncate($lock, 0);
        rewind($lock);
        fwrite($lock, json_encode($state, JSON_THROW_ON_ERROR));
        fflush($lock);
    }

    private function remove(string $hash): void
    {
        @unlink($this->partsDir() . '/' . $hash . '.json');
        @unlink($this->partsDir() . '/' . $hash . '.part');
    }

    /** Borra las subidas a medias caducadas. @return int cuántas */
    public function purgeExpired(): int
    {
        $n = 0;
        foreach (glob($this->partsDir() . '/*.json') ?: [] as $f) {
            $s = json_decode((string) @file_get_contents($f), true);
            if (!is_array($s) || (int) ($s['expires'] ?? 0) < time()) {
                @unlink($f);
                @unlink(substr($f, 0, -5) . '.part');
                $n++;
            }
        }
        return $n;
    }

    private function partsDir(): string
    {
        $dir = $this->dir . '/.parts';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new KnowledgeException([t('No se puede guardar el archivo: revisa los permisos de {carpeta}.', ['carpeta' => 'storage/app/knowledge'])], 500);
        }
        return $dir;
    }
}
