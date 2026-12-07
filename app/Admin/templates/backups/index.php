<?php
defined('KALYX_ENTRY') || exit;
/**
 * Copias de seguridad (ADR-0050): crear, en curso, lista con descargar y borrar, conservar.
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $nonce
 * @var list<array<string, mixed>> $backups
 * @var string|null $running id del trabajo en curso
 * @var int $mediaSize bytes de los medios
 * @var int $keep copias que se conservan
 * @var int|null $free espacio libre en bytes
 */
$mb = static fn (int $bytes): string => number_format($bytes / 1048576, 1, ',', '.') . ' MB';
?>
<?php if ($running !== null): ?>
<section class="panel narrow" id="backup-job" data-step="<?= $e($url('/admin/backups/jobs/' . $running . '/step')) ?>">
  <h2><?= $e(t('Copia en curso')) ?></h2>
  <p role="status" aria-live="polite" id="backup-progress"><?= $e(t('Preparando la copia…')) ?></p>
  <progress id="backup-bar" max="100" value="0"></progress>
  <p class="muted small"><?= $e(t('No cierres esta página hasta que termine. Si la cierras, la copia a medias se borrará sola en un día.')) ?></p>
  <form method="post" action="<?= $e($url('/admin/backups/jobs/' . $running . '/step')) ?>" class="inline" id="backup-continue">
    <?= $csrfField ?><noscript><button class="btn" type="submit"><?= $e(t('Continuar')) ?></button></noscript>
  </form>
  <form method="post" action="<?= $e($url('/admin/backups/jobs/' . $running . '/cancel')) ?>" class="inline">
    <?= $csrfField ?><button class="btn btn-ghost" type="submit"><?= $e(t('Cancelar')) ?></button>
  </form>
</section>
<?php else: ?>
<section class="panel narrow">
  <h2><?= $e(t('Crear una copia')) ?></h2>
  <p class="muted small"><?= $e(t('La copia guarda la base de datos (páginas, usuarios, ajustes, formularios y auditoría) y, si quieres, los medios. Va cifrada con la frase de paso que escribas: sin ella no se puede abrir, y no se guarda en ningún sitio.')) ?></p>
  <form method="post" action="<?= $e($url('/admin/backups')) ?>" data-busy="<?= $e(t('Empezando…')) ?>">
    <?= $csrfField ?>
    <label class="check"><input type="checkbox" name="media" value="1" checked> <?= $e(t('Incluir los medios ({tam})', ['tam' => $mb($mediaSize)])) ?></label>
    <label class="check"><input type="checkbox" name="app_key" value="1" checked> <?= $e(t('Incluir la clave de la aplicación')) ?></label>
    <p class="hint"><?= $e(t('Con ella, al restaurar en otro servidor siguen funcionando las claves guardadas en el panel (SMTP, DeepL, IA y verificación en dos pasos). Va dentro del cifrado.')) ?></p>
    <div class="field">
      <label for="b-pass"><?= $e(t('Frase de paso')) ?></label>
      <input id="b-pass" name="passphrase" type="password" required minlength="12" autocomplete="new-password">
    </div>
    <div class="field">
      <label for="b-pass2"><?= $e(t('Repite la frase de paso')) ?></label>
      <input id="b-pass2" name="passphrase_confirm" type="password" required minlength="12" autocomplete="new-password">
      <p class="hint"><?= $e(t('Al menos 12 caracteres. Si la pierdes, la copia no se puede abrir.')) ?></p>
    </div>
    <?php if ($free !== null): ?><p class="muted small"><?= $e(t('Espacio libre en el servidor: {tam}', ['tam' => $mb($free)])) ?></p><?php endif; ?>
    <button class="btn" type="submit"><?= $e(t('Crear la copia')) ?></button>
  </form>
</section>
<?php endif; ?>

<section class="panel">
  <h2><?= $e(t('Copias guardadas')) ?></h2>
  <p><a class="btn btn-ghost" href="<?= $e($url('/admin/backups/restore')) ?>"><?= $e(t('Restaurar desde un archivo…')) ?></a></p>
  <div class="alert alert-warn" role="note"><?= $e(t('Una copia guardada en este servidor no te protege si el servidor se pierde: descárgala y guárdala en otro sitio.')) ?></div>
  <?php if ($backups === []): ?>
    <p class="muted"><?= $e(t('Todavía no hay copias.')) ?></p>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th><?= $e(t('Copia')) ?></th><th><?= $e(t('Fecha')) ?></th><th><?= $e(t('Tamaño')) ?></th><th><?= $e(t('Contenido')) ?></th><th><?= $e(t('Hecha por')) ?></th><th><span class="sr-only"><?= $e(t('Acciones')) ?></span></th></tr></thead>
      <tbody>
      <?php foreach ($backups as $b): ?>
        <tr>
          <td class="mono"><?= $e($b['name']) ?></td>
          <td class="mono"><?= $e(tdate((string) $b['created_at'])) ?></td>
          <td class="mono"><?= $e($mb((int) $b['size'])) ?></td>
          <td>
            <span class="pill pill-info"><?= $e(t('base de datos')) ?></span>
            <?php if (!empty($b['media'])): ?><span class="pill pill-info"><?= $e(t('medios')) ?></span><?php endif; ?>
            <?php if (!empty($b['key'])): ?><span class="pill pill-warn"><?= $e(t('clave')) ?></span><?php endif; ?>
          </td>
          <td><?= $e((string) ($b['actor_email'] ?? '—')) ?><?php if (!empty($b['automatic'])): ?> <span class="pill pill-muted"><?= $e(t('antes de restaurar')) ?></span><?php endif; ?></td>
          <td class="actions">
            <a href="<?= $e($url('/admin/backups/' . $b['name'] . '/download')) ?>"><?= $e(t('Descargar')) ?></a>
            <a href="<?= $e($url('/admin/backups/restore') . '?name=' . rawurlencode((string) $b['name'])) ?>"><?= $e(t('Restaurar')) ?></a>
            <form method="post" action="<?= $e($url('/admin/backups/' . $b['name'] . '/delete')) ?>" class="inline" data-confirm="<?= $e(t('¿Borrar esta copia del servidor?')) ?>">
              <?= $csrfField ?><button class="btn btn-sm btn-ghost" type="submit"><?= $e(t('Borrar')) ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <form method="post" action="<?= $e($url('/admin/backups/keep')) ?>" class="stack">
    <?= $csrfField ?>
    <div class="field">
      <label for="b-keep"><?= $e(t('Copias que se conservan en el servidor')) ?></label>
      <input id="b-keep" name="keep" type="number" min="1" max="20" value="<?= $e($keep) ?>">
      <p class="hint"><?= $e(t('Al crear una nueva, se borran las más antiguas que sobren.')) ?></p>
    </div>
    <button class="btn btn-ghost" type="submit"><?= $e(t('Guardar')) ?></button>
  </form>
</section>
<?php if ($running !== null): ?>
<script type="application/json" id="k-i18n"><?= \Kalyx\Core\Security\Escaper::js(\Kalyx\Core\I18n\Translator::current()->scriptCatalog(['public/assets/js/backups.js'])) ?></script>
<script type="module" src="<?= $e($url('/assets/js/backups.js')) ?>" nonce="<?= $e($nonce) ?>"></script>
<?php endif; ?>
