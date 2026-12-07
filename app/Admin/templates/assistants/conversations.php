<?php
defined('KALYX_ENTRY') || exit;
/**
 * Conversaciones de los asistentes (v3, V3-c; agent.conversations): lista con filtro por
 * valoración. Son datos personales: se borran solas pasada la retención.
 *
 * @var callable $e
 * @var callable $url
 * @var array{rows: list<array<string, mixed>>, total: int, page: int, pages: int} $list
 * @var string $rating
 * @var int $level 1 sitio, 2 clientes con sesión (V3-e2)
 * @var int $retention
 */
$filters = ['' => t('Todas'), 'up' => t('Útiles 👍'), 'down' => t('No útiles 👎'), 'none' => t('Sin valorar')];
$link = static fn (array $q): string => $url('/admin/assistants/conversations') . '?' . http_build_query(array_filter($q + ['level' => $level], static fn ($v): bool => $v !== '' && $v !== 1));
?>
<p class="muted"><?= $e(t('Conversaciones de los asistentes. Se borran solas a los {n, plural, one {1 día} other {{n} días}} de la última actividad; las del nivel 2, también cuando el cliente borra su cuenta.', ['n' => $retention])) ?></p>
<p class="toolbar"><span class="filters" role="group" aria-label="<?= $e(t('Nivel')) ?>">
  <?php foreach ([1 => t('Nivel 1 · Sitio'), 2 => t('Nivel 2 · Clientes')] as $lv => $label): ?>
    <a class="btn btn-sm<?= $level === $lv ? '' : ' btn-ghost' ?>" href="<?= $e($link(['level' => $lv, 'rating' => $rating])) ?>"<?= $level === $lv ? ' aria-current="page"' : '' ?>><?= $e($label) ?></a>
  <?php endforeach; ?>
</span>
<span class="filters" role="group" aria-label="<?= $e(t('Filtro')) ?>">
  <?php foreach ($filters as $key => $label): ?>
    <a class="btn btn-sm<?= $rating === $key ? '' : ' btn-ghost' ?>" href="<?= $e($link(['rating' => $key])) ?>"<?= $rating === $key ? ' aria-current="page"' : '' ?>><?= $e($label) ?></a>
  <?php endforeach; ?>
</span></p>
<section class="panel">
  <h2><?= $e(t('{n, plural, one {1 conversación} other {{n} conversaciones}}', ['n' => $list['total']])) ?></h2>
  <?php if ($list['rows'] === []): ?>
    <p class="muted"><?= $e(t('Aún no hay conversaciones.')) ?></p>
  <?php else: ?>
    <div class="table-wrap"><table>
      <thead><tr><th><?= $e(t('Última actividad')) ?></th><th><?= $e(t('Primera pregunta')) ?></th><th><?= $e(t('Mensajes')) ?></th><th><?= $e(t('Valoración')) ?></th><th><?= $e($level === 2 ? t('Cliente') : t('Página')) ?></th><th><?= $e(t('Fichas')) ?></th></tr></thead>
      <tbody>
        <?php foreach ($list['rows'] as $r): ?>
          <tr>
            <td class="nowrap"><a href="<?= $e($url('/admin/assistants/conversations/' . (int) $r['id'])) ?>"><?= $e(tdate((string) $r['last_at'], 'datetime')) ?></a></td>
            <td><?= $e(mb_strimwidth((string) ($r['first_question'] ?? ''), 0, 90, '…')) ?></td>
            <td><?= (int) $r['turns'] ?></td>
            <td><?= $r['rating'] === null ? '<span class="muted">—</span>' : ((int) $r['rating'] > 0 ? '👍' : '👎') ?></td>
            <td class="mono small"><?= $e($level === 2 ? (string) ($r['customer_email'] ?? '—') : $r['page_path']) ?></td>
            <td class="mono small"><?= $e(number_format((int) $r['input_tokens'] + (int) $r['output_tokens'], 0, ',', '.')) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
  <?php if ($list['pages'] > 1): ?>
    <nav class="pager" aria-label="<?= $e(t('Paginación')) ?>">
      <?php if ($list['page'] > 1): ?><a href="<?= $e($link(['rating' => $rating, 'page' => $list['page'] - 1])) ?>"><?= $e(t('← Más recientes')) ?></a><?php endif; ?>
      <span class="muted"><?= $e(t('Página {n} de {total}', ['n' => $list['page'], 'total' => $list['pages']])) ?></span>
      <?php if ($list['page'] < $list['pages']): ?><a href="<?= $e($link(['rating' => $rating, 'page' => $list['page'] + 1])) ?>"><?= $e(t('Más antiguos →')) ?></a><?php endif; ?>
    </nav>
  <?php endif; ?>
</section>
