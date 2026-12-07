<?php
defined('KALYX_ENTRY') || exit;

use Kalyx\Domain\Post\PostKind;

/**
 * Listado de entradas o noticias (v5, V5-a).
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $kind
 * @var string $base
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $pages
 * @var array{q: string, status: string, lang: string, category: int, trash: string} $filters
 * @var list<array{id: int, name: string}> $categories
 * @var array{multi: bool, names: array<string, string>, codes: array<string, string>} $langs
 * @var array{edit: bool, publish: bool, manage: bool} $can
 * @var int $trashDays
 */
$query = static fn (array $extra): string => '?' . http_build_query(array_filter($extra + $filters, static fn ($v): bool => $v !== '' && $v !== 0));
$trash = $filters['trash'] === '1';
$statusPill = static function (array $row) use ($e): string {
    if ($row['scheduled']) {
        return '<span class="pill pill-info">' . $e(t('programada')) . '</span>';
    }
    [$text, $class] = ['draft' => [t('borrador'), 'pill-muted'], 'review' => [t('en revisión'), 'pill-warn'], 'published' => [t('publicada'), 'pill-ok']][$row['status']] ?? [$row['status'], 'pill-info'];
    return '<span class="pill ' . $e($class) . '">' . $e($text) . '</span>';
};
?>
<div class="toolbar">
  <form class="filters" method="get" action="<?= $e($url($base)) ?>" role="search">
    <?php if ($trash): ?><input type="hidden" name="trash" value="1"><?php endif; ?>
    <input type="search" name="q" value="<?= $e($filters['q']) ?>" placeholder="<?= $e(t('Buscar por título o dirección')) ?>" aria-label="<?= $e(t('Buscar')) ?>">
    <select name="status" aria-label="<?= $e(t('Estado')) ?>">
      <option value=""><?= $e(t('Todos los estados')) ?></option>
      <?php foreach (['draft' => t('Borradores'), 'review' => t('En revisión'), 'published' => t('Publicadas y programadas')] as $value => $label): ?>
        <option value="<?= $e($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= $e($label) ?></option>
      <?php endforeach; ?>
    </select>
    <?php if ($categories !== []): ?>
      <select name="category" aria-label="<?= $e(t('Categoría')) ?>">
        <option value=""><?= $e(t('Todas las categorías')) ?></option>
        <?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>"<?= $filters['category'] === $c['id'] ? ' selected' : '' ?>><?= $e($c['name']) ?></option><?php endforeach; ?>
      </select>
    <?php endif; ?>
    <?php if ($langs['multi']): ?>
      <select name="lang" aria-label="<?= $e(t('Idioma')) ?>">
        <option value=""><?= $e(t('Todos los idiomas')) ?></option>
        <?php foreach ($langs['codes'] as $loc => $code): ?>
          <option value="<?= $e($code) ?>" lang="<?= $e($code) ?>"<?= $filters['lang'] === $code ? ' selected' : '' ?>><?= $e($langs['names'][$loc]) ?></option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>
    <button class="btn btn-ghost" type="submit"><?= $e(t('Filtrar')) ?></button>
  </form>
  <div class="links">
    <?php if ($trash): ?>
      <a href="<?= $e($url($base)) ?>"><?= $e(t('← Volver al listado')) ?></a>
    <?php else: ?>
      <?php if ($can['manage']): ?><a href="<?= $e($url($base . '/order')) ?>"><?= $e(t('Orden y archivo')) ?></a> · <a href="<?= $e($url($base . '/categories')) ?>"><?= $e(t('Categorías y etiquetas')) ?></a> · <?php endif; ?>
      <a href="<?= $e($url($base . '?trash=1')) ?>"><?= $e(t('Papelera')) ?></a>
    <?php endif; ?>
  </div>
</div>

<?php if (!$trash && $can['edit']): ?>
<section class="panel">
  <h2><?= $e($kind === PostKind::NEWS ? t('Nueva noticia') : t('Nueva entrada')) ?></h2>
  <form method="post" action="<?= $e($url($base)) ?>" data-busy="<?= $e(t('Creando…')) ?>">
    <?= $csrfField ?>
    <div class="form-grid">
      <div class="field"><label for="pn-title"><?= $e(t('Título')) ?></label><input id="pn-title" name="title" required maxlength="255"></div>
      <?php if ($langs['multi']): ?>
        <div class="field"><label for="pn-locale"><?= $e(t('Idioma')) ?></label>
          <select id="pn-locale" name="locale"><?php foreach ($langs['names'] as $loc => $name): ?><option value="<?= $e($loc) ?>"><?= $e($name) ?></option><?php endforeach; ?></select></div>
      <?php endif; ?>
    </div>
    <p class="hint"><?= $e(t('Se crea como borrador; la dirección sale del título y se puede cambiar en la ficha.')) ?></p>
    <button class="btn" type="submit"><?= $e(t('Crear borrador')) ?></button>
  </form>
</section>
<?php endif; ?>

<section class="panel panel-wide">
  <h2><?= $e($trash ? t('Papelera') : t('{n, plural, one {1 publicación} other {{n} publicaciones}}', ['n' => $total])) ?></h2>
  <?php if ($trash): ?><p class="hint"><?= $e(t('Lo que está en la papelera no se ve en el sitio y se borra del todo a los {n} días.', ['n' => $trashDays])) ?></p><?php endif; ?>
  <?php if ($rows === []): ?>
    <p class="muted"><?= $e($trash ? t('La papelera está vacía.') : t('No hay nada que coincida.')) ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th><?= $e(t('Título')) ?></th><th><?= $e(t('Dirección')) ?></th><?php if ($langs['multi']): ?><th><?= $e(t('Idioma')) ?></th><?php endif; ?><th><?= $e(t('Estado')) ?></th><th><?= $e(t('Fecha de publicación')) ?></th><th><?= $e(t('Modificada')) ?></th><th><span class="sr-only"><?= $e(t('Acciones')) ?></span></th></tr></thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td>
                <a href="<?= $e($url($base . '/' . $row['id'] . '/edit')) ?>"><?= $e($row['title']) ?></a>
                <?php if ($row['pin_position'] !== null): ?><span class="pill pill-info" title="<?= $e(t('Fija en la posición {n} de los listados', ['n' => $row['pin_position']])) ?>">📌 <?= (int) $row['pin_position'] ?></span><?php endif; ?>
                <?php if ($row['featured']): ?><span class="pill pill-ok"><?= $e(t('destacada')) ?></span><?php endif; ?>
              </td>
              <td class="mono"><?= $e($row['slug']) ?></td>
              <?php if ($langs['multi']): ?><td><span class="pill" lang="<?= $e($langs['codes'][$row['locale']] ?? '') ?>"><?= $e(strtoupper($langs['codes'][$row['locale']] ?? $row['locale'])) ?></span></td><?php endif; ?>
              <td><?= $statusPill($row) ?></td>
              <td class="mono nowrap"><?= $e($row['published_at'] !== null ? tdate((string) $row['published_at']) : '—') ?></td>
              <td class="mono nowrap"><?= $e(tdate((string) $row['updated_at'])) ?></td>
              <td class="actions"><a href="<?= $e($url($base . '/' . $row['id'] . '/edit')) ?>"><?= $e($trash ? t('Ver') : t('Editar')) ?></a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
  <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="<?= $e(t('Paginación')) ?>">
      <?php if ($page > 1): ?><a href="<?= $e($url($base) . $query(['page' => $page - 1])) ?>"><?= $e(t('← Anterior')) ?></a><?php endif; ?>
      <span class="muted"><?= $e(t('Página {n} de {total}', ['n' => $page, 'total' => $pages])) ?></span>
      <?php if ($page < $pages): ?><a href="<?= $e($url($base) . $query(['page' => $page + 1])) ?>"><?= $e(t('Siguiente →')) ?></a><?php endif; ?>
    </nav>
  <?php endif; ?>
</section>
