<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

defined('KALYX_ENTRY') || exit;

/**
 * CSV → Markdown (v3, V3-b): la primera fila son los nombres de las columnas y cada fila pasa
 * a ser una sección («## valor de la primera columna») con una línea por campo. Así cada fila
 * de una tabla de especificaciones es un fragmento que se encuentra por su nombre.
 * Separador detectado entre «;», «,» y tabulador.
 */
final class CsvToMarkdown
{
    public const MAX_ROWS = 10000;

    public static function convert(string $csv, string $title): string
    {
        $csv = MarkdownChunker::clean($csv);
        $firstLine = strtok($csv, "\n") ?: '';
        $counts = [';' => substr_count($firstLine, ';'), ',' => substr_count($firstLine, ','), "\t" => substr_count($firstLine, "\t")];
        arsort($counts);
        $sep = (string) array_key_first($counts);
        $fh = fopen('php://temp', 'w+b');
        fwrite($fh, $csv);
        rewind($fh);
        $head = null;
        $out = ['# ' . $title, ''];
        $n = 0;
        while (($row = fgetcsv($fh, 0, $sep, '"', '')) !== false) {
            if ($row === [null] || $row === ['']) {
                continue;
            }
            $row = array_map(static fn ($v): string => trim((string) $v), $row);
            if ($head === null) {
                $head = $row;
                continue;
            }
            if (++$n > self::MAX_ROWS) {
                throw new KnowledgeException([t('El CSV tiene más de {n} filas: divídelo en varios archivos.', ['n' => self::MAX_ROWS])]);
            }
            $name = '';
            foreach ($row as $v) {
                if ($v !== '') {
                    $name = $v;
                    break;
                }
            }
            $out[] = '## ' . str_replace("\n", ' ', $name !== '' ? $name : t('Fila {n}', ['n' => $n]));
            foreach ($row as $i => $v) {
                if ($v !== '') {
                    $label = ($head[$i] ?? '') !== '' ? $head[$i] : t('Columna {n}', ['n' => $i + 1]);
                    $out[] = '- **' . str_replace("\n", ' ', $label) . '**: ' . str_replace("\n", ' ', $v);
                }
            }
            $out[] = '';
        }
        fclose($fh);
        return implode("\n", $out);
    }
}
