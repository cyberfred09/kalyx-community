<?php
defined('KALYX_ENTRY') || exit;

use Kalyx\Domain\Post\PostKind;
use Kalyx\Domain\Post\PostSettings;

/**
 * Orden de las fijadas y ajustes del archivo de un módulo de publicaciones (v5, V5-b, B3–B4).
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $nonce
 * @var string $kind
 * @var string $base
 * @var string $locale
 * @var array{multi: bool, names: array<string, string>, codes: array<string, string>} $langs
 * @var array{pinned: list<array<string, mixed>>, recent: list<array<string, mixed>>} $list
 * @var array{archive_page: int, per_page: int, layout: string} $config
 * @var list<array{id: int, title: string, slug: string, published: bool}> $pages
 * @var int $maxPin
 */
$code = (string) ($langs['codes'][$locale] ?? '');
$langField = $locale === '' ? '' : '<input type="hidden" name="lang" value="' . $e($code) . '">';
$note = static function (array $row) use ($e): string {
    $out = '';
    if ($row['scheduled']) {
        $out .= ' <span class="pill pill-info">' . $e(t('programada')) . '</span>';
    }
    if ($row['featured']) {
        $out .= ' <span class="pill pill-ok">' . $e(t('destacada')) . '</span>';
    }
    if ($row['pinned_until'] !== null) {
        $out .= ' <span class="pill' . ($row['expired'] ? ' pill-muted' : '') . '">' . $e($row['expired'] ? t('ya no está fija') : t('fija hasta el {fecha}', ['fecha' => tdate((string) $row['pinned_until'], 'date')])) . '</span>';
    }
    return $out;
};
?>
<p><a href="<?= $e($url($base)) ?>"><?= $e(t('← Volver al listado')) ?></a></p>

<?php if ($langs['multi']): ?>
<div class="toolbar">
  <form class="filters" method="get" action="<?= $e($url($base . '/order')) ?>">
    <select name="lang" aria-label="<?= $e(t('Idioma')) ?>">
      <?php foreach ($langs['codes'] as $loc => $c): ?>
        <option value="<?= $loc === '' ? '' : $e($c) ?>"<?= $loc === $locale ? ' selected' : '' ?>><?= $e($langs['names'][$loc]) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-ghost" type="submit"><?= $e(t('Cambiar de idioma')) ?></button>
  </form>
</div>
<?php endif; ?>

<section class="panel panel-wide">
  <h2><?= $e(t('Orden en los listados')) ?></h2>
  <p class="hint"><?= $e(t('Las publicaciones salen de la más reciente a la más antigua. Las fijadas ocupan su posición (1 = la primera) y el resto sigue alrededor. Arrastra las fijadas para cambiar su orden, o escribe la posición; vacía = soltarla.')) ?></p>
  <form method="post" action="<?= $e($url($base . '/order')) ?>" data-busy="<?= $e(t('Guardando…')) ?>">
    <?= $csrfField ?><?= $langField ?>
    <h3><?= $e(t('Fijadas')) ?></h3>
    <?php if ($list['pinned'] === []): ?>
      <p class="muted"><?= $e(t('Ninguna fijada: el orden es cronológico.')) ?></p>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead><tr><th><?= $e(t('Posición')) ?></th><th><?= $e(t('Título')) ?></th><th><?= $e(t('Fecha de publicación')) ?></th></tr></thead>
          <tbody data-k-order>
            <?php foreach ($list['pinned'] as $row): ?>
              <tr draggable="true" data-k-order-row>
                <td class="nowrap"><span class="drag-handle" aria-hidden="true" hidden>⠿</span>
                  <input type="number" name="pins[<?= (int) $row['id'] ?>]" min="1" max="<?= (int) $maxPin ?>" value="<?= (int) $row['pin_position'] ?>" class="input-narrow" aria-label="<?= $e(t('Posición de «{titulo}»', ['titulo' => $row['title']])) ?>"></td>
                <td><a href="<?= $e($url($base . '/' . $row['id'] . '/edit')) ?>"><?= $e($row['title']) ?></a><?= $note($row) ?></td>
                <td class="mono nowrap"><?= $e(tdate((string) $row['published_at'])) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
    <h3><?= $e(t('Últimas publicadas sin fijar')) ?></h3>
    <?php if ($list['recent'] === []): ?>
      <p class="muted"><?= $e(t('No hay más publicadas.')) ?></p>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead><tr><th><?= $e(t('Fijar en')) ?></th><th><?= $e(t('Título')) ?></th><th><?= $e(t('Fecha de publicación')) ?></th></tr></thead>
          <tbody>
            <?php foreach ($list['recent'] as $row): ?>
              <tr>
                <td><input type="number" name="pins[<?= (int) $row['id'] ?>]" min="1" max="<?= (int) $maxPin ?>" value="" class="input-narrow" aria-label="<?= $e(t('Fijar «{titulo}» en la posición', ['titulo' => $row['title']])) ?>"></td>
                <td><a href="<?= $e($url($base . '/' . $row['id'] . '/edit')) ?>"><?= $e($row['title']) ?></a><?= $note($row) ?></td>
                <td class="mono nowrap"><?= $e(tdate((string) $row['published_at'])) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
    <?php if ($list['pinned'] !== [] || $list['recent'] !== []): ?><button class="btn" type="submit"><?= $e(t('Guardar el orden')) ?></button><?php endif; ?>
  </form>
</section>

<section class="panel">
  <h2><?= $e(t('Archivo')) ?></h2>
  <p class="hint"><?= $e($kind === PostKind::NEWS ? t('La página pública con todas las noticias, por ejemplo /noticias.') : t('La página pública con todas las entradas, por ejemplo /blog.')) ?></p>
  <form method="post" action="<?= $e($url($base . '/settings')) ?>" data-busy="<?= $e(t('Guardando…')) ?>">
    <?= $csrfField ?>
    <div class="field"><label for="ps-page"><?= $e(t('Primera página del archivo')) ?></label>
      <select id="ps-page" name="archive_page">
        <option value="0"><?= $e(t('Automática (el listado)')) ?></option>
        <?php foreach ($pages as $p): ?>
          <option value="<?= (int) $p['id'] ?>"<?= $config['archive_page'] === $p['id'] ? ' selected' : '' ?>><?= $e($p['title'] . ' — /' . $p['slug'] . ($p['published'] ? '' : ' ' . t('(borrador)'))) ?></option>
        <?php endforeach; ?>
      </select>
      <p class="hint"><?= $e(t('Una página del sitio diseñada con el editor (con el widget «Entradas y noticias») sustituye a la primera página del listado; en los otros idiomas, su traducción publicada.')) ?></p></div>
    <div class="form-grid">
      <div class="field"><label for="ps-per"><?= $e(t('Por página')) ?></label>
        <select id="ps-per" name="per_page"><?php foreach (PostSettings::PER_PAGE as $n): ?><option value="<?= $n ?>"<?= $config['per_page'] === $n ? ' selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="ps-layout"><?= $e(t('Diseño del listado')) ?></label>
        <select id="ps-layout" name="layout">
          <option value="grid"<?= $config['layout'] === 'grid' ? ' selected' : '' ?>><?= $e(t('Rejilla de tarjetas')) ?></option>
          <option value="list"<?= $config['layout'] === 'list' ? ' selected' : '' ?>><?= $e(t('Lista')) ?></option>
        </select></div>
    </div>
    <button class="btn" type="submit"><?= $e(t('Guardar ajustes')) ?></button>
  </form>
</section>

<script type="module" src="<?= $e($url('/assets/js/post-order.js')) ?>" nonce="<?= $e($nonce) ?>"></script>
