<?php
defined('KALYX_ENTRY') || exit;
/**
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array<string, mixed> $part
 * @var string $name
 * @var string $source
 * @var list<array{path: string, message: string}> $errors
 * @var string $label
 * @var list<array{id: int, title: string, slug: string}> $usage
 * @var bool $canJson
 * @var list<array<string, mixed>> $catalog
 */
?>
<p><a href="<?= $e($url('/admin/layout')) ?>"><?= $e(t('← Volver a diseño')) ?></a></p>
<div class="page-head">
  <div><span class="pill pill-info"><?= $e($label) ?></span><?php if ($part['is_default']): ?> <span class="pill pill-ok"><?= $e(t('por defecto')) ?></span><?php endif; ?></div>
  <div class="links small muted">
    <?php if ($usage !== []): ?><?= $e(t('Usada en:')) ?> <?php foreach (array_slice($usage, 0, 8) as $i => $p): ?><?= $i > 0 ? ', ' : '' ?><a href="<?= $e($url('/admin/pages/' . $p['id'] . '/edit')) ?>"><?= $e($p['title']) ?></a><?php endforeach; ?><?= count($usage) > 8 ? '…' : '' ?>
    <?php elseif ($part['is_default']): ?><?= $e(t('La heredan todas las páginas que usan la {region} por defecto.', ['region' => mb_strtolower($label)])) ?>
    <?php else: ?><?= $e(t('No la usa ninguna página.')) ?><?php endif; ?>
  </div>
</div>

<p><a class="btn" href="<?= $e($url('/admin/layout/parts/' . $part['id'] . '/editor')) ?>"><?= $e(t('Abrir editor visual')) ?></a></p>

<div class="alert alert-warn" role="note"><?= $e(t('Las partes no tienen borrador: al guardar, el cambio se ve al instante en todas las páginas que la usan.')) ?></div>
<?php if ($errors !== []): ?>
  <div class="alert alert-fail" role="alert">
    <ul class="errors"><?php foreach ($errors as $error): ?><li><?php if ($error['path'] !== ''): ?><code><?= $e($error['path']) ?></code> — <?php endif; ?><?= $e($error['message']) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>

<form method="post" action="<?= $e($url('/admin/layout/parts/' . $part['id'])) ?>" class="panel" data-busy="<?= $e(t('Guardando…')) ?>">
  <?= $csrfField ?>
  <input type="hidden" name="base_hash" value="<?= $e($part['structure_hash']) ?>">
  <div class="field narrow"><label for="name"><?= $e(t('Nombre')) ?></label><input id="name" name="name" required maxlength="100" value="<?= $e($name) ?>"></div>
  <?php if ($canJson): ?>
    <div class="field">
      <label for="structure"><?= $e(t('Estructura JSON')) ?></label>
      <textarea id="structure" name="structure" class="code" rows="22" spellcheck="false" autocomplete="off"><?= $e($source) ?></textarea>
      <p class="hint"><?= $e(t('Formato de parte:')) ?> <code>{"version": 1, "style": {…}, "spaces": […]}</code>.</p>
    </div>
  <?php else: ?>
    <p class="hint"><?= $e(t('Aquí solo se cambia el nombre. El contenido de la parte se edita con el editor visual:')) ?> <a href="<?= $e($url('/admin/layout/parts/' . $part['id'] . '/editor')) ?>"><?= $e(t('Abrir editor visual')) ?></a></p>
  <?php endif; ?>
  <button class="btn" type="submit"><?= $e(t('Guardar')) ?></button>
</form>

<?php if ($canJson): ?><section class="panel stack"><?php require __DIR__ . '/../pages/_catalog.php'; ?></section><?php endif; ?>
