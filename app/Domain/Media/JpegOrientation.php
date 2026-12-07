<?php
declare(strict_types=1);

namespace Kalyx\Domain\Media;

defined('KALYX_ENTRY') || exit;

/**
 * Lee la etiqueta Orientation (0x0112) del EXIF de un JPEG sin depender de la extensión
 * exif. Solo lectura de unos pocos bytes con límites: ante cualquier dato raro, 1 (normal).
 */
final class JpegOrientation
{
    public static function read(string $jpeg): int
    {
        $len = strlen($jpeg);
        if ($len < 4 || substr($jpeg, 0, 2) !== "\xFF\xD8") {
            return 1;
        }
        $pos = 2;
        while ($pos + 4 <= $len) {
            if ($jpeg[$pos] !== "\xFF") {
                return 1;
            }
            $marker = ord($jpeg[$pos + 1]);
            if ($marker === 0xDA || $marker === 0xD9) { // inicio de los datos de imagen o fin: sin EXIF
                return 1;
            }
            $size = unpack('n', substr($jpeg, $pos + 2, 2))[1];
            if ($size < 2 || $pos + 2 + $size > $len) {
                return 1;
            }
            if ($marker === 0xE1 && substr($jpeg, $pos + 4, 6) === "Exif\0\0") {
                return self::fromTiff(substr($jpeg, $pos + 10, $size - 8));
            }
            $pos += 2 + $size;
        }
        return 1;
    }

    private static function fromTiff(string $tiff): int
    {
        if (strlen($tiff) < 8) {
            return 1;
        }
        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return 1;
        }
        $u16 = static fn (int $at): int => unpack($order === 'II' ? 'v' : 'n', substr($tiff, $at, 2))[1];
        $u32 = static fn (int $at): int => unpack($order === 'II' ? 'V' : 'N', substr($tiff, $at, 4))[1];
        $ifd = $u32(4);
        if ($ifd < 8 || $ifd + 2 > strlen($tiff)) {
            return 1;
        }
        $count = min($u16($ifd), 256);
        for ($i = 0; $i < $count; $i++) {
            $entry = $ifd + 2 + $i * 12;
            if ($entry + 12 > strlen($tiff)) {
                return 1;
            }
            if ($u16($entry) === 0x0112) {
                $value = $u16($entry + 8);
                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }
        return 1;
    }
}
