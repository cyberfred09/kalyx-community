<?php
declare(strict_types=1);

namespace Kalyx\Domain\Backup;

use Kalyx\Domain\Media\MediaStorage;

defined('KALYX_ENTRY') || exit;

/**
 * Formato .kxb (ADR-0050, B1–B2): una secuencia de entradas (nombre + tamaño + datos) cifrada con
 * una frase de paso.
 *
 *   cabecera:  "KXB1" · opslimit (u32) · memlimit (u64) · sal (16) · cabecera de secretstream (24)
 *   cuerpo:    tramas «longitud (u32) + texto cifrado» de XChaCha20-Poly1305 (secretstream), con
 *              bloques de 1 MiB de texto en claro; la última lleva la etiqueta FINAL
 *   en claro:  entradas «E» + nombre (u16 + bytes) + tamaño (u64) + datos, y «Z» al final
 *
 * La clave se deriva con Argon2id (nivel moderate; si el servidor no tiene memoria, interactive:
 * los parámetros van en la cabecera). El estado del cifrado se puede guardar entre peticiones
 * (state()), para crear la copia por pasos en un hosting sin consola (B3).
 */
final class BackupFile
{
    public const MAGIC = 'KXB1';
    public const CHUNK = 1048576;
    public const MIN_PASSPHRASE = 12;
    private const HEADER_BYTES = 4 + 4 + 8 + SODIUM_CRYPTO_PWHASH_SALTBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;

    /** Nombres válidos dentro de una copia (B9): nada fuera de esta lista se lee. */
    public const NAME_PATTERN = '#^(?:manifest\.json|index\.json|app-key|data/[a-z][a-z0-9_]{0,62}\.jsonl'
        . '|files/(?:public|private)/\d{4}/\d{2}/[a-f0-9]{20}(?:-\d{1,4})?\.(?:' . MediaStorage::EXTENSIONS . ')'
        // Comprobantes de pago de los pedidos (v2, C11): storage/app/receipts/{uuid}.
        . '|files/receipts/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'
        // Archivos de los productos digitales (v2.1): storage/app/downloads/{uuid}, con los medios.
        . '|files/downloads/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'
        // Originales privados de la base de conocimiento (v3, V3-b2): storage/app/knowledge/{uuid}.
        . '|files/knowledge/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$#D';

    /** @param array{state: string, pending: string, path: string} $state */
    private function __construct(private array $state)
    {
    }

    // ---------------------------------------------------------------- escribir

    /** Empieza una copia nueva en $path. */
    public static function create(string $path, string $passphrase): self
    {
        if (mb_strlen($passphrase) < self::MIN_PASSPHRASE) {
            throw new BackupException(t('La frase de paso tiene que tener al menos {n} caracteres.', ['n' => self::MIN_PASSPHRASE]));
        }
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        [$ops, $mem] = [SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE];
        try {
            $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $passphrase, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        } catch (\SodiumException) {
            [$ops, $mem] = [SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE];
            $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $passphrase, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        }
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        sodium_memzero($key);
        if (file_put_contents($path, self::MAGIC . pack('NJ', $ops, $mem) . $salt . $header, LOCK_EX) === false) {
            throw new BackupException(t('No se puede escribir la copia en el servidor.'));
        }
        @chmod($path, 0600);
        return new self(['state' => $state, 'pending' => '', 'path' => $path]);
    }

    /** Continúa una copia empezada en otra petición. */
    public static function resume(array $saved): self
    {
        return new self(['state' => (string) base64_decode((string) $saved['state'], true), 'pending' => (string) base64_decode((string) $saved['pending'], true), 'path' => (string) $saved['path']]);
    }

    /** Estado para guardarlo entre pasos (incluye material de la clave: solo en storage/, 0600). */
    public function state(): array
    {
        return ['state' => base64_encode($this->state['state']), 'pending' => base64_encode($this->state['pending']), 'path' => $this->state['path']];
    }

    /** Cabecera de una entrada; sus $size bytes se añaden después con write(). */
    public function beginEntry(string $name, int $size): void
    {
        if (!preg_match(self::NAME_PATTERN, $name) || $size < 0) {
            throw new \InvalidArgumentException('Entrada de copia no válida: ' . $name);
        }
        $this->write('E' . pack('n', strlen($name)) . $name . pack('J', $size));
    }

    public function write(string $plain): void
    {
        $this->state['pending'] .= $plain;
        while (strlen($this->state['pending']) >= self::CHUNK) {
            $this->frame(substr($this->state['pending'], 0, self::CHUNK), SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            $this->state['pending'] = (string) substr($this->state['pending'], self::CHUNK);
        }
    }

    /** Cierra la copia: marca de fin y trama FINAL. */
    public function finish(): void
    {
        $this->write('Z');
        $this->frame($this->state['pending'], SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        $this->state['pending'] = '';
    }

    private function frame(string $plain, int $tag): void
    {
        $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($this->state['state'], $plain, '', $tag);
        if (file_put_contents($this->state['path'], pack('N', strlen($cipher)) . $cipher, FILE_APPEND | LOCK_EX) === false) {
            throw new BackupException(t('No se puede escribir la copia en el servidor.'));
        }
    }

    // ---------------------------------------------------------------- leer

    /**
     * Recorre las entradas de una copia comprobando el cifrado, los nombres y, al final, el índice
     * de SHA-256 y que no falte ni sobre nada. $onEntry recibe el nombre, el tamaño y un generador
     * con los datos; lo que no consuma se descarta.
     *
     * @param callable(string, int, \Generator<string>): void $onEntry
     * @return array<string, mixed> el manifiesto
     * @throws BackupException
     */
    public static function read(string $path, string $passphrase, callable $onEntry): array
    {
        $in = @fopen($path, 'rb');
        if ($in === false) {
            throw new BackupException(t('No se puede leer la copia.'));
        }
        try {
            $head = (string) fread($in, self::HEADER_BYTES);
            if (strlen($head) !== self::HEADER_BYTES || !str_starts_with($head, self::MAGIC)) {
                throw new BackupException(t('El archivo no es una copia de KALYX (.kxb).'));
            }
            ['ops' => $ops, 'mem' => $mem] = unpack('Nops/Jmem', substr($head, 4, 12));
            if ($ops < SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE || $ops > SODIUM_CRYPTO_PWHASH_OPSLIMIT_SENSITIVE
                || $mem < SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE || $mem > SODIUM_CRYPTO_PWHASH_MEMLIMIT_SENSITIVE) {
                throw new BackupException(t('El archivo no es una copia de KALYX (.kxb).'));
            }
            $salt = substr($head, 16, SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $passphrase, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            $stream = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($head, 16 + SODIUM_CRYPTO_PWHASH_SALTBYTES), $key);
            sodium_memzero($key);
            $reader = new BackupStreamReader($in, $stream);
            return $reader->entries($onEntry);
        } finally {
            fclose($in);
        }
    }
}
