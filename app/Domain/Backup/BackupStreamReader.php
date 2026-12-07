<?php
declare(strict_types=1);

namespace Kalyx\Domain\Backup;

defined('KALYX_ENTRY') || exit;

/**
 * Lectura de una copia .kxb ya abierta (BackupFile::read): descifra trama a trama y separa las
 * entradas. Comprueba (B9):
 * - el cifrado y la autenticación de cada trama (frase incorrecta o archivo manipulado);
 * - que el archivo termine con la trama FINAL y nada detrás (no está truncado ni ampliado);
 * - los nombres (lista blanca), sin repetidos; manifest.json el primero e index.json el último;
 * - el SHA-256 y el tamaño de cada entrada contra el índice.
 */
final class BackupStreamReader
{
    private const MAX_META = 16 * 1048576;
    private const MAX_ENTRY = 64 * 1024 * 1048576;

    private string $buffer = '';
    private bool $final = false;

    /** @param resource $in */
    public function __construct(private $in, private string $stream)
    {
    }

    /**
     * @param callable(string, int, \Generator<string>): void $onEntry
     * @return array<string, mixed> manifiesto
     */
    public function entries(callable $onEntry): array
    {
        $manifest = null;
        $hashes = [];
        $sawIndex = false;
        while (true) {
            $type = $this->take(1);
            if ($type === 'Z') {
                break;
            }
            if ($type !== 'E' || $sawIndex) {
                throw $this->damaged();
            }
            $len = unpack('n', $this->take(2))[1];
            $name = $this->take($len);
            $size = unpack('J', $this->take(8))[1];
            if (!preg_match(BackupFile::NAME_PATTERN, $name) || isset($hashes[$name]) || $size < 0 || $size > self::MAX_ENTRY
                || ($manifest === null) !== ($name === 'manifest.json')) {
                throw $this->damaged();
            }
            if ($name === 'manifest.json' || $name === 'index.json') {
                if ($size > self::MAX_META) {
                    throw $this->damaged();
                }
                $raw = $this->take($size);
                $json = json_decode($raw, true, 32);
                if (!is_array($json)) {
                    throw $this->damaged();
                }
                if ($name === 'manifest.json') {
                    $manifest = $json;
                    $hashes[$name] = ['sha256' => hash('sha256', $raw), 'size' => $size];
                    $onEntry($name, $size, (static function () use ($raw): \Generator {
                        yield $raw;
                    })());
                } else {
                    $sawIndex = true;
                    $this->checkIndex($json, $hashes);
                }
                continue;
            }
            $hash = hash_init('sha256');
            $left = $size;
            $chunks = (function () use (&$left, $hash): \Generator {
                while ($left > 0) {
                    $piece = $this->take(min($left, BackupFile::CHUNK));
                    $left -= strlen($piece);
                    hash_update($hash, $piece);
                    yield $piece;
                }
            })();
            $onEntry($name, $size, $chunks);
            // Lo que no ha leído quien llama se descarta, pero cuenta para el SHA-256.
            while ($chunks->valid()) {
                $chunks->next();
            }
            $hashes[$name] = ['sha256' => hash_final($hash), 'size' => $size];
        }
        if (!$sawIndex || $manifest === null || $this->buffer !== '') {
            throw $this->damaged();
        }
        // Tras «Z» tiene que venir la trama FINAL y el final del archivo.
        if (!$this->final) {
            $this->frame();
        }
        if (!$this->final || $this->buffer !== '' || fread($this->in, 1) !== '') {
            throw $this->damaged();
        }
        return $manifest;
    }

    /** @param array<string, array{sha256: string, size: int}> $hashes */
    private function checkIndex(array $index, array $hashes): void
    {
        unset($hashes['manifest.json']);
        $expected = $index;
        unset($expected['manifest.json']);
        if (count($expected) !== count($hashes)) {
            throw $this->damaged();
        }
        foreach ($hashes as $name => $info) {
            $want = $expected[$name] ?? null;
            if (!is_array($want) || !is_string($want['sha256'] ?? null) || !hash_equals($want['sha256'], $info['sha256']) || ($want['size'] ?? null) !== $info['size']) {
                throw $this->damaged();
            }
        }
    }

    private function take(int $n): string
    {
        while (strlen($this->buffer) < $n) {
            if ($this->final) {
                throw $this->damaged();
            }
            $this->frame();
        }
        $out = substr($this->buffer, 0, $n);
        $this->buffer = (string) substr($this->buffer, $n);
        return $out;
    }

    private function frame(): void
    {
        $head = fread($this->in, 4);
        if ($head === false || strlen($head) !== 4) {
            throw $this->damaged();
        }
        $len = unpack('N', $head)[1];
        if ($len < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $len > BackupFile::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
            throw $this->damaged();
        }
        $cipher = '';
        while (strlen($cipher) < $len) {
            $part = fread($this->in, $len - strlen($cipher));
            if ($part === false || $part === '') {
                throw $this->damaged();
            }
            $cipher .= $part;
        }
        $result = sodium_crypto_secretstream_xchacha20poly1305_pull($this->stream, $cipher);
        if ($result === false) {
            throw new BackupException(t('La frase de paso no es correcta o la copia está dañada.'));
        }
        [$plain, $tag] = $result;
        $this->buffer .= $plain;
        $this->final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
    }

    private function damaged(): BackupException
    {
        return new BackupException(t('La copia está incompleta o dañada.'));
    }
}
