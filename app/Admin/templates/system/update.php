<?php
defined('KALYX_ENTRY') || exit;
/**
 * Actualizar la base de datos tras subir una versión nueva (ADR-0035).
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var list<string> $pending
 * @var list<string> $drift
 * @var string $target
 * @var string $version
 * @var bool $canUpdate
 */
?>
<?php if ($pending === []): ?>
  <div class="alert alert-ok" role="status"><?= $e(t('La base de datos está al día con KALYX {version}.', ['version' => $version])) ?></div>
  <p><a href="<?= $e($url('/admin')) ?>"><?= $e(t('← Volver al escritorio')) ?></a></p>
<?php else: ?>
  <section class="panel">
    <h2><?= $e(t('Hay una versión nueva de KALYX')) ?></h2>
    <p><?= $e(t('Los archivos ya son de la versión {version}, pero la base de datos todavía no. Mientras tanto, el sitio público muestra un aviso de mantenimiento.', ['version' => $version])) ?></p>
    <p><?= $e(t('Cambios pendientes:')) ?></p>
    <ul class="mono">
      <?php foreach ($pending as $migration): ?>
        <li><?= $e($migration) ?></li>
      <?php endforeach; ?>
    </ul>
    <?php if ($drift !== []): ?>
      <div class="alert alert-fail" role="alert"><?= $e(t('Hay cambios ya aplicados cuyos archivos se han modificado ({lista}). No se puede actualizar hasta revisar los archivos de la versión.', ['lista' => implode(', ', $drift)])) ?></div>
    <?php elseif ($canUpdate): ?>
      <p class="muted"><?= $e(t('Recomendado: haz una copia de seguridad de la base de datos antes de continuar (desde el panel de tu hosting).')) ?></p>
      <form method="post" action="<?= $e($url('/admin/update')) ?>">
        <?= $csrfField ?>
        <button class="btn" type="submit"><?= $e(t('Actualizar la base de datos')) ?></button>
      </form>
    <?php else: ?>
      <div class="alert alert-warn" role="status"><?= $e(t('Un administrador con acceso total debe entrar en el panel y pulsar «Actualizar la base de datos».')) ?></div>
    <?php endif; ?>
  </section>
<?php endif; ?>
