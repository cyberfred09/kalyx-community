<?php
declare(strict_types=1);

namespace Kalyx\Domain\Media;

defined('KALYX_ENTRY') || exit;

/**
 * Inspección y re-codificación de imágenes con GD (ADR-0025, M1–M3).
 *
 * El tipo se decide por los bytes (finfo + cabecera de imagen), nunca por el nombre. Antes
 * de decodificar se comprueban dimensiones y memoria (bombas de descompresión). La salida
 * es siempre WebP generado por GD: los metadatos (EXIF, GPS, comentarios) y cualquier
 * carga escondida en el archivo original se pierden.
 */
final class ImageProcessor
{
    public const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    public const MAX_SIDE = 8000;
    public const MAX_PIXELS = 40_000_000;
    public const MASTER_SIDE = 2560;
    public const WIDTHS = [320, 640, 1024, 1600, 2560];
    public const MASTER_QUALITY = 90;
    public const VARIANT_QUALITY = 82;

    /**
     * Tipo real y dimensiones a partir de los bytes.
     *
     * @return array{mime: string, width: int, height: int}
     * @throws MediaException 415 si no es un tipo admitido, 422 si está dañada o es demasiado grande
     */
    public function inspect(string $bytes): array
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
        if (!in_array($mime, self::MIMES, true)) {
            throw new MediaException([t('Tipo de archivo no admitido. Se aceptan JPEG, PNG, WebP y GIF.')], 415);
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ($info['mime'] ?? '') !== $mime) {
            throw new MediaException([t('La imagen está dañada o no coincide con su tipo.')]);
        }
        [$width, $height] = $info;
        self::checkSize($width, $height);
        return ['mime' => $mime, 'width' => $width, 'height' => $height];
    }

    /** @throws MediaException */
    public static function checkSize(int $width, int $height): void
    {
        if ($width < 1 || $height < 1) {
            throw new MediaException([t('La imagen está dañada (dimensiones no válidas).')]);
        }
        if ($width > self::MAX_SIDE || $height > self::MAX_SIDE || $width * $height > self::MAX_PIXELS) {
            throw new MediaException([t('La imagen es demasiado grande: máximo {n} px por lado y 40 megapíxeles.', ['n' => self::MAX_SIDE])]);
        }
        // Memoria para decodificar (4 bytes por píxel) más el escalado: no debe acercarse al límite de PHP.
        $limit = self::memoryLimit();
        $needed = (int) ($width * $height * 4 * 2.2);
        if ($limit > 0 && memory_get_usage(true) + $needed > $limit * 0.85) {
            throw new MediaException([t('La imagen necesita más memoria de la disponible en el servidor; redúcela antes de subirla.')]);
        }
    }

    /**
     * Decodifica, endereza (EXIF) y genera el maestro y los derivados WebP.
     *
     * @return array{width: int, height: int, master: string, variants: list<array{w: int, h: int, bytes: string}>}
     */
    public function process(string $bytes, string $mime): array
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new MediaException([t('No se pudo leer la imagen (dañada o formato no admitido).')]);
        }
        try {
            if (!imageistruecolor($image)) {
                imagepalettetotruecolor($image);
            }
            if ($mime === 'image/jpeg') {
                $image = self::orient($image, JpegOrientation::read($bytes));
            }
            imagealphablending($image, false);
            imagesavealpha($image, true);
            $width = imagesx($image);
            $height = imagesy($image);

            $masterImage = self::scaleToFit($image, self::MASTER_SIDE);
            $master = self::webp($masterImage, self::MASTER_QUALITY);
            if ($masterImage !== $image) {
                imagedestroy($masterImage);
            }

            $variants = [];
            foreach (self::widths($width) as $w) {
                $scaled = $w === $width ? $image : self::resize($image, $w, max(1, (int) round($height * $w / $width)));
                $variants[] = ['w' => imagesx($scaled), 'h' => imagesy($scaled), 'bytes' => self::webp($scaled, self::VARIANT_QUALITY)];
                if ($scaled !== $image) {
                    imagedestroy($scaled);
                }
            }
            return ['width' => $width, 'height' => $height, 'master' => $master, 'variants' => $variants];
        } finally {
            imagedestroy($image);
        }
    }

    /**
     * Anchos de los derivados: los de la lista menores que la imagen, más su propio ancho
     * si es menor que el máximo (nunca se amplía).
     *
     * @return list<int>
     */
    public static function widths(int $width): array
    {
        $out = array_values(array_filter(self::WIDTHS, static fn (int $w): bool => $w < $width));
        $out[] = min($width, self::MASTER_SIDE);
        return array_values(array_unique($out));
    }

    private static function orient(\GdImage $image, int $orientation): \GdImage
    {
        $flip = static function (\GdImage $img, int $mode): \GdImage {
            imageflip($img, $mode);
            return $img;
        };
        $rotate = static function (\GdImage $img, int $angle): \GdImage {
            $rotated = imagerotate($img, $angle, 0);
            if ($rotated === false) {
                return $img;
            }
            imagedestroy($img);
            return $rotated;
        };
        return match ($orientation) {
            2 => $flip($image, IMG_FLIP_HORIZONTAL),
            3 => $rotate($image, 180),
            4 => $flip($image, IMG_FLIP_VERTICAL),
            5 => $rotate($flip($image, IMG_FLIP_HORIZONTAL), 90),
            6 => $rotate($image, -90),
            7 => $rotate($flip($image, IMG_FLIP_HORIZONTAL), -90),
            8 => $rotate($image, 90),
            default => $image,
        };
    }

    /**
     * Copia de una imagen para un modelo de visión (v4, V4-d: OCR): enderezada (EXIF), con el lado
     * mayor ≤ $side y en JPEG sobre fondo blanco (lo leen todos los proveedores y pesa poco).
     * null si GD no la puede leer.
     */
    public static function forVision(string $bytes, string $mime, int $side = 2000): ?string
    {
        $image = function_exists('imagecreatefromstring') ? @imagecreatefromstring($bytes) : false;
        if ($image === false) {
            return null;
        }
        try {
            if (!imageistruecolor($image)) {
                imagepalettetotruecolor($image);
            }
            if ($mime === 'image/jpeg') {
                $image = self::orient($image, JpegOrientation::read($bytes));
            }
            $w = imagesx($image);
            $h = imagesy($image);
            $ratio = min(1, $side / max($w, $h));
            $out = imagecreatetruecolor(max(1, (int) round($w * $ratio)), max(1, (int) round($h * $ratio)));
            imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
            imagecopyresampled($out, $image, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
            ob_start();
            try {
                imagejpeg($out, null, 85);
                return (string) ob_get_contents();
            } finally {
                ob_end_clean();
                imagedestroy($out);
            }
        } finally {
            imagedestroy($image);
        }
    }

    private static function scaleToFit(\GdImage $image, int $side): \GdImage
    {
        $w = imagesx($image);
        $h = imagesy($image);
        if (max($w, $h) <= $side) {
            return $image;
        }
        $ratio = $side / max($w, $h);
        return self::resize($image, max(1, (int) round($w * $ratio)), max(1, (int) round($h * $ratio)));
    }

    private static function resize(\GdImage $image, int $w, int $h): \GdImage
    {
        $out = imagecreatetruecolor($w, $h);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $image, 0, 0, 0, 0, $w, $h, imagesx($image), imagesy($image));
        return $out;
    }

    private static function webp(\GdImage $image, int $quality): string
    {
        ob_start();
        try {
            if (!imagewebp($image, null, $quality)) {
                throw new MediaException([t('No se pudo generar la imagen WebP.')], 500);
            }
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private static function memoryLimit(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return 0;
        }
        $value = (int) $raw;
        return match (strtolower(substr($raw, -1))) {
            'g' => $value * 1024 ** 3,
            'm' => $value * 1024 ** 2,
            'k' => $value * 1024,
            default => $value,
        };
    }
}
