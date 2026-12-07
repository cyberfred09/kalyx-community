<?php
defined('KALYX_ENTRY') || exit;
/**
 * Wizard · Restaurar una copia en lugar de instalar desde cero (ADR-0050, B8).
 *
 * @var callable $e
 * @var callable $url
 * @var callable $t
 * @var string $csrfField
 * @var list<string> $errors
 * @var list<string> $files copias .kxb en storage/backups
 * @var array<string, mixed>|null $summary manifiesto de la copia comprobada
 * @var string $limit upload_max_filesize
 * @var string $timezone
 */
?>
<h1><?= $e($t('Restaurar una copia')) ?></h1>
<p class="muted"><?= $e($t('Para mover un sitio: en lugar de crear un sitio vacío, se restaura una copia .kxb hecha en KALYX (contenido, ajustes, medios y cuentas). Después entrarás con una cuenta de la copia.')) ?></p>

<?php if ($errors !== []): ?>
  <div class="alert alert-fail" role="alert"><ul><?php foreach ($errors as $error): ?><li><?= $e($error) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<?php if ($summary === null): ?>
<form method="post" action="<?= $e($url('/install/restore')) ?>" enctype="multipart/form-data" data-busy="<?= $e($t('Comprobando la copia…')) ?>" autocomplete="off">
  <?= $csrfField ?>
  <?php if ($files !== []): ?>
    <div class="field">
      <label for="r-file"><?= $e($t('Copia que está en el servidor (storage/backups)')) ?></label>
      <select id="r-file" name="file"><option value=""><?= $e($t('— Ninguna —')) ?></option><?php foreach ($files as $f): ?><option value="<?= $e($f) ?>"><?= $e($f) ?></option><?php endforeach; ?></select>
    </div>
  <?php endif; ?>
  <div class="field">
    <label for="r-upload"><?= $e($t('O sube el archivo .kxb')) ?></label>
    <input id="r-upload" name="backup" type="file" accept=".kxb">
    <p class="hint"><?= $e($t('Este servidor admite subidas de hasta {limite}. Si la copia es mayor, cópiala por FTP a storage/backups/ con su nombre original (kalyx-….kxb) y recarga esta página.', ['limite' => $limit])) ?></p>
  </div>
  <div class="field"><label for="r-pass"><?= $e($t('Frase de paso de la copia')) ?></label><input id="r-pass" name="passphrase" type="password" required></div>
  <div class="actions">
    <a class="link" href="<?= $e($url('/install/database')) ?>"><?= $e($t('← Base de datos')) ?></a>
    <button class="btn" type="submit"><?= $e($t('Comprobar la copia')) ?></button>
  </div>
</form>
<?php else: ?>
<dl class="kv">
  <dt><?= $e($t('Sitio')) ?></dt><dd><?= $e((string) ($summary['site_name'] ?? '')) ?> · <?= $e((string) ($summary['site_url'] ?? '')) ?></dd>
  <dt><?= $e($t('Fecha')) ?></dt><dd><?= $e((string) ($summary['created_at'] ?? '')) ?></dd>
  <dt><?= $e($t('Versión')) ?></dt><dd>KALYX <?= $e((string) ($summary['kalyx_version'] ?? '')) ?></dd>
  <dt><?= $e($t('Contenido')) ?></dt><dd><?= $e($t('{p} páginas · {u} usuarios · {f} archivos de medios', ['p' => (int) ($summary['tables']['pages'] ?? 0), 'u' => (int) ($summary['tables']['users'] ?? 0), 'f' => (int) ($summary['files'] ?? 0)])) ?></dd>
</dl>
<?php if (empty($summary['has_key'])): ?><p class="hint"><?= $e($t('La copia no trae la clave de la aplicación: las claves guardadas en el panel (SMTP, DeepL, IA) habrá que volver a escribirlas.')) ?></p><?php endif; ?>
<form method="post" action="<?= $e($url('/install/restore/confirm')) ?>" data-busy="<?= $e($t('Restaurando… no cierres la página')) ?>" autocomplete="off">
  <?= $csrfField ?>
  <input type="hidden" name="timezone" value="<?= $e($timezone) ?>">
  <div class="field"><label for="r-pass2"><?= $e($t('Vuelve a escribir la frase de paso para restaurar')) ?></label><input id="r-pass2" name="passphrase" type="password" required></div>
  <p class="hint"><?= $e($t('Después, revisa en Ajustes la dirección del sitio si has cambiado de dominio.')) ?></p>
  <div class="actions">
    <a class="link" href="<?= $e($url('/install/restore')) ?>"><?= $e($t('← Elegir otra copia')) ?></a>
    <button class="btn" type="submit"><?= $e($t('Restaurar y terminar')) ?></button>
  </div>
</form>
<?php endif; ?>
