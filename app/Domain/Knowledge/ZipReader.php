<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

defined('KALYX_ENTRY') || exit;

/**
 * Lector mínimo de ZIP (v3, V3-b) para los DOCX, sin la extensión zip (que no siempre está en el
 * hosting): directorio central, entradas guardadas o comprimidas con deflate (zlib). Límite de
 * tamaño al descomprimir, contra las bombas ZIP.
 */
final class ZipReader
{
    public const MAX_ENTRY = 50 * 1024 * 1024;

    /** @var array<string, array{method: int, csize: int, size: int, offset: int}> */
    private array $entries = [];

    public function __construct(private readonly string $data)
    {
        $eocd = strrpos(substr($data, -66000), "PK\x05\x06");
        if ($eocd === false) {
            throw new KnowledgeException([t('El archivo no es un ZIP válido.')], 415);
        }
        $eocd += max(0, strlen($data) - 66000);
        $e = unpack('vdisk/vcdisk/ventries/vtotal/Vsize/Voffset', substr($data, $eocd + 4, 16));
        if (!is_array($e)) {
            throw new KnowledgeException([t('El archivo no es un ZIP válido.')], 415);
        }
        $pos = (int) $e['offset'];
        for ($i = 0; $i < (int) $e['total'] && $i < 10000; $i++) {
            if (substr($data, $pos, 4) !== "PK\x01\x02") {
                break;
            }
            $h = unpack('vver/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/vxlen/vclen/vdisk/vint/Vext/Voffset', substr($data, $pos + 4, 42));
            if (!is_array($h)) {
                break;
            }
            $name = substr($data, $pos + 46, (int) $h['nlen']);
            $this->entries[$name] = ['method' => (int) $h['method'], 'csize' => (int) $h['csize'], 'size' => (int) $h['size'], 'offset' => (int) $h['offset']];
            $pos += 46 + (int) $h['nlen'] + (int) $h['xlen'] + (int) $h['clen'];
        }
    }

    public function has(string $name): bool
    {
        return isset($this->entries[$name]);
    }

    public function read(string $name): ?string
    {
        $e = $this->entries[$name] ?? null;
        if ($e === null) {
            return null;
        }
        if ($e['size'] > self::MAX_ENTRY || substr($this->data, $e['offset'], 4) !== "PK\x03\x04") {
            throw new KnowledgeException([t('El archivo no es un ZIP válido.')], 415);
        }
        $l = unpack('vnlen/vxlen', substr($this->data, $e['offset'] + 26, 4));
        $raw = substr($this->data, $e['offset'] + 30 + (int) $l['nlen'] + (int) $l['xlen'], $e['csize']);
        $out = match ($e['method']) {
            0 => $raw,
            8 => @gzinflate($raw, self::MAX_ENTRY),
            default => false,
        };
        if (!is_string($out)) {
            throw new KnowledgeException([t('El archivo no es un ZIP válido.')], 415);
        }
        return $out;
    }
}
