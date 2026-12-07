<?php
declare(strict_types=1);

namespace Kalyx\Installer;

use Kalyx\Core\I18n\Translator;

defined('KALYX_ENTRY') || exit;

/**
 * Prepara el servidor antes de comprobar los requisitos (ADR-0037), para que una instalación en
 * limpio no necesite pasos manuales:
 *
 * - crea las carpetas de trabajo que falten (storage/*, public/media);
 * - repone los .htaccess de protección que falten (muchos FTP no suben archivos ocultos) con
 *   las copias visibles de installer/protect/. Nunca sobrescribe uno existente.
 *
 * Solo escribe contenido fijo del propio paquete: nada procede de la petición.
 */
final class ServerPreparer
{
    /** Carpetas de trabajo (las mismas que Requirements exige escribibles). */
    public const DIRS = ['storage', 'storage/logs', 'storage/sessions', 'storage/cache', 'storage/app/receipts', 'storage/media', 'public/media'];

    /** Carpetas internas protegidas con «Require all denied» (si existen en el paquete). */
    public const DENY_DIRS = ['app', 'config', 'database', 'docs', 'lang', 'modules', 'storage', 'tests', 'vendor', 'installer/src', 'installer/templates'];

    /** destino => copia en installer/protect/ */
    public const FILES = [
        '.htaccess' => 'root.htaccess',
        'public/.htaccess' => 'public.htaccess',
        'public/media/.htaccess' => 'media.htaccess',
    ];

    private readonly Translator $tr;

    public function __construct(private readonly string $root, ?Translator $translator = null)
    {
        $this->tr = $translator ?? new Translator($root);
    }

    /** @var list<string> */
    private array $failed = [];

    /** @return list<string> lo que no se pudo crear o reponer (sin permiso de escritura) */
    public function failed(): array
    {
        return $this->failed;
    }

    /** @return list<string> lo que se ha creado, para mostrarlo en el Wizard */
    public function prepare(): array
    {
        $done = [];
        $this->failed = [];
        foreach (self::DIRS as $dir) {
            $path = $this->root . '/' . $dir;
            if (!is_dir($path)) {
                if (@mkdir($path, 0770, true)) {
                    $done[] = $this->tr->t('Carpeta {carpeta}/ creada', ['carpeta' => $dir]);
                } else {
                    $this->failed[] = $this->tr->t('No se pudo crear {carpeta}/: créala a mano con permiso de escritura para el servidor web', ['carpeta' => $dir]);
                }
            }
        }
        $targets = self::FILES;
        foreach (self::DENY_DIRS as $dir) {
            $targets[$dir . '/.htaccess'] = 'deny.htaccess';
        }
        foreach ($targets as $target => $copy) {
            $path = $this->root . '/' . $target;
            $source = $this->root . '/installer/protect/' . $copy;
            if (is_file($path) || !is_dir(dirname($path)) || !is_file($source)) {
                continue;
            }
            if (@copy($source, $path)) {
                @chmod($path, 0644);
                $done[] = $this->tr->t('Protección {archivo} repuesta', ['archivo' => $target]);
            } else {
                $this->failed[] = $this->tr->t('No se pudo reponer {archivo} (el servidor no puede escribir ahí): súbelo desde installer/protect/{copia}', ['archivo' => $target, 'copia' => $copy]);
            }
        }
        return $done;
    }
}
