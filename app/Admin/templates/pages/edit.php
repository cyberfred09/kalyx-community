<?php
defined('KALYX_ENTRY') || exit;

use Kalyx\Domain\Layout\Style;

/**
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array<string, mixed> $pageRow
 * @var array{revision_id: int, structure: array<string, mixed>} $draft
 * @var array{title: string, slug: string, seo_title: string, seo_description: string, noindex: bool} $meta
 * @var array<string, list<string>> $errors
 * @var list<array<string, mixed>> $parts
 * @var bool $isHome
 * @var string $publicPath URL pública relativa (/slug, /en/slug, / o /en)
 * @var array{multi: bool, names: array<string, string>, codes: array<string, string>} $langs
 * @var array<string, array{id: int, title: string, slug: string, locale: string, status: string, published: bool}> $translations
 * @var bool $dirty el borrador tiene cambios sin publicar
 * @var array{edit: bool, publish: bool, delete: bool, settings: bool, json: bool, create: bool} $can
 */
$id = $pageRow['id'];
$status = (string) $pageRow['status'];
$structure = $draft['structure'];
$regions = $structure['regions'];
$settings = $structure['settings'];
$ro = $can['edit'] ? '' : ' disabled';
$partsBy = static fn (string $region): array => array_values(array_filter($parts, static fn (array $p): bool => $p['region'] === $region));
$regionMode = static function (array $r): string {
    if (($r['enabled'] ?? true) === false) {
        return 'hidden';
    }
    if (isset($r['part'])) {
        return $r['part'] === 'default' ? 'default' : 'part:' . $r['part'];
    }
    return 'custom';
};
$publicUrl = $publicPath;
?>
<p><a href="<?= $e($url('/admin/pages')) ?>"><?= $e(t('← Volver a páginas')) ?></a></p>

<div class="page-head">
  <div>
    <?php require __DIR__ . '/_status.php'; ?>
    <?php if ($isHome): ?><span class="pill pill-info"><?= $e(t('página de inicio')) ?></span><?php endif; ?>
    <?php if ($langs['multi']): ?><span class="pill" lang="<?= $e($langs['codes'][$pageRow['locale']] ?? '') ?>"><?= $e($langs['names'][$pageRow['locale']] ?? $pageRow['locale']) ?></span><?php endif; ?>
    <span class="mono muted"><?= $e($publicUrl) ?></span>
  </div>
  <div class="links">
    <?php if ($status === 'published'): ?><a href="<?= $e($url($publicUrl)) ?>" target="_blank" rel="noopener"><?= $e(t('Ver publicada ↗')) ?></a><?php endif; ?>
    <?php if ($can['edit']): ?><a class="btn btn-sm" href="<?= $e($url("/admin/pages/{$id}/editor")) ?>"><?= $e(t('Abrir editor visual')) ?></a><?php endif; ?>
    <a href="<?= $e($url("/admin/pages/{$id}/preview")) ?>" target="_blank" rel="noopener"><?= $e(t('Vista previa del borrador ↗')) ?></a>
    <a href="<?= $e($url("/admin/pages/{$id}/revisions")) ?>"><?= $e(t('Historial')) ?></a>
    <?php if ($can['json']): ?><a href="<?= $e($url("/admin/pages/{$id}/json")) ?>"><?= $e(t('Editor JSON')) ?></a><?php endif; ?>
  </div>
</div>

<?php if ($autoPending ?? false): ?>
  <div class="alert alert-warn" role="status"><?= $e(t('Este borrador es una traducción automática: revisa los textos en el editor antes de publicarlo.')) ?></div>
<?php endif; ?>
<?php if ($dirty): ?>
  <div class="alert alert-warn" role="status"><?= $e(t('El borrador tiene cambios que todavía no están publicados.')) ?></div>
<?php endif; ?>

<div class="cols">
  <div>
    <section class="panel">
      <h2><?= $e(t('Datos y SEO')) ?></h2>
      <?php if (($errors['meta'] ?? []) !== []): ?>
        <div class="alert alert-fail" role="alert"><?php foreach ($errors['meta'] as $error): ?><div><?= $e($error) ?></div><?php endforeach; ?></div>
      <?php endif; ?>
      <?php if ($status === 'published' && !$can['publish']): ?>
        <p class="hint"><?= $e(t('La página está publicada: solo quien puede publicar cambia su título, dirección o SEO.')) ?></p>
      <?php endif; ?>
      <form method="post" action="<?= $e($url("/admin/pages/{$id}/meta")) ?>" data-busy="<?= $e(t('Guardando…')) ?>">
        <?= $csrfField ?>
        <fieldset class="bare"<?= $ro ?>>
          <div class="field">
            <label for="title"><?= $e(t('Título')) ?></label>
            <input id="title" name="title" required maxlength="255" value="<?= $e($meta['title']) ?>">
          </div>
          <div class="field">
            <label for="slug"><?= $e(t('Dirección')) ?></label>
            <div class="prefix"><span class="mono">/</span><input id="slug" name="slug" required maxlength="120" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= $e($meta['slug']) ?>"></div>
          </div>
          <div class="field">
            <label for="seo_title"><?= $e(t('Título SEO')) ?> <span class="muted"><?= $e(t('(opcional, máx. 120)')) ?></span></label>
            <input id="seo_title" name="seo_title" maxlength="120" value="<?= $e($meta['seo_title']) ?>">
          </div>
          <div class="field">
            <label for="seo_description"><?= $e(t('Descripción SEO')) ?> <span class="muted"><?= $e(t('(opcional, máx. 300)')) ?></span></label>
            <textarea id="seo_description" name="seo_description" rows="3" maxlength="300"><?= $e($meta['seo_description']) ?></textarea>
          </div>
          <label class="check"><input type="checkbox" name="noindex" value="1"<?= $meta['noindex'] ? ' checked' : '' ?>> <?= $e(t('No indexar en buscadores (noindex)')) ?></label>
          <?php if ($can['edit']): ?><button class="btn" type="submit"><?= $e(t('Guardar datos')) ?></button><?php endif; ?>
        </fieldset>
      </form>
    </section>

    <section class="panel stack">
      <h2><?= $e(t('Regiones del borrador')) ?></h2>
      <?php if (($errors['regions'] ?? []) !== []): ?>
        <div class="alert alert-fail" role="alert"><?php foreach ($errors['regions'] as $error): ?><div><?= $e($error) ?></div><?php endforeach; ?></div>
      <?php endif; ?>
      <form method="post" action="<?= $e($url("/admin/pages/{$id}/regions")) ?>" data-busy="<?= $e(t('Guardando…')) ?>">
        <?= $csrfField ?>
        <input type="hidden" name="base_revision" value="<?= $e($draft['revision_id']) ?>">
        <fieldset class="bare"<?= $ro ?>>
          <div class="form-grid">
            <?php foreach (['header' => t('Cabecera'), 'footer' => t('Pie')] as $region => $label): ?>
              <?php $mode = $regionMode($regions[$region]); ?>
              <div class="field">
                <label for="<?= $e($region) ?>_mode"><?= $e($label) ?></label>
                <select id="<?= $e($region) ?>_mode" name="<?= $e($region) ?>_mode">
                  <option value="default"<?= $mode === 'default' ? ' selected' : '' ?>><?= $e(t('La del sitio (por defecto)')) ?></option>
                  <?php foreach ($partsBy($region) as $part): ?>
                    <option value="part:<?= $e($part['id']) ?>"<?= $mode === 'part:' . $part['id'] ? ' selected' : '' ?>><?= $e($part['name']) ?></option>
                  <?php endforeach; ?>
                  <?php if ($mode === 'custom'): ?><option value="custom" selected><?= $e(t('Propia de esta página (editor JSON)')) ?></option><?php endif; ?>
                  <option value="hidden"<?= $mode === 'hidden' ? ' selected' : '' ?>><?= $e(t('Sin {region}', ['region' => mb_strtolower($label)])) ?></option>
                </select>
              </div>
            <?php endforeach; ?>
            <div class="field">
              <label for="max_width_value"><?= $e(t('Ancho máximo de la página')) ?></label>
              <div class="unit-input">
                <input id="max_width_value" name="max_width_value" inputmode="decimal" value="<?= $e($settings['max_width']['value'] ?? 1200) ?>">
                <select name="max_width_unit" aria-label="<?= $e(t('Unidad del ancho máximo')) ?>">
                  <?php foreach (array_keys(Style::LENGTHS['page']) as $unit): ?>
                    <option<?= ($settings['max_width']['unit'] ?? 'px') === $unit ? ' selected' : '' ?>><?= $e($unit) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
            <div class="field">
              <label for="stack_below"><?= $e(t('Apilar en una columna por debajo de')) ?></label>
              <select id="stack_below" name="stack_below">
                <option value="md"<?= $settings['stack_below'] === 'md' ? ' selected' : '' ?>><?= $e(t('1024 px (tablet)')) ?></option>
                <option value="sm"<?= $settings['stack_below'] === 'sm' ? ' selected' : '' ?>><?= $e(t('640 px (móvil)')) ?></option>
              </select>
            </div>
          </div>

          <h3 class="subhead"><?= $e(t('Sidebars')) ?> <span class="muted"><?= $e(t('(máx. 2 por lado; la suma de anchos ≤ 60 % y ≤ 720 px)')) ?></span></h3>
          <?php if ($regions['sidebars'] === []): ?>
            <p class="muted small"><?= $e(t('Esta página no tiene sidebars: el contenido ocupa todo el ancho.')) ?></p>
          <?php else: ?>
            <div class="table-wrap">
              <table class="sidebars">
                <thead><tr><th><?= $e(t('Orden')) ?></th><th><?= $e(t('Lado')) ?></th><th><?= $e(t('Ancho')) ?></th><th><?= $e(t('Contenido')) ?></th><th><?= $e(t('En móvil')) ?></th><th><?= $e(t('Fijo')) ?></th><th><?= $e(t('Quitar')) ?></th></tr></thead>
                <tbody>
                  <?php foreach ($regions['sidebars'] as $i => $sb): ?>
                    <?php $p = "sidebars[{$i}]"; ?>
                    <tr>
                      <td><input type="hidden" name="<?= $e($p) ?>[id]" value="<?= $e($sb['id']) ?>">
                          <input class="num" name="<?= $e($p) ?>[order]" value="<?= $e($i + 1) ?>" inputmode="numeric" aria-label="<?= $e(t('Orden')) ?>"></td>
                      <td><select name="<?= $e($p) ?>[side]" aria-label="<?= $e(t('Lado')) ?>">
                            <option value="left"<?= $sb['side'] === 'left' ? ' selected' : '' ?>><?= $e(t('Izquierda')) ?></option>
                            <option value="right"<?= $sb['side'] === 'right' ? ' selected' : '' ?>><?= $e(t('Derecha')) ?></option>
                          </select></td>
                      <td><div class="unit-input">
                            <input class="num" name="<?= $e($p) ?>[width_value]" value="<?= $e($sb['width']['value']) ?>" inputmode="decimal" aria-label="<?= $e(t('Ancho')) ?>">
                            <select name="<?= $e($p) ?>[width_unit]" aria-label="<?= $e(t('Unidad')) ?>">
                              <?php foreach (array_keys(Style::LENGTHS['sidebar']) as $unit): ?>
                                <option<?= $sb['width']['unit'] === $unit ? ' selected' : '' ?>><?= $e($unit) ?></option>
                              <?php endforeach; ?>
                            </select>
                          </div></td>
                      <td><select name="<?= $e($p) ?>[source]" aria-label="<?= $e(t('Contenido')) ?>">
                            <option value="own"<?= isset($sb['part']) ? '' : ' selected' ?>><?= $e(t('Propio ({n} spaces)', ['n' => count($sb['spaces'] ?? [])])) ?></option>
                            <?php foreach ($partsBy('sidebar') as $part): ?>
                              <option value="<?= $e($part['id']) ?>"<?= ($sb['part'] ?? null) === (int) $part['id'] ? ' selected' : '' ?>><?= $e(t('Parte: {nombre}', ['nombre' => $part['name']])) ?></option>
                            <?php endforeach; ?>
                          </select></td>
                      <td><select name="<?= $e($p) ?>[mobile]" aria-label="<?= $e(t('En móvil')) ?>">
                            <?php foreach (['before' => t('Encima'), 'after' => t('Debajo'), 'hidden' => t('Oculto')] as $value => $label): ?>
                              <option value="<?= $e($value) ?>"<?= $sb['mobile'] === $value ? ' selected' : '' ?>><?= $e($label) ?></option>
                            <?php endforeach; ?>
                          </select></td>
                      <td><input type="checkbox" name="<?= $e($p) ?>[sticky]" value="1"<?= $sb['sticky'] ? ' checked' : '' ?> aria-label="<?= $e(t('Fijo al hacer scroll')) ?>"></td>
                      <td><input type="checkbox" name="<?= $e($p) ?>[remove]" value="1" aria-label="<?= $e(t('Quitar sidebar')) ?>"></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
          <?php if ($can['edit']): ?>
            <div class="button-row">
              <button class="btn" type="submit"><?= $e(t('Guardar regiones')) ?></button>
              <button class="btn btn-ghost" type="submit" name="add_sidebar" value="left"><?= $e(t('+ Sidebar izquierdo')) ?></button>
              <button class="btn btn-ghost" type="submit" name="add_sidebar" value="right"><?= $e(t('+ Sidebar derecho')) ?></button>
            </div>
            <p class="hint"><?= $e($can['json'] ? t('Los cambios se guardan en el borrador; la web no cambia hasta publicar. El contenido de las regiones se edita con el editor visual o con el editor JSON.') : t('Los cambios se guardan en el borrador; la web no cambia hasta publicar. El contenido de las regiones se edita con el editor visual.')) ?></p>
          <?php endif; ?>
        </fieldset>
      </form>
    </section>
  </div>

  <aside>
    <section class="panel">
      <h2><?= $e(t('Publicación')) ?></h2>
      <dl class="kv">
        <dt><?= $e(t('Borrador')) ?></dt><dd>#<?= $e($draft['revision_id']) ?></dd>
        <dt><?= $e(t('Publicada')) ?></dt><dd><?= $pageRow['published_revision_id'] !== null ? '#' . $e($pageRow['published_revision_id']) : '—' ?></dd>
        <?php if ($pageRow['published_at'] !== null): ?><dt><?= $e(t('Desde')) ?></dt><dd><?= $e(tdate((string) $pageRow['published_at'])) ?></dd><?php endif; ?>
        <dt><?= $e(t('Autor')) ?></dt><dd><?= $e($pageRow['author_email'] ?? '—') ?></dd>
      </dl>
      <div class="stack-buttons">
        <?php if ($can['publish'] && ($status !== 'published' || $dirty)): ?>
          <form method="post" action="<?= $e($url("/admin/pages/{$id}/publish")) ?>" data-busy="<?= $e(t('Publicando…')) ?>">
            <?= $csrfField ?><button class="btn btn-block" type="submit"><?= $e($status === 'published' ? t('Publicar cambios') : t('Publicar')) ?></button>
          </form>
        <?php endif; ?>
        <?php if ($can['edit'] && $status === 'draft' && !$can['publish']): ?>
          <form method="post" action="<?= $e($url("/admin/pages/{$id}/review")) ?>">
            <?= $csrfField ?><button class="btn btn-block" type="submit"><?= $e(t('Enviar a revisión')) ?></button>
          </form>
        <?php endif; ?>
        <?php if ($can['edit'] && $status === 'review'): ?>
          <form method="post" action="<?= $e($url("/admin/pages/{$id}/withdraw")) ?>">
            <?= $csrfField ?><button class="btn btn-ghost btn-block" type="submit"><?= $e($can['publish'] ? t('Devolver a borrador') : t('Retirar de revisión')) ?></button>
          </form>
        <?php endif; ?>
        <?php if ($can['publish'] && $status === 'published'): ?>
          <form method="post" action="<?= $e($url("/admin/pages/{$id}/unpublish")) ?>" data-confirm="<?= $e(t('¿Despublicar? La página dejará de verse en la web.')) ?>">
            <?= $csrfField ?><button class="btn btn-ghost btn-block" type="submit"><?= $e(t('Despublicar')) ?></button>
          </form>
        <?php endif; ?>
        <?php if ($can['settings'] && $status === 'published' && $pageRow['locale'] === ''): ?>
          <form method="post" action="<?= $e($url("/admin/pages/{$id}/home")) ?>">
            <?= $csrfField ?>
            <?php if ($isHome): ?><input type="hidden" name="clear" value="1"><button class="btn btn-ghost btn-block" type="submit"><?= $e(t('Dejar de ser la página de inicio')) ?></button>
            <?php else: ?><button class="btn btn-ghost btn-block" type="submit"><?= $e(t('Usar como página de inicio')) ?></button><?php endif; ?>
          </form>
        <?php endif; ?>
      </div>
    </section>
    <?php if ($langs['multi']): ?>
      <section class="panel stack" id="traducciones">
        <h2><?= $e(t('Traducciones')) ?></h2>
        <ul class="plain">
          <?php foreach ($langs['codes'] as $pageLocale => $code): $version = $translations[$pageLocale] ?? null; ?>
            <li lang="<?= $e($code) ?>">
              <strong><?= $e($langs['names'][$pageLocale]) ?></strong> ·
              <?php if ($version === null): ?>
                <span class="muted"><?= $e(t('sin traducir')) ?></span>
              <?php elseif ($version['id'] === $pageRow['id']): ?>
                <span class="muted"><?= $e(t('esta página')) ?></span>
              <?php else: ?>
                <a href="<?= $e($url('/admin/pages/' . $version['id'] . '/edit')) ?>"><?= $e($version['title']) ?></a>
                <span class="pill <?= $version['published'] ? 'pill-ok' : 'pill-warn' ?>"><?= $e($version['published'] ? t('publicada') : t('sin publicar')) ?></span>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php $missing = array_diff_key($langs['codes'], $translations); ?>
        <?php if ($can['create'] && $missing !== []): ?>
          <form method="post" action="<?= $e($url("/admin/pages/{$id}/translate")) ?>" data-busy="<?= $e(t('Creando…')) ?>">
            <?= $csrfField ?>
            <div class="field">
              <label for="translate-locale"><?= $e(t('Traducir a')) ?></label>
              <select id="translate-locale" name="locale">
                <?php foreach ($missing as $pageLocale => $code): ?>
                  <option value="<?= $e($code) ?>" lang="<?= $e($code) ?>"><?= $e($langs['names'][$pageLocale]) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php if (($autoTranslate ?? null) !== null): ?>
              <fieldset class="fieldset">
                <legend><?= $e(t('Contenido')) ?></legend>
                <label class="check"><input type="radio" name="auto" value="0" checked> <?= $e(t('Copiar el original para traducirlo a mano')) ?></label>
                <label class="check"><input type="radio" name="auto" value="1"> <?= $e(t('Copiar y traducir automáticamente con {proveedor}', ['proveedor' => $autoTranslate])) ?></label>
                <label class="check"><input type="radio" name="auto" value="browser"> <?= $e(t('Copiar y traducir con el traductor del navegador (Chrome o Edge de escritorio; no envía nada fuera)')) ?></label>
                <p class="hint"><?= $e(t('Los textos de la página se envían a {proveedor}. El resultado es un borrador que debes revisar antes de publicarlo.', ['proveedor' => $autoTranslate])) ?></p>
              </fieldset>
            <?php endif; ?>
            <button class="btn btn-block" type="submit"><?= $e(t('Crear traducción')) ?></button>
            <p class="hint"><?= $e(t('Se crea un borrador con el mismo contenido para que lo traduzcas en el editor visual.')) ?></p>
          </form>
        <?php endif; ?>
      </section>
    <?php endif; ?>
    <?php if ($can['delete']): ?>
      <section class="panel stack">
        <h2><?= $e(t('Zona peligrosa')) ?></h2>
        <form method="post" action="<?= $e($url("/admin/pages/{$id}/delete")) ?>" data-confirm="<?= $e(t('¿Eliminar «{titulo}» y todo su historial? No se puede deshacer.', ['titulo' => $pageRow['title']])) ?>">
          <?= $csrfField ?><button class="btn btn-danger btn-block" type="submit"><?= $e(t('Eliminar página')) ?></button>
        </form>
      </section>
    <?php endif; ?>
  </aside>
</div>
