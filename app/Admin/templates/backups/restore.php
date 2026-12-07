<?php
defined('KALYX_ENTRY') || exit;
/**
 * Restaurar una copia (ADR-0050, B6–B7): elegir o subir, frase de paso, resumen y confirmación.
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $nonce
 * @var string $step choose | passphrase | confirm
 * @var string|null $source name:<archivo> | upload:<id>
 * @var string $label
 * @var array<string, mixed>|null $summary
 * @var string $siteName nombre actual (para la confirmación escrita)
 * @var bool $mfa quien restaura tiene 2FA
 */
?>
<div class="alert alert-warn" role="note"><?= $e(t('Restaurar sustituye todo el contenido, los ajustes y las cuentas de este sitio por los de la copia. Antes se hace una copia automática del estado actual.')) ?></div>

<?php if ($step === 'choose'): ?>
<section class="panel narrow">
  <h2><?= $e(t('Subir una copia')) ?></h2>
  <p class="muted small"><?= $e(t('Elige un archivo .kxb de tu ordenador. Se sube por partes, así que no importa su tamaño. Para restaurar una copia guardada en el servidor, usa «Restaurar» en la lista de copias.')) ?></p>
  <form id="restore-upload" data-upload="<?= $e($url('/admin/backups/upload')) ?>" data-next="<?= $e($url('/admin/backups/restore')) ?>">
    <?= $csrfField ?>
    <div class="field"><label for="r-file"><?= $e(t('Archivo de copia (.kxb)')) ?></label><input id="r-file" type="file" accept=".kxb" required></div>
    <progress id="r-bar" max="100" value="0" hidden></progress>
    <p id="r-status" role="status" aria-live="polite" class="muted small"></p>
    <button class="btn" type="submit"><?= $e(t('Subir')) ?></button>
    <noscript><p class="hint"><?= $e(t('Sin JavaScript no se puede subir: copia el archivo por FTP a storage/backups/ con un nombre como kalyx-sitio-20260101-000000.kxb y aparecerá en la lista.')) ?></p></noscript>
  </form>
</section>
<script type="application/json" id="k-i18n"><?= \Kalyx\Core\Security\Escaper::js(\Kalyx\Core\I18n\Translator::current()->scriptCatalog(['public/assets/js/backups-upload.js'])) ?></script>
<script type="module" src="<?= $e($url('/assets/js/backups-upload.js')) ?>" nonce="<?= $e($nonce) ?>"></script>

<?php elseif ($step === 'passphrase'): ?>
<section class="panel narrow">
  <h2><?= $e(t('Comprobar la copia')) ?></h2>
  <p><?= $e(t('Copia: {nombre}', ['nombre' => $label])) ?></p>
  <p class="muted small"><?= $e(t('Se comprueba la copia entera (cifrado, contenido y versión) sin tocar nada del sitio.')) ?></p>
  <form method="post" action="<?= $e($url('/admin/backups/restore/inspect')) ?>" data-busy="<?= $e(t('Comprobando…')) ?>">
    <?= $csrfField ?>
    <input type="hidden" name="source" value="<?= $e($source) ?>">
    <div class="field"><label for="r-pass"><?= $e(t('Frase de paso de la copia')) ?></label><input id="r-pass" name="passphrase" type="password" required autocomplete="off"></div>
    <button class="btn" type="submit"><?= $e(t('Comprobar')) ?></button>
  </form>
</section>

<?php else: ?>
<section class="panel narrow">
  <h2><?= $e(t('Resumen de la copia')) ?></h2>
  <dl class="kv">
    <dt><?= $e(t('Sitio')) ?></dt><dd><?= $e($summary['site_name']) ?><?= $summary['site_url'] !== '' ? ' · ' . $e($summary['site_url']) : '' ?></dd>
    <dt><?= $e(t('Fecha')) ?></dt><dd><?= $e(tdate((string) $summary['created_at'])) ?></dd>
    <dt><?= $e(t('Versión')) ?></dt><dd>KALYX <?= $e($summary['kalyx_version']) ?> · <?= $e($summary['engine'] === 'pgsql' ? 'PostgreSQL' : 'MySQL/MariaDB') ?></dd>
    <dt><?= $e(t('Contenido')) ?></dt><dd><?= $e(t('{p} páginas · {u} usuarios · {f} archivos de medios', ['p' => $summary['pages'], 'u' => $summary['users'], 'f' => $summary['files']])) ?></dd>
  </dl>
  <?php if (!$summary['media']): ?><p class="hint"><?= $e(t('La copia no trae los medios: se conservan los actuales.')) ?></p><?php endif; ?>

  <form method="post" action="<?= $e($url('/admin/backups/restore')) ?>" data-busy="<?= $e(t('Restaurando… no cierres la página')) ?>">
    <?= $csrfField ?>
    <input type="hidden" name="source" value="<?= $e($source) ?>">
    <?php if ($summary['key_differs']): ?>
      <fieldset class="bare checks">
        <legend><?= $e(t('Clave de la aplicación')) ?></legend>
        <label class="check"><input type="radio" name="use_key" value="1" checked> <?= $e(t('Usar la de la copia (recomendado al mover un sitio): siguen funcionando el SMTP, DeepL, la IA y la verificación en dos pasos.')) ?></label>
        <label class="check"><input type="radio" name="use_key" value="0"> <?= $e(t('Conservar la de este servidor: habrá que volver a escribir esas claves y se desactivará la verificación en dos pasos de las cuentas que la tengan.')) ?></label>
      </fieldset>
    <?php elseif (!$summary['has_key']): ?>
      <p class="hint"><?= $e(t('La copia no trae la clave de la aplicación: las claves guardadas en el panel (SMTP, DeepL, IA) habrá que volver a escribirlas.')) ?></p>
      <input type="hidden" name="use_key" value="0">
    <?php endif; ?>
    <div class="field"><label for="r-pass2"><?= $e(t('Frase de paso de la copia')) ?></label><input id="r-pass2" name="passphrase" type="password" required autocomplete="off"></div>
    <div class="field"><label for="r-pw"><?= $e(t('Tu contraseña')) ?></label><input id="r-pw" name="password" type="password" required autocomplete="current-password"></div>
    <?php if ($mfa): ?>
      <div class="field"><label for="r-code"><?= $e(t('Código de la app')) ?></label><input id="r-code" name="code" required maxlength="16" autocomplete="one-time-code"></div>
    <?php endif; ?>
    <div class="field">
      <label for="r-name"><?= $e(t('Para confirmar, escribe el nombre de este sitio: {nombre}', ['nombre' => $siteName])) ?></label>
      <input id="r-name" name="confirm_name" required autocomplete="off" spellcheck="false">
    </div>
    <p class="hint"><?= $e(t('Al terminar se cerrarán todas las sesiones, también la tuya: entrarás con una cuenta de la copia.')) ?></p>
    <button class="btn btn-danger" type="submit"><?= $e(t('Restaurar esta copia')) ?></button>
  </form>
</section>
<?php endif; ?>
