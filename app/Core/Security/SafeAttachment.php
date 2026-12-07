<?php
declare(strict_types=1);

namespace Kalyx\Core\Security;

defined('KALYX_ENTRY') || exit;

/**
 * Adjuntos que sube un tercero (v2, comercio C11, ADR-0052; común desde v3, V3-e1): comprobantes de
 * pago y adjuntos de los tickets.
 *
 * - Tipo por los primeros bytes (nunca por la extensión ni por lo que diga el navegador).
 * - Imágenes (JPEG, PNG, WebP): se decodifican y se vuelven a codificar con GD. Se pierden EXIF,
 *   perfiles, datos tras el final de la imagen y cualquier políglota. Antes se comprueban las
 *   dimensiones (sin bombas de descompresión).
 * - PDF: firma %PDF- y %%EOF; sin JavaScript, acciones automáticas, archivos incrustados ni
 *   formularios activos, buscados también en los nombres ofuscados (#xx) y dentro de los flujos
 *   comprimidos (descomprimidos con límite). Quien los sirve los descarga siempre como adjunto.
 */
final class SafeAttachment
{
    public const MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
    private const MAX_PIXELS = 40_000_000;
    private const MAX_SIDE = 12000;
    private const PDF_INFLATE_LIMIT = 20 * 1024 * 1024;
    /** Nombres de PDF que pueden ejecutar o incrustar algo. */
    private const PDF_FORBIDDEN = ['/JavaScript', '/JS', '/Launch', '/EmbeddedFile', '/EmbeddedFiles', '/OpenAction', '/AA', '/RichMedia', '/XFA', '/SubmitForm', '/ImportData', '/GoToR', '/GoToE'];

    /**
     * Tipo real y contenido limpio, o la excepción $bad.
     *
     * @return array{0: string, 1: string} [mime, bytes que se guardan]
     */
    public static function inspect(string $raw, \Throwable $bad): array
    {
        if (str_starts_with($raw, '%PDF-')) {
            return ['application/pdf', self::pdfIsSafe($raw) ? $raw : throw $bad];
        }
        $mime = match (true) {
            str_starts_with($raw, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($raw, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($raw, 'RIFF') && substr($raw, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
        if ($mime === null || !function_exists('imagecreatefromstring')) {
            throw $bad;
        }
        $info = @getimagesizefromstring($raw);
        if ($info === false || ($info['mime'] ?? '') !== $mime || $info[0] < 1 || $info[1] < 1
            || $info[0] > self::MAX_SIDE || $info[1] > self::MAX_SIDE || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw $bad;
        }
        $img = @imagecreatefromstring($raw);
        if ($img === false) {
            throw $bad;
        }
        ob_start();
        $ok = match ($mime) {
            'image/png' => imagepng($img, null, 6),
            'image/webp' => imagewebp($img, null, 85),
            default => imagejpeg($img, null, 88),
        };
        $out = (string) ob_get_clean();
        imagedestroy($img);
        if (!$ok || $out === '') {
            throw $bad;
        }
        return [$mime, $out];
    }

    /** PDF sin contenido activo (ver la cabecera de la clase). */
    public static function pdfIsSafe(string $raw): bool
    {
        if (!str_contains(substr($raw, -1024), '%%EOF')) {
            return false;
        }
        $chunks = [$raw];
        $inflated = 0;
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $raw, $m) > 0) {
            foreach ($m[1] as $stream) {
                $data = @zlib_decode($stream, self::PDF_INFLATE_LIMIT);
                if ($data === false) {
                    continue; // no es Flate (o está dañado): se revisa el texto sin comprimir
                }
                $inflated += strlen($data);
                if ($inflated > self::PDF_INFLATE_LIMIT) {
                    return false; // bomba de descompresión
                }
                $chunks[] = $data;
            }
        }
        foreach ($chunks as $c) {
            // Nombres ofuscados con #xx (/J#61vaScript) → se decodifican antes de buscar.
            $names = preg_replace_callback('~/[^\s/<>\[\]()%{}]*~', static fn (array $n): string => (string) preg_replace_callback('/#([0-9A-Fa-f]{2})/', static fn (array $h): string => chr((int) hexdec($h[1])), $n[0]), $c);
            foreach (self::PDF_FORBIDDEN as $name) {
                if (preg_match('~' . preg_quote($name, '~') . '(?![A-Za-z0-9])~', (string) $names)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Nombre de descarga seguro con la extensión del tipo real. */
    public static function originalName(string $name, string $mime, string $fallback = 'archivo'): string
    {
        $base = (string) preg_replace('/[^\p{L}\p{N} ._()-]+/u', '_', basename(str_replace('\\', '/', $name)));
        $base = trim(mb_substr((string) preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $base), 0, 80), ' ._') ?: $fallback;
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$mime];
        return $base . '.' . $ext;
    }

    /** Nombre de almacenamiento aleatorio (UUID v4). */
    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
