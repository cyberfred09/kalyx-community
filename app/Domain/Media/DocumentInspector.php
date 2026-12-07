<?php
declare(strict_types=1);

namespace Kalyx\Domain\Media;

use Kalyx\Domain\Knowledge\KnowledgeException;
use Kalyx\Domain\Knowledge\ZipReader;

defined('KALYX_ENTRY') || exit;

/**
 * Documentos de la biblioteca de medios (v3, V3-b2): comprueba que el contenido es de verdad
 * del tipo que dice la extensión (firma del archivo y estructura), nunca solo el nombre.
 * PDF, Office Open XML (sin macros), OpenDocument, CSV y texto UTF-8.
 */
final class DocumentInspector
{
    public const MAX_BYTES = 50 * 1024 * 1024;

    /** extensión => tipo MIME con el que se sirve */
    public const TYPES = [
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
        'csv' => 'text/csv',
        'txt' => 'text/plain',
    ];

    /** Parte principal que debe tener cada formato Office Open XML. */
    private const OOXML_MAIN = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml'];

    public static function extensionOf(string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return isset(self::TYPES[$ext]) ? $ext : null;
    }

    /**
     * @return array{mime: string, ext: string}
     * @throws MediaException 415 si el contenido no corresponde a la extensión
     */
    public function inspect(string $path, string $name): array
    {
        $ext = self::extensionOf($name) ?? throw new MediaException([t('Tipo de documento no admitido.')], 415);
        $size = @filesize($path);
        if ($size === false || $size < 1) {
            throw new MediaException([t('El archivo está vacío.')], 422);
        }
        if ($size > self::MAX_BYTES) {
            throw new MediaException([t('El documento supera el máximo de {n} MB.', ['n' => self::MAX_BYTES >> 20])], 413);
        }
        $ok = match ($ext) {
            'pdf' => self::isPdf($path),
            'docx', 'xlsx', 'pptx' => self::isOoxml($path, self::OOXML_MAIN[$ext]),
            'odt', 'ods', 'odp' => self::isOpenDocument($path, self::TYPES[$ext]),
            default => self::isText($path),
        };
        if (!$ok) {
            throw new MediaException([t('El contenido de «{nombre}» no corresponde a un archivo {tipo} válido.', ['nombre' => $name, 'tipo' => strtoupper($ext)])], 415);
        }
        return ['mime' => self::TYPES[$ext], 'ext' => $ext];
    }

    private static function isPdf(string $path): bool
    {
        $head = (string) @file_get_contents($path, false, null, 0, 1024);
        $size = (int) filesize($path);
        $tail = (string) @file_get_contents($path, false, null, max(0, $size - 2048));
        return str_starts_with(ltrim($head, "\xEF\xBB\xBF"), '%PDF-') && str_contains($tail, '%%EOF');
    }

    private static function isOoxml(string $path, string $main): bool
    {
        $zip = self::zip($path);
        // Con macros sería .docm/.xlsm/.pptm: no se admiten aunque se renombren.
        return $zip !== null && $zip->has('[Content_Types].xml') && $zip->has($main)
            && !$zip->has('word/vbaProject.bin') && !$zip->has('xl/vbaProject.bin') && !$zip->has('ppt/vbaProject.bin');
    }

    private static function isOpenDocument(string $path, string $mime): bool
    {
        $zip = self::zip($path);
        try {
            return $zip !== null && $zip->has('content.xml') && trim((string) $zip->read('mimetype')) === $mime;
        } catch (KnowledgeException) {
            return false;
        }
    }

    private static function zip(string $path): ?ZipReader
    {
        $data = (string) @file_get_contents($path);
        if (!str_starts_with($data, "PK\x03\x04")) {
            return null;
        }
        try {
            return new ZipReader($data);
        } catch (KnowledgeException) {
            return null;
        }
    }

    /** Texto: UTF-8 válido (o Windows-1252) y sin bytes de control binarios. */
    private static function isText(string $path): bool
    {
        $data = (string) @file_get_contents($path);
        return $data !== '' && preg_match('/[\x00-\x08\x0E-\x1A\x1C-\x1F]/', $data) !== 1;
    }
}
