<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

defined('KALYX_ENTRY') || exit;

/**
 * Cualquier archivo admitido → Markdown (v3, V3-b, ADR-0056). Los binarios se reconocen por su
 * firma (PDF, DOCX), nunca solo por la extensión; los de texto deben ser UTF-8 (o Windows-1252,
 * que se convierte). Markdown es el preferente: entra tal cual.
 */
final class Converter
{
    public const MAX_BYTES = 20 * 1024 * 1024;
    public const MAX_MARKDOWN = 4 * 1024 * 1024;
    public const EXTENSIONS = ['md', 'markdown', 'txt', 'html', 'htm', 'csv', 'pdf', 'docx'];

    /** @return array{format: string, markdown: string, title: string} */
    public static function convert(string $bytes, string $filename): array
    {
        if ($bytes === '') {
            throw new KnowledgeException([t('El archivo está vacío.')]);
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new KnowledgeException([t('El archivo supera el máximo de {n} MB.', ['n' => self::MAX_BYTES >> 20])], 413);
        }
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $base = trim((string) preg_replace('/[_-]+/', ' ', pathinfo($filename, PATHINFO_FILENAME)));
        $base = $base !== '' ? mb_substr($base, 0, 200) : t('Documento');
        if (str_starts_with($bytes, '%PDF-')) {
            $md = ['# ' . $base, ''];
            foreach (PdfText::pages($bytes) as $n => $text) {
                if (trim($text) !== '') {
                    $md[] = '## ' . t('Página {n}', ['n' => $n + 1]);
                    $md[] = '';
                    $md[] = $text;
                    $md[] = '';
                }
            }
            return self::result('pdf', implode("\n", $md), $base);
        }
        if (str_starts_with($bytes, "PK\x03\x04")) {
            $md = DocxReader::convert($bytes);
            $title = MarkdownChunker::title($md);
            return self::result('docx', str_starts_with(ltrim($md), '# ') ? $md : '# ' . ($title !== '' ? $title : $base) . "\n\n" . $md, $title !== '' ? $title : $base);
        }
        if (!in_array($ext, self::EXTENSIONS, true) || in_array($ext, ['pdf', 'docx'], true) || str_contains(substr($bytes, 0, 8000), "\0")) {
            throw new KnowledgeException([t('Tipo de archivo no admitido. Se aceptan Markdown, texto, HTML, CSV, PDF (con texto) y DOCX.')], 415);
        }
        $text = mb_check_encoding($bytes, 'UTF-8') ? $bytes : (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        $text = MarkdownChunker::clean($text);
        return match ($ext) {
            'html', 'htm' => self::result('html', HtmlToMarkdown::convert($text), HtmlToMarkdown::title($text) ?: $base),
            'csv' => self::result('csv', CsvToMarkdown::convert($text, $base), $base),
            'txt' => self::result('txt', $text, $base),
            default => self::result('md', $text, MarkdownChunker::title($text) ?: $base),
        };
    }

    /** @return array{format: string, markdown: string, title: string} */
    private static function result(string $format, string $markdown, string $title): array
    {
        $markdown = trim(MarkdownChunker::clean($markdown)) . "\n";
        if (trim($markdown) === '') {
            throw new KnowledgeException([t('El archivo no tiene texto.')]);
        }
        if (strlen($markdown) > self::MAX_MARKDOWN) {
            throw new KnowledgeException([t('El texto del documento supera {n} MB: divídelo en varios.', ['n' => self::MAX_MARKDOWN >> 20])], 413);
        }
        return ['format' => $format, 'markdown' => $markdown, 'title' => mb_substr(trim($title), 0, 200)];
    }
}
