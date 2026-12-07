<?php
defined('KALYX_ENTRY') || exit;

use Kalyx\Admin\AuditLabels;

/**
 * @var callable $e
 * @var callable $url
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $pages
 * @var array{action: string, entity_type: string, entity_id: string, actor: string, from: string, to: string} $filters
 * @var list<string> $actions
 * @var list<string> $entityTypes
 * @var int|null $broken id de la primera fila inválida o null si la cadena es íntegra
 */
$query = static fn (array $extra): string => '?' . http_build_query(array_filter($extra + $filters, static fn ($v): bool => $v !== ''));
$filtered = array_filter($filters, static fn ($v): bool => $v !== '') !== [];
$pretty = static function (?string $json): string {
    $data = $json === null ? null : json_decode($json, true);
    return $data === null ? '' : (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};
?>
<?php if ($broken === null): ?>
  <div class="alert alert-ok" role="status">
    <?= $e(t('Cadena de hashes íntegra: ningún registro ha sido alterado ni eliminado. Comprobación hecha al cargar esta página.')) ?>
  </div>
<?php else: ?>
  <div class="alert alert-fail" role="alert">
    <?= $e(t('La cadena de auditoría está rota en el registro #{id}: ese registro o uno anterior ha sido alterado o eliminado. Compara los registros cercanos con la última copia de seguridad de la base de datos.', ['id' => $broken])) ?>
  </div>
<?php endif; ?>

<form class="filters panel" method="get" action="<?= $e($url('/admin/audit')) ?>" role="search">
  <div class="filter-grid">
    <div class="field">
      <label for="f-action"><?= $e(t('Evento')) ?></label>
      <select id="f-action" name="action">
        <option value=""><?= $e(t('Todos')) ?></option>
        <?php foreach ($actions as $action): ?>
          <option value="<?= $e($action) ?>"<?= $filters['action'] === $action ? ' selected' : '' ?>><?= $e($action) ?><?= AuditLabels::label($action) !== '' ? ' — ' . $e(AuditLabels::label($action)) : '' ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label for="f-actor"><?= $e(t('Usuario')) ?> <span class="muted"><?= $e(t('(email; «-» = sistema/anónimo)')) ?></span></label>
      <input id="f-actor" name="actor" value="<?= $e($filters['actor']) ?>" maxlength="255">
    </div>
    <div class="field">
      <label for="f-type"><?= $e(t('Entidad')) ?></label>
      <select id="f-type" name="entity_type">
        <option value=""><?= $e(t('Todas')) ?></option>
        <?php foreach ($entityTypes as $type): ?>
          <option value="<?= $e($type) ?>"<?= $filters['entity_type'] === $type ? ' selected' : '' ?>><?= $e($type) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label for="f-id"><?= $e(t('ID de entidad')) ?></label>
      <input id="f-id" name="entity_id" value="<?= $e($filters['entity_id']) ?>" maxlength="100">
    </div>
    <div class="field">
      <label for="f-from"><?= $e(t('Desde')) ?></label>
      <input id="f-from" name="from" type="date" value="<?= $e($filters['from']) ?>">
    </div>
    <div class="field">
      <label for="f-to"><?= $e(t('Hasta')) ?></label>
      <input id="f-to" name="to" type="date" value="<?= $e($filters['to']) ?>">
    </div>
  </div>
  <button class="btn btn-ghost" type="submit"><?= $e(t('Filtrar')) ?></button>
  <?php if ($filtered): ?><a class="btn btn-ghost" href="<?= $e($url('/admin/audit')) ?>"><?= $e(t('Quitar filtros')) ?></a><?php endif; ?>
</form>

<section class="panel">
  <h2><?= $e(t('{n, plural, one {1 registro} other {{n} registros}}', ['n' => $total])) ?></h2>
  <?php if ($rows === []): ?>
    <p class="muted"><?= $e(t('No hay registros que coincidan con el filtro.')) ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th>#</th><th><?= $e(t('Cuándo')) ?></th><th><?= $e(t('Evento')) ?></th><th><?= $e(t('Usuario')) ?></th><th><?= $e(t('Entidad')) ?></th><th>IP</th><th><?= $e(t('Detalle')) ?></th></tr></thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
            <tr<?= $broken !== null && (int) $row['id'] === $broken ? ' class="row-fail"' : '' ?>>
              <td class="mono"><?= $e($row['id']) ?></td>
              <td class="mono nowrap"><?= $e(tdate((string) $row['created_at'], 'full')) ?></td>
              <td>
                <span class="pill <?= $e(AuditLabels::pill((string) $row['action'])) ?>"><?= $e($row['action']) ?></span>
                <div class="muted small"><?= $e(AuditLabels::label((string) $row['action'])) ?></div>
              </td>
              <td><?= $row['actor_id'] === null ? '<span class="muted">—</span>' : $e($row['actor_email'] ?? '#' . $row['actor_id']) ?></td>
              <td class="mono"><?= $e($row['entity_type']) ?>:<?= $e($row['entity_id']) ?></td>
              <td class="mono"><?= $e($row['ip_address']) ?></td>
              <td>
                <details>
                  <summary><?= $e(t('ver')) ?></summary>
                  <?php if ($row['diff_payload'] !== null): ?><pre><?= $e($pretty((string) $row['diff_payload'])) ?></pre><?php endif; ?>
                  <dl class="kv kv-left">
                    <dt><?= $e(t('Navegador')) ?></dt><dd><?= $e($row['user_agent'] ?? '—') ?></dd>
                    <dt><?= $e(t('Hash')) ?></dt><dd title="<?= $e($row['current_hash']) ?>"><?= $e(substr((string) $row['current_hash'], 0, 16)) ?>…</dd>
                    <dt><?= $e(t('Anterior')) ?></dt><dd><?= $row['previous_hash'] === null ? '— (génesis)' : $e(substr((string) $row['previous_hash'], 0, 16)) . '…' ?></dd>
                  </dl>
                </details>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>

  <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="<?= $e(t('Paginación')) ?>">
      <?php if ($page > 1): ?><a href="<?= $e($url('/admin/audit') . $query(['page' => $page - 1])) ?>"><?= $e(t('← Más recientes')) ?></a><?php endif; ?>
      <span class="muted"><?= $e(t('Página {n} de {total}', ['n' => $page, 'total' => $pages])) ?></span>
      <?php if ($page < $pages): ?><a href="<?= $e($url('/admin/audit') . $query(['page' => $page + 1])) ?>"><?= $e(t('Más antiguos →')) ?></a><?php endif; ?>
    </nav>
  <?php endif; ?>
</section>
