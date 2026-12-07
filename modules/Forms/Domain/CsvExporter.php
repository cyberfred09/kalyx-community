<?php
declare(strict_types=1);

namespace Modules\Forms\Domain;

defined('KALYX_ENTRY') || exit;

/**
 * Exportación de respuestas a CSV (F9): UTF-8 con BOM (Excel), separador ; o , y protección
 * contra la inyección de fórmulas. Las columnas son los campos con datos de todas las
 * versiones: primero los de la versión actual y después los retirados.
 */
final class CsvExporter
{
    /**
     * @param array<string, mixed> $form con fields de la versión actual
     * @param list<array<string, mixed>> $versions todas las versiones
     * @param list<array<string, mixed>> $submissions
     */
    public static function export(array $form, array $versions, array $submissions, string $separator = ';'): string
    {
        $separator = $separator === ',' ? ',' : ';';
        $columns = [];
        foreach ([$form['fields'], ...array_reverse(array_column($versions, 'fields'))] as $fields) {
            foreach ($fields as $f) {
                if (FormFields::storesData($f['type']) && !isset($columns[$f['key']])) {
                    $columns[$f['key']] = $f;
                }
            }
        }
        $current = array_column($form['fields'], 'key');
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        $header = ['ID', 'Fecha', 'Estado', 'Página'];
        foreach ($columns as $key => $f) {
            $header[] = $f['label'] . (in_array($key, $current, true) ? '' : ' (retirado)');
        }
        fputcsv($out, array_map(self::cell(...), $header), $separator, '"', '');
        $states = ['new' => 'nueva', 'read' => 'leída', 'archived' => 'archivada'];
        foreach ($submissions as $s) {
            $row = [(string) $s['id'], date('Y-m-d H:i:s', strtotime((string) $s['created_at'])), $states[$s['status']] ?? $s['status'], (string) ($s['page_title'] ?? '')];
            foreach ($columns as $key => $f) {
                $row[] = FormFields::display($f, $s['data'][$key] ?? null);
            }
            fputcsv($out, array_map(self::cell(...), $row), $separator, '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    /** Un valor que una hoja de cálculo interpretaría como fórmula se convierte en texto. */
    public static function cell(string $value): string
    {
        $value = str_replace("\0", '', $value);
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }
}
