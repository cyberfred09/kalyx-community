<?php
defined('KALYX_ENTRY') || exit;

/**
 * @var callable $e
 * @var callable $url
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $pages
 * @var array{q: string, status: string, lang: string} $filters
 * @var int|null $homeId
 * @var bool $canCreate
 * @var array{multi: bool, names: array<string, string>, codes: array<string, string>} $langs
 * @var array<int, array<string, array{id: int, status: string}>> $groups traducciones por grupo (ADR-0043)
 */
$query = static fn (array $extra): string => '?' . http_build_query(array_filter($extra + $filters, static fn ($v): bool => $v !== ''));
$status = static function (string $s) use ($e): string {
    ob_start();
    $status = $s;
    require __DIR__ . '/_status.php';
    return (string) ob_get_clean();
};
?>
<div class="toolbar">
  <form class="filters" method="get" action="<?= $e($url('/admin/pages')) ?>" role="search">
    <input type="search" name="q" value="<?= $e($filters['q']) ?>" placeholder="<?= $e(t('Buscar por título o slug')) ?>" aria-label="<?= $e(t('Buscar')) ?>">
    <select name="status" aria-label="<?= $e(t('Estado')) ?>">
      <option value=""><?= $e(t('Todos los estados')) ?></option>
      <?php foreach (['draft' => t('Borradores'), 'review' => t('En revisión'), 'published' => t('Publicadas')] as $value => $label): ?>
        <option value="<?= $e($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= $e($label) ?></option>
      <?php endforeach; ?>
    </select>
    <?php if ($langs['multi']): ?>
      <select name="lang" aria-label="<?= $e(t('Idioma')) ?>">
        <option value=""><?= $e(t('Todos los idiomas')) ?></option>
        <?php foreach ($langs['codes'] as $pageLocale => $code): ?>
          <option value="<?= $e($code) ?>" lang="<?= $e($code) ?>"<?= $filters['lang'] === $code ? ' selected' : '' ?>><?= $e($langs['names'][$pageLocale]) ?></option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>
    <button class="btn btn-ghost" type="submit"><?= $e(t('Filtrar')) ?></button>
  </form>
  <?php if ($canCreate): ?><a class="btn" href="<?= $e($url('/admin/pages/new')) ?>"><?= $e(t('+ Nueva página')) ?></a><?php endif; ?>
</div>

<section class="panel">
  <h2><?= $e(t('{n, plural, one {1 página} other {{n} páginas}}', ['n' => $total])) ?></h2>
  <?php if ($rows === []): ?>
    <p class="muted"><?= $e($filters['q'] !== '' || $filters['status'] !== '' || $filters['lang'] !== '' ? t('No hay páginas que coincidan con el filtro.') : t('No hay páginas todavía.')) ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th><?= $e(t('Título')) ?></th><th><?= $e(t('Dirección')) ?></th><?php if ($langs['multi']): ?><th><?= $e(t('Idioma')) ?></th><th><?= $e(t('Traducciones')) ?></th><?php endif; ?><th><?= $e(t('Estado')) ?></th><th><?= $e(t('Autor')) ?></th><th><?= $e(t('Modificada')) ?></th><th><span class="sr-only"><?= $e(t('Acciones')) ?></span></th></tr></thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td>
                <a href="<?= $e($url('/admin/pages/' . $row['id'] . '/edit')) ?>"><?= $e($row['title']) ?></a>
                <?php if ($row['id'] === $homeId): ?><span class="pill pill-info" title="<?= $e(t('Página de inicio del sitio')) ?>"><?= $e(t('inicio')) ?></span><?php endif; ?>
              </td>
              <td class="mono"><?= $e($row['public_path']) ?></td>
              <?php if ($langs['multi']): ?>
                <td><span class="pill" lang="<?= $e($langs['codes'][$row['locale']] ?? $row['locale']) ?>" title="<?= $e($langs['names'][$row['locale']] ?? $row['locale']) ?>"><?= $e(strtoupper($langs['codes'][$row['locale']] ?? $row['locale'])) ?></span></td>
                <td class="nowrap">
                  <?php $group = $groups[$row['translation_of'] ?? $row['id']] ?? []; ?>
                  <?php foreach ($langs['codes'] as $pageLocale => $code): if ($pageLocale === $row['locale']) { continue; } $other = $group[$pageLocale] ?? null; ?>
                    <?php if ($other === null): ?>
                      <span class="pill pill-muted" title="<?= $e(t('{idioma}: sin traducir', ['idioma' => $langs['names'][$pageLocale]])) ?>"><s><?= $e(strtoupper($code)) ?></s></span>
                    <?php else: ?>
                      <a class="pill <?= $other['status'] === 'published' ? 'pill-ok' : 'pill-warn' ?>" href="<?= $e($url('/admin/pages/' . $other['id'] . '/edit')) ?>" title="<?= $e(t('{idioma}: {estado}', ['idioma' => $langs['names'][$pageLocale], 'estado' => $other['status'] === 'published' ? t('publicada') : t('sin publicar')])) ?>"><?= $e(strtoupper($code)) ?></a>
                    <?php endif; ?>
                  <?php endforeach; ?>
                </td>
              <?php endif; ?>
              <td><?= $status((string) $row['status']) ?></td>
              <td class="muted small"><?= $e($row['author_email'] ?? '—') ?></td>
              <td class="mono nowrap"><?= $e(tdate((string) $row['updated_at'])) ?></td>
              <td class="actions">
                <?php if ($row['status'] === 'published'): ?><a href="<?= $e($url($row['public_path'])) ?>" target="_blank" rel="noopener"><?= $e(t('Ver ↗')) ?></a> · <?php endif; ?>
                <a href="<?= $e($url('/admin/pages/' . $row['id'] . '/edit')) ?>"><?= $e(t('Editar')) ?></a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
  <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="<?= $e(t('Paginación')) ?>">
      <?php if ($page > 1): ?><a href="<?= $e($url('/admin/pages') . $query(['page' => $page - 1])) ?>"><?= $e(t('← Anterior')) ?></a><?php endif; ?>
      <span class="muted"><?= $e(t('Página {n} de {total}', ['n' => $page, 'total' => $pages])) ?></span>
      <?php if ($page < $pages): ?><a href="<?= $e($url('/admin/pages') . $query(['page' => $page + 1])) ?>"><?= $e(t('Siguiente →')) ?></a><?php endif; ?>
    </nav>
  <?php endif; ?>
</section>
