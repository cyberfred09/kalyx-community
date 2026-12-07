<?php
declare(strict_types=1);

namespace Kalyx\Domain\Media;

defined('KALYX_ENTRY') || exit;

/**
 * Validación estructural de vídeos subidos (ADR-0026): sin ffmpeg no se re-codifican, así
 * que se comprueba que el archivo es de verdad un contenedor MP4 (cajas ISO BMFF) o WebM
 * (EBML) bien formado, con una pista de vídeo de un códec admitido, y se leen dimensiones
 * y duración. Lee el archivo por partes: nunca carga el vídeo entero en memoria.
 */
final class VideoInspector
{
    private const MP4_BRANDS = ['isom', 'iso2', 'iso4', 'iso5', 'iso6', 'mp41', 'mp42', 'avc1', 'M4V ', 'M4VP', 'dash', 'mmp4', 'MSNV'];
    private const MP4_CODECS = ['avc1', 'avc3', 'hvc1', 'hev1', 'av01', 'vp09'];
    private const WEBM_CODECS = ['V_VP8', 'V_VP9', 'V_AV1'];
    private const MAX_MOOV = 32 * 1024 * 1024;

    /**
     * @return array{mime: string, ext: string, width: int, height: int, duration_ms: int|null}
     * @throws MediaException 415 si no es MP4/WebM, 422 si está dañado o no tiene vídeo admitido
     */
    public function inspect(string $path): array
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new MediaException([t('No se pudo leer el vídeo subido.')], 500);
        }
        try {
            // Tamaño del archivo abierto (fstat): filesize() puede devolver el de la caché de stat
            // de antes de escribir el último trozo (PHP 8.2), y el vídeo parecería truncado.
            $size = (int) (fstat($fh)['size'] ?? 0);
            $head = (string) fread($fh, 12);
            if (strlen($head) === 12 && substr($head, 4, 4) === 'ftyp') {
                return $this->mp4($fh, $size);
            }
            if (str_starts_with($head, "\x1A\x45\xDF\xA3")) {
                return $this->webm($fh, $size);
            }
            throw new MediaException([t('Tipo de vídeo no admitido. Se aceptan MP4 (H.264) y WebM.')], 415);
        } finally {
            fclose($fh);
        }
    }

    // ------------------------------------------------------------ MP4 (ISO BMFF)

    /** @param resource $fh */
    private function mp4($fh, int $size): array
    {
        $boxes = [];
        $pos = 0;
        $moov = null;
        while ($pos < $size) {
            fseek($fh, $pos);
            $header = (string) fread($fh, 8);
            if (strlen($header) < 8) {
                throw new MediaException([t('El vídeo MP4 está incompleto.')]);
            }
            ['len' => $len] = unpack('Nlen', $header);
            $type = substr($header, 4, 4);
            $headerLen = 8;
            if ($len === 1) {
                $big = (string) fread($fh, 8);
                $len = (int) (unpack('J', $big)[1] ?? 0);
                $headerLen = 16;
            } elseif ($len === 0) {
                $len = $size - $pos;
            }
            if ($len < $headerLen || $pos + $len > $size || !preg_match('/^[\x20-\x7E]{4}$/', $type)) {
                throw new MediaException([t('El vídeo MP4 está dañado (estructura no válida).')]);
            }
            $boxes[] = $type;
            if ($type === 'ftyp') {
                $ftyp = (string) fread($fh, min($len - $headerLen, 256));
                $brands = str_split(substr($ftyp, 0, 4) . substr($ftyp, 8), 4);
                if (array_intersect($brands, self::MP4_BRANDS) === []) {
                    throw new MediaException(['Formato MP4 no admitido (marca ' . preg_replace('/[^\x20-\x7E]/', '?', substr($ftyp, 0, 4)) . ').'], 415);
                }
            } elseif ($type === 'moov') {
                if ($len - $headerLen > self::MAX_MOOV) {
                    throw new MediaException([t('El vídeo MP4 tiene una cabecera demasiado grande.')]);
                }
                $moov = (string) fread($fh, $len - $headerLen);
            }
            $pos += $len;
            if (count($boxes) > 10_000) {
                throw new MediaException([t('El vídeo MP4 está dañado (demasiadas cajas).')]);
            }
        }
        if ($boxes[0] !== 'ftyp' || $moov === null || !in_array('mdat', $boxes, true)) {
            throw new MediaException([t('El vídeo MP4 está incompleto (faltan la cabecera o los datos).')]);
        }

        $duration = null;
        if (($mvhd = self::child($moov, 'mvhd')) !== null) {
            $v1 = ord($mvhd[0]) === 1;
            $scale = unpack('N', substr($mvhd, $v1 ? 20 : 12, 4))[1] ?? 0;
            $units = $v1 ? (unpack('J', substr($mvhd, 24, 8))[1] ?? 0) : (unpack('N', substr($mvhd, 16, 4))[1] ?? 0);
            $duration = $scale > 0 ? (int) round($units * 1000 / $scale) : null;
        }
        foreach (self::children($moov, 'trak') as $trak) {
            $mdia = self::child($trak, 'mdia');
            $hdlr = $mdia !== null ? self::child($mdia, 'hdlr') : null;
            if ($hdlr === null || substr($hdlr, 8, 4) !== 'vide') {
                continue;
            }
            $stsd = ($minf = self::child($mdia, 'minf')) !== null && ($stbl = self::child($minf, 'stbl')) !== null ? self::child($stbl, 'stsd') : null;
            $codec = $stsd !== null ? substr($stsd, 12, 4) : '';
            if (!in_array($codec, self::MP4_CODECS, true)) {
                throw new MediaException([t('Códec de vídeo no admitido ({codec}). Usa H.264.', ['codec' => preg_replace('/[^\x20-\x7E]/', '?', $codec)])], 415);
            }
            $tkhd = self::child($trak, 'tkhd');
            if ($tkhd === null || strlen($tkhd) < 84) {
                throw new MediaException([t('El vídeo MP4 está dañado (pista sin dimensiones).')]);
            }
            $width = (int) ((unpack('N', substr($tkhd, -8, 4))[1] ?? 0) >> 16);
            $height = (int) ((unpack('N', substr($tkhd, -4, 4))[1] ?? 0) >> 16);
            return ['mime' => 'video/mp4', 'ext' => 'mp4'] + self::size($width, $height) + ['duration_ms' => $duration];
        }
        throw new MediaException([t('El archivo MP4 no tiene pista de vídeo.')]);
    }

    /** Contenido de la primera caja hija de un tipo (sin su cabecera), o null. */
    private static function child(string $data, string $type): ?string
    {
        return self::children($data, $type)[0] ?? null;
    }

    /** @return list<string> contenidos de las cajas hijas de ese tipo */
    private static function children(string $data, string $type): array
    {
        $out = [];
        $pos = 0;
        $len = strlen($data);
        while ($pos + 8 <= $len) {
            $size = unpack('N', substr($data, $pos, 4))[1];
            $header = 8;
            if ($size === 1 && $pos + 16 <= $len) {
                $size = (int) unpack('J', substr($data, $pos + 8, 8))[1];
                $header = 16;
            } elseif ($size === 0) {
                $size = $len - $pos;
            }
            if ($size < $header || $pos + $size > $len) {
                break;
            }
            if (substr($data, $pos + 4, 4) === $type) {
                $out[] = substr($data, $pos + $header, $size - $header);
            }
            $pos += $size;
        }
        return $out;
    }

    // ------------------------------------------------------------ WebM (EBML / Matroska)

    /** @param resource $fh */
    private function webm($fh, int $size): array
    {
        fseek($fh, 0);
        $data = (string) fread($fh, min($size, 4 * 1024 * 1024)); // cabecera, Info y Tracks están al principio
        $pos = 0;
        [$id, $len, $start] = self::element($data, $pos);
        if ($id !== 0x1A45DFA3) {
            throw new MediaException([t('Tipo de vídeo no admitido.')], 415);
        }
        $docType = self::find(substr($data, $start, $len), 0x4282);
        if ($docType !== 'webm') {
            throw new MediaException([t('Solo se admiten vídeos WebM (no otros Matroska).')], 415);
        }
        $pos = $start + $len;
        [$id, $segLen, $segStart] = self::element($data, $pos);
        if ($id !== 0x18538067) {
            throw new MediaException([t('El vídeo WebM está dañado (sin segmento).')]);
        }
        $segment = substr($data, $segStart);
        $info = self::find($segment, 0x1549A966);
        $tracks = self::find($segment, 0x1654AE6B);
        if ($tracks === null) {
            throw new MediaException([t('El vídeo WebM está dañado (sin pistas).')]);
        }
        $duration = null;
        if ($info !== null) {
            $scaleRaw = self::find($info, 0x2AD7B1);
            $scale = $scaleRaw !== null ? self::uint($scaleRaw) : 1_000_000;
            $durRaw = self::find($info, 0x4489);
            if ($durRaw !== null && (strlen($durRaw) === 4 || strlen($durRaw) === 8)) {
                $value = strlen($durRaw) === 4 ? unpack('G', $durRaw)[1] : unpack('E', $durRaw)[1];
                $duration = is_finite($value) && $value >= 0 ? (int) round($value * $scale / 1_000_000) : null;
            }
        }
        foreach (self::all($tracks, 0xAE) as $entry) {
            $type = self::find($entry, 0x83);
            if ($type === null || self::uint($type) !== 1) {
                continue;
            }
            $codec = (string) self::find($entry, 0x86);
            if (!in_array($codec, self::WEBM_CODECS, true)) {
                throw new MediaException([t('Códec de vídeo no admitido ({codec}). Usa VP8, VP9 o AV1.', ['codec' => preg_replace('/[^\x20-\x7E]/', '?', substr($codec, 0, 20))])], 415);
            }
            $video = self::find($entry, 0xE0);
            $w = $video !== null ? self::find($video, 0xB0) : null;
            $h = $video !== null ? self::find($video, 0xBA) : null;
            return ['mime' => 'video/webm', 'ext' => 'webm'] + self::size($w !== null ? self::uint($w) : 0, $h !== null ? self::uint($h) : 0) + ['duration_ms' => $duration];
        }
        throw new MediaException([t('El archivo WebM no tiene pista de vídeo.')]);
    }

    /** @return array{0: int, 1: int, 2: int} id, longitud y posición de inicio del contenido */
    private static function element(string $data, int $pos): array
    {
        $id = self::vint($data, $pos, true);
        $len = self::vint($data, $pos, false);
        if ($id === null || $len === null) {
            throw new MediaException([t('El vídeo WebM está dañado.')]);
        }
        return [$id, min($len, strlen($data) - $pos), $pos];
    }

    /** Entero de longitud variable de EBML (el id conserva el marcador; la longitud no). */
    private static function vint(string $data, int &$pos, bool $keepMarker): ?int
    {
        if ($pos >= strlen($data)) {
            return null;
        }
        $first = ord($data[$pos]);
        $width = 1;
        while ($width <= 8 && !($first & (0x80 >> ($width - 1)))) {
            $width++;
        }
        if ($width > 8 || $pos + $width > strlen($data)) {
            return null;
        }
        $value = $keepMarker ? $first : $first & (0xFF >> $width);
        for ($i = 1; $i < $width; $i++) {
            $value = ($value << 8) | ord($data[$pos + $i]);
        }
        $pos += $width;
        if (!$keepMarker && $value === (1 << (7 * $width)) - 1) {
            $value = PHP_INT_MAX; // tamaño desconocido (segmento en directo): hasta el final
        }
        return $value;
    }

    private static function find(string $data, int $wanted): ?string
    {
        return self::all($data, $wanted, 1)[0] ?? null;
    }

    /** @return list<string> */
    private static function all(string $data, int $wanted, int $limit = 64): array
    {
        $out = [];
        $pos = 0;
        $guard = 0;
        while ($pos < strlen($data) && count($out) < $limit && $guard++ < 4096) {
            $id = self::vint($data, $pos, true);
            $len = self::vint($data, $pos, false);
            if ($id === null || $len === null) {
                break;
            }
            $len = min($len, strlen($data) - $pos);
            if ($id === $wanted) {
                $out[] = substr($data, $pos, $len);
            }
            $pos += $len;
        }
        return $out;
    }

    private static function uint(string $bytes): int
    {
        $value = 0;
        foreach (str_split(substr($bytes, 0, 8)) as $byte) {
            $value = ($value << 8) | ord($byte);
        }
        return $value;
    }

    /** @return array{width: int, height: int} */
    private static function size(int $width, int $height): array
    {
        if ($width < 16 || $height < 16 || $width > 8192 || $height > 8192) {
            throw new MediaException([t('El vídeo tiene unas dimensiones no válidas.')]);
        }
        return ['width' => $width, 'height' => $height];
    }
}
