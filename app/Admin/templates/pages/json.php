<?php
defined('KALYX_ENTRY') || exit;
/**
 * Editor JSON avanzado (ADR-0016). Sin JavaScript: el servidor valida y guarda.
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array<string, mixed> $pageRow
 * @var string $source
 * @var int $base
 * @var list<array{path: string, message: string}> $errors
 * @var string|null $notice
 * @var list<array<string, mixed>> $catalog
 * @var list<array<string, mixed>> $parts
 */
$id = $pageRow['id'];
?>
<p><a href="<?= $e($url("/admin/pages/{$id}/edit")) ?>"><?= $e(t('← Volver a la página')) ?></a> ·
   <a href="<?= $e($url("/admin/pages/{$id}/preview")) ?>" target="_blank" rel="noopener"><?= $e(t('Vista previa del borrador ↗')) ?></a></p>

<div class="alert alert-info" role="note"><?= $e(t('Herramienta para usuarios con acceso total. Se edita el borrador (revisión de partida #{id}): la web no cambia hasta publicar.', ['id' => $base])) ?></div>
<?php if ($notice !== null): ?><div class="alert alert-ok" role="status"><?= $e($notice) ?></div><?php endif; ?>
<?php if ($errors !== []): ?>
  <div class="alert alert-fail" role="alert">
    <strong><?= $e(t('{n, plural, one {1 error:} other {{n} errores:}}', ['n' => count($errors)])) ?></strong>
    <ul class="errors"><?php foreach ($errors as $error): ?><li><?php if ($error['path'] !== ''): ?><code><?= $e($error['path']) ?></code> — <?php endif; ?><?= $e($error['message']) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>

<form method="post" action="<?= $e($url("/admin/pages/{$id}/json")) ?>" class="panel">
  <?= $csrfField ?>
  <input type="hidden" name="base_revision" value="<?= $e($base) ?>">
  <label for="structure" class="sr-only"><?= $e(t('Estructura JSON')) ?></label>
  <textarea id="structure" name="structure" class="code" rows="28" spellcheck="false" autocomplete="off"><?= $e($source) ?></textarea>
  <div class="form-grid stack">
    <div class="field"><label for="note"><?= $e(t('Nota de la revisión')) ?> <span class="muted"><?= $e(t('(opcional)')) ?></span></label><input id="note" name="note" maxlength="255"></div>
  </div>
  <div class="button-row">
    <button class="btn" type="submit" name="action" value="save"><?= $e(t('Guardar en el borrador')) ?></button>
    <button class="btn btn-ghost" type="submit" name="action" value="validate"><?= $e(t('Solo validar')) ?></button>
  </div>
</form>

<section class="panel stack">
  <?php require __DIR__ . '/_catalog.php'; ?>
  <?php if ($parts !== []): ?>
    <p class="small"><?= $e(t('Partes disponibles:')) ?> <?php foreach ($parts as $i => $part): ?><?= $i > 0 ? ' · ' : '' ?><code><?= $e($part['id']) ?></code> <?= $e($part['name']) ?> (<?= $e($part['region']) ?>)<?php endforeach; ?></p>
  <?php endif; ?>
</section>
