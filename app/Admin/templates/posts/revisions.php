<?php
defined('KALYX_ENTRY') || exit;
/**
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $base
 * @var array<string, mixed> $post
 * @var list<array<string, mixed>> $revisions
 */
// Historial del cuerpo de una entrada o noticia (v5, V5-a).
$id = (int) $post['id'];
$pageRow = $post;
$canEdit = $post['deleted_at'] === null;
?>
<p><a href="<?= $e($url($base . '/' . $id . '/edit')) ?>"><?= $e(t('← Volver a la ficha')) ?></a></p>
<section class="panel panel-wide">
  <h2><?= $e(t('{n} revisiones (se conservan las 50 más recientes, además del borrador y de la publicada)', ['n' => count($revisions)])) ?></h2>
  <div class="table-wrap">
    <table>
      <thead><tr><th>#</th><th><?= $e(t('Fecha')) ?></th><th><?= $e(t('Autor')) ?></th><th><?= $e(t('Nota')) ?></th><th><?= $e(t('Estado')) ?></th><th><span class="sr-only"><?= $e(t('Acciones')) ?></span></th></tr></thead>
      <tbody>
        <?php foreach ($revisions as $rev): ?>
          <?php $rid = (int) $rev['id']; ?>
          <tr>
            <td class="mono"><?= $e($rid) ?></td>
            <td class="mono nowrap"><?= $e(tdate((string) $rev['created_at'], 'full')) ?></td>
            <td class="small"><?= $e($rev['author_email'] ?? '—') ?></td>
            <td class="small"><?= $e(t((string) ($rev['note'] ?? ''))) ?></td>
            <td>
              <?php if ($rid === $pageRow['draft_revision_id']): ?><span class="pill pill-info"><?= $e(t('borrador')) ?></span><?php endif; ?>
              <?php if ($rid === $pageRow['published_revision_id']): ?><span class="pill pill-ok"><?= $e(t('publicada')) ?></span><?php endif; ?>
            </td>
            <td class="actions">
              <a href="<?= $e($url($base . '/' . $id . '/preview') . '?revision=' . $rid) ?>" target="_blank" rel="noopener"><?= $e(t('Vista previa ↗')) ?></a>
              <?php if ($canEdit && $rid !== $pageRow['draft_revision_id']): ?>
                <form class="inline" method="post" action="<?= $e($url($base . '/' . $id . '/revisions/' . $rid . '/restore')) ?>"
                      data-confirm="<?= $e(t('¿Restaurar la revisión #{id} en el borrador? Se crea una revisión nueva; no se pierde nada.', ['id' => $rid])) ?>">
                  <?= $csrfField ?><button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Restaurar')) ?></button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
