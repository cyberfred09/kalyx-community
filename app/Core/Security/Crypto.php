<?php
declare(strict_types=1);

namespace Kalyx\Core\Security;

defined('KALYX_ENTRY') || exit;

/**
 * Cifrado simétrico autenticado (XSalsa20-Poly1305 vía libsodium crypto_secretbox).
 * Uso: secretos en reposo (claves API de proveedores LLM, tokens, etc.).
 *
 * Formato del payload: "kx1:" . base64(nonce . ciphertext)
 */
final class Crypto
{
    private const PREFIX = 'kx1:';

    private string $key;

    public function __construct(string $rawKey)
    {
        if (strlen($rawKey) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new CryptoException('APP_KEY inválida: se esperan ' . SODIUM_CRYPTO_SECRETBOX_KEYBYTES . ' bytes.');
        }
        $this->key = $rawKey;
    }

    public static function fromBase64(string $encodedKey): self
    {
        $raw = base64_decode($encodedKey, true);
        if ($raw === false) {
            throw new CryptoException('APP_KEY inválida: no es base64 válido.');
        }
        return new self($raw);
    }

    /** Genera una APP_KEY nueva codificada en base64. */
    public static function generateKey(): string
    {
        return base64_encode(sodium_crypto_secretbox_keygen());
    }

    /** Token aleatorio criptográficamente seguro en hexadecimal. */
    public static function randomToken(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plaintext, $nonce, $this->key));
    }

    public function decrypt(string $payload): string
    {
        if (!str_starts_with($payload, self::PREFIX)) {
            throw new CryptoException('Formato de payload cifrado no reconocido.');
        }
        $raw = base64_decode(substr($payload, strlen(self::PREFIX)), true);
        $minLength = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;
        if ($raw === false || strlen($raw) < $minLength) {
            throw new CryptoException('Payload cifrado corrupto.');
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plaintext = sodium_crypto_secretbox_open($cipher, $nonce, $this->key);
        if ($plaintext === false) {
            throw new CryptoException('No se pudo descifrar: datos alterados o clave incorrecta.');
        }
        return $plaintext;
    }
}
