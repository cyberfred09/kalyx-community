<?php
defined('KALYX_ENTRY') || exit;

/**
 * Categorías y etiquetas de un módulo de publicaciones (v5, V5-a). Son de cada idioma.
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $base
 * @var string $locale
 * @var array{multi: bool, names: array<string, string>, codes: array<string, string>} $langs
 * @var list<array{id: int, name: string, slug: string, description: string, position: int, posts: int}> $categories
 * @var list<array{name: string, slug: string, posts: int}> $tags
 */
$code = (string) ($langs['codes'][$locale] ?? '');
$langField = $locale === '' ? '' : '<input type="hidden" name="lang" value="' . $e($code) . '">';
?>
<p><a href="<?= $e($url($base)) ?>"><?= $e(t('← Volver al listado')) ?></a></p>

<?php if ($langs['multi']): ?>
<div class="toolbar">
  <form class="filters" method="get" action="<?= $e($url($base . '/categories')) ?>">
    <select name="lang" aria-label="<?= $e(t('Idioma')) ?>">
      <?php foreach ($langs['codes'] as $loc => $c): ?>
        <option value="<?= $loc === '' ? '' : $e($c) ?>"<?= $loc === $locale ? ' selected' : '' ?>><?= $e($langs['names'][$loc]) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-ghost" type="submit"><?= $e(t('Cambiar de idioma')) ?></button>
  </form>
</div>
<?php endif; ?>

<section class="panel">
  <h2><?= $e(t('Nueva categoría')) ?></h2>
  <form method="post" action="<?= $e($url($base . '/categories')) ?>" data-busy="<?= $e(t('Guardando…')) ?>">
    <?= $csrfField ?><?= $langField ?>
    <div class="form-grid">
      <div class="field"><label for="pc-name"><?= $e(t('Nombre')) ?></label><input id="pc-name" name="name" required maxlength="100"></div>
      <div class="field"><label for="pc-slug"><?= $e(t('Dirección')) ?> <span class="muted"><?= $e(t('(opcional)')) ?></span></label><input id="pc-slug" name="slug" maxlength="120" pattern="[a-z0-9]+(-[a-z0-9]+)*"></div>
    </div>
    <div class="field"><label for="pc-desc"><?= $e(t('Descripción')) ?> <span class="muted"><?= $e(t('(opcional, máx. 300)')) ?></span></label><input id="pc-desc" name="description" maxlength="300"></div>
    <button class="btn" type="submit"><?= $e(t('Crear categoría')) ?></button>
  </form>
</section>

<section class="panel panel-wide">
  <h2><?= $e(t('{n, plural, one {1 categoría} other {{n} categorías}}', ['n' => count($categories)])) ?></h2>
  <?php if ($categories === []): ?>
    <p class="muted"><?= $e(t('Aún no hay categorías en este idioma.')) ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th><?= $e(t('Nombre')) ?></th><th><?= $e(t('Dirección')) ?></th><th><?= $e(t('Descripción')) ?></th><th><?= $e(t('Orden')) ?></th><th><?= $e(t('Publicaciones')) ?></th><th><span class="sr-only"><?= $e(t('Acciones')) ?></span></th></tr></thead>
        <tbody>
          <?php foreach ($categories as $c): $fid = 'cat-' . (int) $c['id']; ?>
            <tr>
              <td><input form="<?= $e($fid) ?>" name="name" required maxlength="100" value="<?= $e($c['name']) ?>" aria-label="<?= $e(t('Nombre')) ?>"></td>
              <td><input form="<?= $e($fid) ?>" name="slug" required maxlength="120" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= $e($c['slug']) ?>" aria-label="<?= $e(t('Dirección')) ?>"></td>
              <td><input form="<?= $e($fid) ?>" name="description" maxlength="300" value="<?= $e($c['description']) ?>" aria-label="<?= $e(t('Descripción')) ?>"></td>
              <td><input form="<?= $e($fid) ?>" name="position" type="number" min="0" max="9999" value="<?= (int) $c['position'] ?>" aria-label="<?= $e(t('Orden')) ?>"></td>
              <td class="mono"><?= (int) $c['posts'] ?></td>
              <td class="actions">
                <form id="<?= $e($fid) ?>" method="post" action="<?= $e($url($base . '/categories/' . (int) $c['id'])) ?>" class="inline"><?= $csrfField ?><?= $langField ?>
                  <button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Guardar')) ?></button></form>
                <form method="post" action="<?= $e($url($base . '/categories/' . (int) $c['id'] . '/delete')) ?>" class="inline" data-confirm="<?= $e(t('¿Borrar la categoría «{nombre}»? Las publicaciones no se borran.', ['nombre' => $c['name']])) ?>"><?= $csrfField ?>
                  <button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Borrar')) ?></button></form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<section class="panel">
  <h2><?= $e(t('Etiquetas')) ?></h2>
  <p class="hint"><?= $e(t('Se escriben en la ficha de cada publicación y se crean solas; las que se quedan sin uso se borran.')) ?></p>
  <?php if ($tags === []): ?>
    <p class="muted"><?= $e(t('Aún no hay etiquetas en este idioma.')) ?></p>
  <?php else: ?>
    <p><?php foreach ($tags as $tag): ?><span class="pill"><?= $e($tag['name']) ?> · <?= (int) $tag['posts'] ?></span> <?php endforeach; ?></p>
  <?php endif; ?>
</section>
