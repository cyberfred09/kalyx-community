<?php
defined('KALYX_ENTRY') || exit;

/**
 * Ficha de una entrada o noticia (v5, V5-a).
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $nonce
 * @var string $kind
 * @var string $base
 * @var array<string, mixed> $post
 * @var array<string, mixed> $meta
 * @var list<string> $errors
 * @var array{thumb: string|null, alt: string}|null $cover
 * @var list<array{id: int, name: string}> $categories
 * @var list<string> $tagSuggestions
 * @var array{multi: bool, names: array<string, string>, codes: array<string, string>} $langs
 * @var array<string, array{id: int, title: string, slug: string, status: string}> $translations
 * @var bool $dirty
 * @var bool $scheduled
 * @var array{edit: bool, publish: bool, manage: bool} $can
 * @var string $timezone
 * @var int $maxPin
 * @var string|null $publicPath
 */
$id = (int) $post['id'];
$status = (string) $post['status'];
$trashed = $post['deleted_at'] !== null;
$published = $status === 'published';
$locked = $trashed || ($published && !$can['publish']) || !$can['edit'];
$ro = $locked ? ' disabled' : '';
// Fecha guardada en el futuro: «Publicar» la deja programada.
$futureDate = $meta['published_at'] !== '' && ($ts = strtotime((string) $meta['published_at'])) !== false && $ts > time();
[$statusText, $statusClass] = $scheduled ? [t('programada'), 'pill-info']
    : (['draft' => [t('borrador'), 'pill-muted'], 'review' => [t('en revisión'), 'pill-warn'], 'published' => [t('publicada'), 'pill-ok']][$status] ?? [$status, 'pill-info']);
$action = static fn (string $path, string $label, string $class = 'btn btn-sm', string $confirm = ''): string => '<form method="post" action="' . $e($url($base . '/' . $id . '/' . $path)) . '" class="inline"'
    . ($confirm !== '' ? ' data-confirm="' . $e($confirm) . '"' : '') . '>' . $csrfField . '<button class="' . $e($class) . '" type="submit">' . $e($label) . '</button></form>';
?>
<div class="page-head">
  <div>
    <span class="pill <?= $e($statusClass) ?>"><?= $e($statusText) ?></span>
    <?php if ($trashed): ?><span class="pill pill-fail"><?= $e(t('en la papelera')) ?></span><?php endif; ?>
    <?php if ($langs['multi']): ?><span class="pill" lang="<?= $e($langs['codes'][$post['locale']] ?? '') ?>"><?= $e($langs['names'][$post['locale']] ?? $post['locale']) ?></span><?php endif; ?>
    <span class="mono muted"><?= $e($post['slug']) ?></span>
  </div>
  <div class="links">
    <?php if ($can['edit'] && !$trashed): ?><a class="btn btn-sm" href="<?= $e($url($base . '/' . $id . '/editor')) ?>"><?= $e(t('Abrir editor visual')) ?></a><?php endif; ?>
    <?php if ($publicPath !== null): ?><a href="<?= $e($url($publicPath)) ?>" target="_blank" rel="noopener"><?= $e(t('Ver en el sitio ↗')) ?></a><?php endif; ?>
    <a href="<?= $e($url($base . '/' . $id . '/preview')) ?>" target="_blank" rel="noopener"><?= $e(t('Vista previa del borrador ↗')) ?></a>
    <a href="<?= $e($url($base . '/' . $id . '/revisions')) ?>"><?= $e(t('Historial')) ?></a>
  </div>
</div>

<?php if ($trashed): ?>
  <div class="alert alert-warn" role="status"><?= $e(t('Está en la papelera: no se ve en el sitio. Recupérala para volver a editarla.')) ?></div>
<?php elseif ($dirty && $published): ?>
  <div class="alert alert-warn" role="status"><?= $e(t('El borrador tiene cambios que todavía no están publicados.')) ?></div>
<?php endif; ?>
<?php if ($scheduled): ?>
  <div class="alert alert-info" role="status"><?= $e(t('Programada: se verá en el sitio a partir del {fecha}.', ['fecha' => tdate((string) $post['published_at'])])) ?></div>
<?php endif; ?>

<section class="panel panel-wide">
  <h2><?= $e(t('Datos')) ?></h2>
  <?php if ($errors !== []): ?>
    <div class="alert alert-fail" role="alert"><?php foreach ($errors as $error): ?><div><?= $e($error) ?></div><?php endforeach; ?></div>
  <?php endif; ?>
  <?php if ($published && !$can['publish']): ?>
    <p class="hint"><?= $e(t('Está publicada: solo quien puede publicar cambia sus datos.')) ?></p>
  <?php endif; ?>
  <form method="post" action="<?= $e($url($base . '/' . $id . '/meta')) ?>" data-busy="<?= $e(t('Guardando…')) ?>" id="post-form">
    <?= $csrfField ?>
    <fieldset class="bare"<?= $ro ?>>
      <div class="form-grid">
        <div class="field"><label for="pf-title"><?= $e(t('Título')) ?></label><input id="pf-title" name="title" required maxlength="255" value="<?= $e($meta['title']) ?>"></div>
        <div class="field"><label for="pf-slug"><?= $e(t('Dirección')) ?></label><input id="pf-slug" name="slug" required maxlength="120" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= $e($meta['slug']) ?>"></div>
      </div>
      <div class="field"><label for="pf-excerpt"><?= $e(t('Resumen')) ?> <span class="muted"><?= $e(t('(para los listados y las redes sociales, máx. 500)')) ?></span></label>
        <textarea id="pf-excerpt" name="excerpt" rows="3" maxlength="500"><?= $e($meta['excerpt']) ?></textarea></div>

      <div class="field" data-cover>
        <span class="label"><?= $e(t('Imagen de portada')) ?></span>
        <div class="catalog-media" data-cover-preview><?php if ($cover !== null && $cover['thumb'] !== null): ?><img src="<?= $e($url($cover['thumb'])) ?>" alt="<?= $e($cover['alt']) ?>" width="96" height="96"><?php endif; ?></div>
        <div data-cover-plain><label for="pf-cover"><?= $e(t('Número de la imagen en la biblioteca (vacío = sin portada)')) ?></label>
          <input id="pf-cover" name="cover_media_id" inputmode="numeric" pattern="[0-9]*" value="<?= $meta['cover_media_id'] > 0 ? (int) $meta['cover_media_id'] : '' ?>"></div>
        <p><button type="button" class="btn btn-ghost btn-sm" data-cover-open hidden><?= $e(t('Elegir de la biblioteca')) ?></button>
          <button type="button" class="btn btn-ghost btn-sm" data-cover-clear hidden><?= $e(t('Quitar la portada')) ?></button></p>
        <dialog class="catalog-picker" data-cover-dialog data-source="<?= $e($url('/admin/media/list')) ?>" aria-label="<?= $e(t('Biblioteca de medios')) ?>">
          <div class="catalog-picker-head"><strong><?= $e(t('Biblioteca de medios')) ?></strong> <button type="button" class="btn btn-ghost btn-sm" data-cover-close><?= $e(t('Cerrar')) ?></button></div>
          <ul class="catalog-picker-grid" data-cover-grid></ul>
          <p><button type="button" class="btn btn-ghost btn-sm" data-cover-more hidden><?= $e(t('Ver más')) ?></button></p>
        </dialog>
      </div>

      <fieldset class="fieldset">
        <legend><?= $e(t('Categorías y etiquetas')) ?></legend>
        <?php if ($categories === []): ?>
          <p class="hint"><?= $e(t('Aún no hay categorías en este idioma.')) ?><?php if ($can['manage']): ?> <a href="<?= $e($url($base . '/categories')) ?>"><?= $e(t('Crear categorías')) ?></a><?php endif; ?></p>
        <?php else: ?>
          <div class="checks">
            <?php foreach ($categories as $c): ?>
              <label class="check"><input type="checkbox" name="categories[]" value="<?= (int) $c['id'] ?>"<?= in_array($c['id'], $meta['categories'], true) ? ' checked' : '' ?>> <?= $e($c['name']) ?></label>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <div class="field"><label for="pf-tags"><?= $e(t('Etiquetas')) ?> <span class="muted"><?= $e(t('(separadas por comas)')) ?></span></label>
          <input id="pf-tags" name="tags" maxlength="1500" value="<?= $e($meta['tags']) ?>" list="pf-tag-list" autocomplete="off">
          <datalist id="pf-tag-list"><?php foreach ($tagSuggestions as $tag): ?><option value="<?= $e($tag) ?>"></option><?php endforeach; ?></datalist></div>
      </fieldset>

      <fieldset class="fieldset">
        <legend><?= $e(t('Publicación')) ?></legend>
        <?php if (!$can['publish']): ?>
          <p class="hint"><?= $e(t('La fecha, la posición fija y «destacada» las decide quien puede publicar.')) ?></p>
        <?php endif; ?>
        <fieldset class="bare"<?= $can['publish'] ? '' : ' disabled' ?>>
          <div class="form-grid">
            <div class="field"><label for="pf-date"><?= $e(t('Fecha de publicación')) ?></label>
              <input id="pf-date" type="datetime-local" name="published_at" value="<?= $e($meta['published_at']) ?>">
              <p class="hint"><?= $e(t('Vacía = al publicar. Una fecha futura la programa. Hora de {zona}.', ['zona' => $timezone])) ?></p></div>
            <div class="field"><label for="pf-pin"><?= $e(t('Posición fija en los listados')) ?></label>
              <input id="pf-pin" type="number" name="pin_position" min="1" max="<?= (int) $maxPin ?>" value="<?= $e($meta['pin_position']) ?>">
              <p class="hint"><?= $e(t('Vacía = orden cronológico. 1 = la primera.')) ?></p></div>
            <div class="field"><label for="pf-pin-until"><?= $e(t('Fija hasta')) ?> <span class="muted"><?= $e(t('(opcional)')) ?></span></label>
              <input id="pf-pin-until" type="datetime-local" name="pinned_until" value="<?= $e($meta['pinned_until']) ?>"></div>
          </div>
          <label class="check"><input type="checkbox" name="featured" value="1"<?= $meta['featured'] ? ' checked' : '' ?>> <?= $e(t('Destacada')) ?></label>
          <div class="field"><label for="pf-feat-until"><?= $e(t('Destacada hasta')) ?> <span class="muted"><?= $e(t('(opcional)')) ?></span></label>
            <input id="pf-feat-until" type="datetime-local" name="featured_until" value="<?= $e($meta['featured_until']) ?>"></div>
        </fieldset>
      </fieldset>

      <details class="fieldset">
        <summary><?= $e(t('SEO')) ?></summary>
        <div class="field"><label for="pf-seo-title"><?= $e(t('Título SEO')) ?> <span class="muted"><?= $e(t('(opcional, máx. 120)')) ?></span></label>
          <input id="pf-seo-title" name="seo_title" maxlength="120" value="<?= $e($meta['seo_title']) ?>"></div>
        <div class="field"><label for="pf-seo-desc"><?= $e(t('Descripción SEO')) ?> <span class="muted"><?= $e(t('(opcional, máx. 300; sin ella, el resumen)')) ?></span></label>
          <textarea id="pf-seo-desc" name="seo_description" rows="3" maxlength="300"><?= $e($meta['seo_description']) ?></textarea></div>
        <label class="check"><input type="checkbox" name="noindex" value="1"<?= $meta['noindex'] ? ' checked' : '' ?>> <?= $e(t('No indexar en buscadores (noindex)')) ?></label>
      </details>

      <?php if (!$locked): ?><button class="btn" type="submit"><?= $e(t('Guardar datos')) ?></button><?php endif; ?>
    </fieldset>
  </form>
</section>

<?php if (!$trashed): ?>
<section class="panel">
  <h2><?= $e(t('Estado')) ?></h2>
  <p class="hint"><?= $e($published ? t('Lo que ven los visitantes es la versión publicada; los cambios del editor van al borrador hasta que vuelvas a publicar.') : t('Mientras sea un borrador, no se ve en el sitio.')) ?></p>
  <div class="actions-row">
    <?php if ($can['publish']): ?>
      <?php if (!$published || $dirty): ?><?= $action('publish', $published ? t('Publicar los cambios') : ($futureDate ? t('Programar') : t('Publicar'))) ?><?php endif; ?>
      <?php if ($published): ?><?= $action('unpublish', t('Retirar del sitio'), 'btn btn-ghost btn-sm', t('Dejará de verse en el sitio y volverá a ser un borrador. ¿Seguro?')) ?><?php endif; ?>
    <?php endif; ?>
    <?php if ($can['edit'] && $status === 'draft' && !$can['publish']): ?><?= $action('review', t('Enviar a revisión')) ?><?php endif; ?>
    <?php if ($can['edit'] && $status === 'review'): ?><?= $action('withdraw', t('Volver a borrador'), 'btn btn-ghost btn-sm') ?><?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($langs['multi'] && !$trashed): ?>
<section class="panel">
  <h2><?= $e(t('Idiomas')) ?></h2>
  <ul class="plain">
    <?php foreach ($langs['codes'] as $loc => $code): $other = $translations[$loc] ?? null; ?>
      <li><strong><?= $e($langs['names'][$loc]) ?></strong>:
        <?php if ($other === null): ?>
          <span class="muted"><?= $e(t('sin traducir')) ?></span>
          <?php if ($can['edit']): ?>
            <form method="post" action="<?= $e($url($base . '/' . $id . '/translate')) ?>" class="inline"><?= $csrfField ?><input type="hidden" name="lang" value="<?= $e($code) ?>">
              <button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Traducir')) ?></button></form>
          <?php endif; ?>
        <?php elseif ($other['id'] === $id): ?>
          <span class="muted"><?= $e(t('esta')) ?></span>
        <?php else: ?>
          <a href="<?= $e($url($base . '/' . $other['id'] . '/edit')) ?>"><?= $e($other['title']) ?></a>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<section class="panel">
  <h2><?= $e(t('Papelera')) ?></h2>
  <?php if ($trashed): ?>
    <div class="actions-row">
      <?php if ($can['edit']): ?><?= $action('restore', t('Recuperar')) ?><?php endif; ?>
      <?php if ($can['publish']): ?><?= $action('destroy', t('Borrar del todo'), 'btn btn-danger btn-sm', t('Se borrará para siempre, con su historial. ¿Seguro?')) ?><?php endif; ?>
    </div>
  <?php elseif ($can['edit'] && (!$published || $can['publish'])): ?>
    <p class="hint"><?= $e(t('Deja de verse en el sitio. Se puede recuperar durante 30 días.')) ?></p>
    <?= $action('trash', t('Mover a la papelera'), 'btn btn-ghost btn-sm', t('¿Mover a la papelera?')) ?>
  <?php endif; ?>
</section>

<script type="module" src="<?= $e($url('/assets/js/post-admin.js')) ?>" nonce="<?= $e($nonce) ?>"></script>
