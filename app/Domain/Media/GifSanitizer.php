<?php
declare(strict_types=1);

namespace Kalyx\Domain\Media;

defined('KALYX_ENTRY') || exit;

/**
 * Reescritura segura de GIF (ADR-0025, M3). GD solo conserva el primer fotograma, así que
 * los GIF animados no se re-codifican: se recorre su estructura y se escribe un archivo
 * nuevo solo con cabecera, paletas, fotogramas, control de animación y bucle (NETSCAPE2.0).
 * Se descartan comentarios, texto plano, extensiones de aplicación desconocidas y todo
 * lo que haya tras el final. Cualquier estructura inválida rechaza el archivo.
 */
final class GifSanitizer
{
    public const MAX_FRAMES = 300;
    public const MAX_SIDE = 8000;
    public const MAX_TOTAL_PIXELS = 40_000_000;

    /**
     * @return array{bytes: string, width: int, height: int, frames: int, duration_ms: int}
     * @throws MediaException 422 si no es un GIF válido o supera los límites
     */
    public static function sanitize(string $gif): array
    {
        $len = strlen($gif);
        $pos = 0;
        $read = static function (int $n) use ($gif, $len, &$pos): string {
            if ($n < 0 || $pos + $n > $len) {
                throw new MediaException([t('El GIF está incompleto o dañado.')]);
            }
            $chunk = substr($gif, $pos, $n);
            $pos += $n;
            return $chunk;
        };
        // Sub-bloques de datos: longitud (1 byte) + datos, hasta un bloque de longitud 0.
        $subBlocks = static function () use ($read): string {
            $out = '';
            while (true) {
                $size = ord($read(1));
                $out .= chr($size);
                if ($size === 0) {
                    return $out;
                }
                $out .= $read($size);
            }
        };

        $header = $read(6);
        if ($header !== 'GIF87a' && $header !== 'GIF89a') {
            throw new MediaException([t('No es un GIF válido.')]);
        }
        $screen = $read(7);
        ['w' => $width, 'h' => $height] = unpack('vw/vh', $screen);
        if ($width < 1 || $height < 1 || $width > self::MAX_SIDE || $height > self::MAX_SIDE) {
            throw new MediaException([t('El GIF supera el tamaño máximo ({n} px por lado).', ['n' => self::MAX_SIDE])]);
        }
        $out = 'GIF89a' . $screen;
        $packed = ord($screen[4]);
        if ($packed & 0x80) {
            $out .= $read(3 * (2 ** (($packed & 0x07) + 1)));
        }

        $frames = 0;
        $pixels = 0;
        $duration = 0;
        while (true) {
            $block = $read(1);
            if ($block === "\x3B") { // fin: lo que venga después se descarta
                break;
            }
            if ($block === "\x2C") { // fotograma
                $descriptor = $read(9);
                ['w' => $fw, 'h' => $fh] = unpack('x4/vw/vh', $descriptor);
                if ($fw < 1 || $fh < 1) {
                    throw new MediaException([t('El GIF tiene un fotograma vacío.')]);
                }
                if (++$frames > self::MAX_FRAMES) {
                    throw new MediaException([t('El GIF tiene demasiados fotogramas (máximo {n}).', ['n' => self::MAX_FRAMES])]);
                }
                $pixels += $fw * $fh;
                if ($pixels > self::MAX_TOTAL_PIXELS) {
                    throw new MediaException([t('El GIF es demasiado grande en total (fotogramas × tamaño).')]);
                }
                $out .= $block . $descriptor;
                $local = ord($descriptor[8]);
                if ($local & 0x80) {
                    $out .= $read(3 * (2 ** (($local & 0x07) + 1)));
                }
                $minCode = $read(1);
                if (ord($minCode) < 2 || ord($minCode) > 8) {
                    throw new MediaException([t('El GIF está dañado (código LZW no válido).')]);
                }
                $out .= $minCode . $subBlocks();
                continue;
            }
            if ($block !== "\x21") {
                throw new MediaException([t('El GIF está dañado (bloque desconocido).')]);
            }
            $label = $read(1);
            if ($label === "\xF9") { // control gráfico: retardo y transparencia
                $size = $read(1);
                if ($size !== "\x04") {
                    throw new MediaException([t('El GIF está dañado (control gráfico).')]);
                }
                $data = $read(4);
                if ($read(1) !== "\x00") {
                    throw new MediaException([t('El GIF está dañado (control gráfico).')]);
                }
                $duration += unpack('v', substr($data, 1, 2))[1] * 10;
                $out .= "\x21\xF9\x04" . $data . "\x00";
            } elseif ($label === "\xFF") { // aplicación: solo el bucle de NETSCAPE2.0
                $size = ord($read(1));
                $app = $read($size);
                $data = $subBlocks();
                if ($size === 11 && $app === 'NETSCAPE2.0' && strlen($data) === 5 && $data[0] === "\x03" && $data[1] === "\x01") {
                    $out .= "\x21\xFF\x0B" . $app . $data;
                }
            } else { // comentario (FE), texto plano (01) u otras: se descartan
                $subBlocks();
            }
        }
        if ($frames === 0) {
            throw new MediaException([t('El GIF no tiene ninguna imagen.')]);
        }
        return ['bytes' => $out . "\x3B", 'width' => $width, 'height' => $height, 'frames' => $frames, 'duration_ms' => $duration];
    }
}
