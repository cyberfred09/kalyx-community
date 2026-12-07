<?php
defined('KALYX_ENTRY') || exit;
/**
 * Detalle de una respuesta (con la definición de su versión).
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array<string, mixed> $form
 * @var array<string, mixed> $item
 * @var list<array<string, mixed>> $fields
 * @var int $version
 * @var bool $canDelete
 */
use Modules\Forms\Domain\FormFields;

$base = '/admin/forms/' . $form['id'] . '/responses/' . $item['id'];
?>
<p><a href="<?= $e($url('/admin/forms/' . $form['id'] . '/responses')) ?>"><?= $e(t('← Respuestas de «{nombre}»', ['nombre' => $form['name']])) ?></a></p>
<section class="panel">
  <p class="muted small"><?= $e(t('Recibida el {fecha} · versión {version} del formulario', ['fecha' => tdate((string) $item['created_at'], 'full'), 'version' => $version])) ?><?php if ($item['page_title']): ?> · <?= $e(t('desde la página «{titulo}»', ['titulo' => $item['page_title']])) ?><?php endif; ?></p>
  <dl class="response">
    <?php foreach ($fields as $f): if (!FormFields::storesData($f['type'])) { continue; } ?>
      <dt><?= $e($f['label']) ?></dt>
      <dd><?= ($v = FormFields::display($f, $item['data'][$f['key']] ?? null)) === '' ? '<span class="muted">—</span>' : nl2br($e($v), false) ?></dd>
    <?php endforeach; ?>
  </dl>
  <div class="button-row">
    <?php foreach (['read' => t('Marcar como leída'), 'new' => t('Marcar como nueva'), 'archived' => t('Archivar')] as $status => $label): if ($status === $item['status']) { continue; } ?>
      <form class="inline" method="post" action="<?= $e($url($base . '/status')) ?>"><?= $csrfField ?><input type="hidden" name="status" value="<?= $e($status) ?>"><button class="btn btn-sm btn-ghost" type="submit"><?= $e($label) ?></button></form>
    <?php endforeach; ?>
    <?php if ($canDelete): ?>
      <form class="inline" method="post" action="<?= $e($url($base . '/delete')) ?>" data-confirm="<?= $e(t('¿Eliminar esta respuesta? No se puede deshacer.')) ?>"><?= $csrfField ?><button class="btn btn-sm btn-danger" type="submit"><?= $e(t('Eliminar')) ?></button></form>
    <?php endif; ?>
  </div>
</section>
