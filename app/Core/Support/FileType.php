<?php
declare(strict_types=1);

namespace Kalyx\Core\Support;

defined('KALYX_ENTRY') || exit;

/** Tipo de un archivo por su contenido (no por el nombre): PDF o imagen. */
final class FileType
{
    /** @return 'application/pdf'|'image/jpeg'|'image/png'|'image/gif'|'image/webp'|null */
    public static function sniff(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, '%PDF-') => 'application/pdf',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => 'image/gif',
            strlen($bytes) > 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }
}
