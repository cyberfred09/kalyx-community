<?php
defined('KALYX_ENTRY') || exit;
/**
 * Formularios: listado, categorías y nuevo formulario.
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var list<array<string, mixed>> $forms
 * @var list<array{id: int, name: string, color: string, forms: int}> $categories
 * @var int|null $category
 * @var array<string, array{0: string, 1: string, 2: list<array<string, mixed>>}> $templates
 * @var bool $canManage
 */
// Punto de color con un atributo SVG (la CSP no admite style="").
$dot = static fn (string $color): string => '<svg class="dot" viewBox="0 0 10 10" aria-hidden="true"><circle cx="5" cy="5" r="5" fill="' . htmlspecialchars($color, ENT_QUOTES) . '"/></svg>';
$statuses = ['draft' => ['borrador', 'pill-warn'], 'published' => ['publicado', 'pill-ok'], 'closed' => ['cerrado', '']];
?>
<p class="muted"><?= $e(t('Formularios para contacto, encuestas, sugerencias, inscripciones… Se diseñan aquí y se colocan en cualquier página con el widget «Formulario» del editor visual.')) ?></p>

<section class="panel">
  <div class="toolbar">
    <nav class="filters" aria-label="<?= $e(t('Categorías')) ?>">
      <a class="btn btn-sm<?= $category === null ? '' : ' btn-ghost' ?>" href="<?= $e($url('/admin/forms')) ?>"><?= $e(t('Todas')) ?></a>
      <?php foreach ($categories as $c): ?>
        <a class="btn btn-sm<?= $category === $c['id'] ? '' : ' btn-ghost' ?>" href="<?= $e($url('/admin/forms?category=' . $c['id'])) ?>">
          <?= $dot($c['color']) ?><?= $e($c['name']) ?> <span class="muted">(<?= $e($c['forms']) ?>)</span></a>
      <?php endforeach; ?>
    </nav>
  </div>
  <?php if ($forms === []): ?>
    <p class="muted"><?= $e($category !== null ? t('Todavía no hay formularios en esta categoría.') : t('Todavía no hay formularios.')) ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th><?= $e(t('Nombre')) ?></th><th><?= $e(t('Categoría')) ?></th><th><?= $e(t('Estado')) ?></th><th><?= $e(t('Respuestas')) ?></th><th><?= $e(t('Última')) ?></th><th><span class="sr-only"><?= $e(t('Acciones')) ?></span></th></tr></thead>
        <tbody>
          <?php foreach ($forms as $f): [$label, $pill] = $statuses[$f['status']]; ?>
            <tr>
              <td><?php if ($canManage): ?><a href="<?= $e($url('/admin/forms/' . $f['id'] . '/edit')) ?>"><?= $e($f['name']) ?></a><?php else: ?><?= $e($f['name']) ?><?php endif; ?></td>
              <td><?= $f['category_name'] !== null ? $dot((string) $f['category_color']) . $e($f['category_name']) : '<span class="muted">—</span>' ?></td>
              <td><span class="pill <?= $e($pill) ?>"><?= $e($label) ?></span></td>
              <td><a href="<?= $e($url('/admin/forms/' . $f['id'] . '/responses')) ?>"><?= $e($f['submissions']) ?></a>
                <?php if ($f['unread'] > 0): ?><span class="pill pill-ok"><?= $e(t('{n, plural, one {1 nueva} other {{n} nuevas}}', ['n' => $f['unread']])) ?></span><?php endif; ?></td>
              <td class="mono nowrap"><?= $f['last_submission'] ? $e(tdate((string) $f['last_submission'])) : '—' ?></td>
              <td class="actions">
                <a class="btn btn-sm btn-ghost" href="<?= $e($url('/admin/forms/' . $f['id'] . '/responses')) ?>"><?= $e(t('Respuestas')) ?></a>
                <a class="btn btn-sm btn-ghost" href="<?= $e($url('/admin/forms/' . $f['id'] . '/summary')) ?>"><?= $e(t('Resumen')) ?></a>
                <?php if ($canManage): ?>
                  <form class="inline" method="post" action="<?= $e($url('/admin/forms/' . $f['id'] . '/duplicate')) ?>"><?= $csrfField ?><button class="btn btn-sm btn-ghost" type="submit"><?= $e(t('Duplicar')) ?></button></form>
                  <form class="inline" method="post" action="<?= $e($url('/admin/forms/' . $f['id'] . '/delete')) ?>"
                        data-confirm="<?= $e($f['submissions'] > 0 ? t('¿Eliminar «{nombre}» y sus {n} respuestas? No se puede deshacer.', ['nombre' => $f['name'], 'n' => $f['submissions']]) : t('¿Eliminar «{nombre}»? No se puede deshacer.', ['nombre' => $f['name']])) ?>"><?= $csrfField ?><button class="btn btn-sm btn-ghost" type="submit"><?= $e(t('Eliminar')) ?></button></form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<?php if ($canManage): ?>
<div class="grid-2">
  <section class="panel">
    <h2><?= $e(t('Nuevo formulario')) ?></h2>
    <form method="post" action="<?= $e($url('/admin/forms')) ?>" data-busy="<?= $e(t('Creando…')) ?>">
      <?= $csrfField ?>
      <div class="field"><label for="f-name"><?= $e(t('Nombre')) ?></label><input id="f-name" name="name" required maxlength="120" placeholder="<?= $e(t('Encuesta de satisfacción 2027')) ?>"></div>
      <div class="field"><label for="f-cat"><?= $e(t('Categoría')) ?></label>
        <select id="f-cat" name="category_id"><option value=""><?= $e(t('Sin categoría')) ?></option>
          <?php foreach ($categories as $c): ?><option value="<?= $e($c['id']) ?>"<?= $category === $c['id'] ? ' selected' : '' ?>><?= $e($c['name']) ?></option><?php endforeach; ?></select></div>
      <fieldset class="fieldset"><legend><?= $e(t('Empezar con')) ?></legend>
        <?php foreach ($templates as $key => [$name, $description]): ?>
          <label class="radio-card"><input type="radio" name="template" value="<?= $e($key) ?>"<?= $key === 'blank' ? ' checked' : '' ?>> <strong><?= $e($name) ?></strong> <span class="muted small"><?= $e($description) ?></span></label>
        <?php endforeach; ?>
      </fieldset>
      <button class="btn" type="submit"><?= $e(t('Crear y diseñar')) ?></button>
    </form>
  </section>

  <section class="panel">
    <h2><?= $e(t('Categorías')) ?></h2>
    <p class="muted small"><?= $e(t('Agrupan los formularios para estudiar sus datos. Al borrar una, sus formularios quedan sin categoría.')) ?></p>
    <form class="cat-row" method="post" action="<?= $e($url('/admin/forms/categories')) ?>">
      <?= $csrfField ?>
      <input type="color" name="color" value="#38bdf8" aria-label="<?= $e(t('Color de la nueva categoría')) ?>">
      <input name="name" maxlength="80" required placeholder="<?= $e(t('Nombre de la categoría')) ?>" aria-label="<?= $e(t('Nombre de la nueva categoría')) ?>">
      <button class="btn btn-sm" type="submit"><?= $e(t('Guardar')) ?></button>
    </form>
    <?php if ($categories === []): ?>
      <p class="muted small"><?= $e(t('Todavía no hay categorías.')) ?></p>
    <?php else: ?>
      <table class="cat-list">
        <thead><tr><th><?= $e(t('Color')) ?></th><th><?= $e(t('Categoría')) ?></th><th><?= $e(t('Formularios')) ?></th><th><span class="sr-only"><?= $e(t('Acciones')) ?></span></th></tr></thead>
        <tbody>
          <?php foreach ($categories as $c): ?>
            <tr>
              <td><?= $dot($c['color']) ?></td>
              <td><?= $e($c['name']) ?></td>
              <td><?= $e($c['forms']) ?></td>
              <td class="actions">
                <details class="cat-edit">
                  <summary class="btn btn-sm btn-ghost"><?= $e(t('Modificar')) ?></summary>
                  <form class="cat-row" method="post" action="<?= $e($url('/admin/forms/categories/' . $c['id'])) ?>">
                    <?= $csrfField ?>
                    <input type="color" name="color" value="<?= $e($c['color']) ?>" aria-label="<?= $e(t('Color de {nombre}', ['nombre' => $c['name']])) ?>">
                    <input name="name" value="<?= $e($c['name']) ?>" maxlength="80" required aria-label="<?= $e(t('Nombre de {nombre}', ['nombre' => $c['name']])) ?>">
                    <button class="btn btn-sm" type="submit"><?= $e(t('Guardar')) ?></button>
                  </form>
                </details>
                <form class="inline" method="post" action="<?= $e($url('/admin/forms/categories/' . $c['id'] . '/delete')) ?>"
                      data-confirm="<?= $e($c['forms'] > 0 ? t('¿Borrar la categoría «{nombre}»? {n, plural, one {Su formulario quedará} other {Sus {n} formularios quedarán}} sin categoría.', ['nombre' => $c['name'], 'n' => $c['forms']]) : t('¿Borrar la categoría «{nombre}»?', ['nombre' => $c['name']])) ?>">
                  <?= $csrfField ?><button class="btn btn-sm btn-ghost" type="submit"><?= $e(t('Borrar')) ?></button></form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>
</div>
<?php endif; ?>
