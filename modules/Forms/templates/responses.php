<?php
defined('KALYX_ENTRY') || exit;
/**
 * Respuestas de un formulario: filtros, tabla y exportación CSV.
 *
 * @var callable $e
 * @var callable $url
 * @var array<string, mixed> $form
 * @var list<array<string, mixed>> $columns
 * @var list<array<string, mixed>> $items
 * @var int $total
 * @var int $page
 * @var int $pages
 * @var array{status: string, from: string, to: string, q: string} $filters
 * @var bool $canExport
 * @var bool $canDelete
 */
use Modules\Forms\Domain\FormFields;

$states = ['new' => [t('nueva'), 'pill-ok', t('Nuevas')], 'read' => [t('leída'), '', t('Leídas')], 'archived' => [t('archivada'), 'pill-warn', t('Archivadas')]];
$shown = array_slice($columns, 0, 5);
$query = static fn (array $extra = []): string => http_build_query(array_filter($extra + $filters, static fn ($v): bool => $v !== '' && $v !== null));
?>
<p><a href="<?= $e($url('/admin/forms')) ?>"><?= $e(t('← Formularios')) ?></a> · <a href="<?= $e($url('/admin/forms/' . $form['id'] . '/summary') . ($query() !== '' ? '?' . $query() : '')) ?>"><?= $e(t('Ver el resumen')) ?></a></p>
<section class="panel">
  <form class="toolbar" method="get" action="<?= $e($url('/admin/forms/' . $form['id'] . '/responses')) ?>">
    <div class="filters">
      <label class="sr-only" for="r-q"><?= $e(t('Buscar')) ?></label><input id="r-q" type="search" name="q" value="<?= $e($filters['q']) ?>" placeholder="<?= $e(t('Buscar en las respuestas')) ?>" maxlength="100">
      <label class="sr-only" for="r-st"><?= $e(t('Estado')) ?></label>
      <select id="r-st" name="status"><option value=""><?= $e(t('Todas')) ?></option>
        <?php foreach ($states as $k => [, , $l]): ?><option value="<?= $e($k) ?>"<?= $filters['status'] === $k ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select>
      <label class="small muted" for="r-from"><?= $e(t('Desde')) ?></label><input id="r-from" type="date" name="from" value="<?= $e($filters['from']) ?>">
      <label class="small muted" for="r-to"><?= $e(t('Hasta')) ?></label><input id="r-to" type="date" name="to" value="<?= $e($filters['to']) ?>">
      <button class="btn btn-ghost" type="submit"><?= $e(t('Filtrar')) ?></button>
    </div>
    <span class="muted small"><?= $e(t('{n, plural, one {1 respuesta} other {{n} respuestas}}', ['n' => $total])) ?></span>
  </form>
  <?php if ($canExport): ?>
    <p class="small"><?= $e(t('Exportar lo filtrado a CSV:')) ?>
      <a class="btn btn-sm btn-ghost" href="<?= $e($url('/admin/forms/' . $form['id'] . '/export') . '?' . $query(['sep' => ';'])) ?>"><?= $e(t('Excel / separado por «;»')) ?></a>
      <a class="btn btn-sm btn-ghost" href="<?= $e($url('/admin/forms/' . $form['id'] . '/export') . '?' . $query(['sep' => ','])) ?>"><?= $e(t('separado por «,»')) ?></a></p>
  <?php endif; ?>
  <?php if ($items === []): ?>
    <p class="muted"><?= $e(array_filter($filters) ? t('No hay respuestas con estos filtros.') : t('No hay respuestas todavía.')) ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th>#</th><th><?= $e(t('Fecha')) ?></th><th><?= $e(t('Estado')) ?></th>
          <?php foreach ($shown as $c): ?><th><?= $e($c['label']) ?><?php if ($c['retired']): ?> <span class="muted small"><?= $e(t('(retirado)')) ?></span><?php endif; ?></th><?php endforeach; ?></tr></thead>
        <tbody>
          <?php foreach ($items as $s): [$sl, $sp] = $states[$s['status']]; ?>
            <tr>
              <td><a href="<?= $e($url('/admin/forms/' . $form['id'] . '/responses/' . $s['id'])) ?>">#<?= $e($s['id']) ?></a></td>
              <td class="mono nowrap"><?= $e(tdate((string) $s['created_at'])) ?></td>
              <td><span class="pill <?= $e($sp) ?>"><?= $e($sl) ?></span></td>
              <?php foreach ($shown as $c): ?><td><?= $e(mb_strimwidth(FormFields::display($c, $s['data'][$c['key']] ?? null), 0, 80, '…')) ?></td><?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if (count($columns) > count($shown)): ?><p class="muted small"><?= $e(t('Se muestran las primeras {n} columnas; el resto, en el detalle de cada respuesta y en el CSV.', ['n' => count($shown)])) ?></p><?php endif; ?>
    <?php if ($pages > 1): ?>
      <nav class="pager" aria-label="<?= $e(t('Páginas')) ?>">
        <?php if ($page > 1): ?><a href="?<?= $e($query(['page' => $page - 1])) ?>"><?= $e(t('← Anterior')) ?></a><?php endif; ?>
        <span><?= $e(t('Página {n} de {total}', ['n' => $page, 'total' => $pages])) ?></span>
        <?php if ($page < $pages): ?><a href="?<?= $e($query(['page' => $page + 1])) ?>"><?= $e(t('Siguiente →')) ?></a><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</section>
