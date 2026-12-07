<?php
defined('KALYX_ENTRY') || exit;
/**
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var list<array<string, mixed>> $rows
 * @var array<string, string> $labels
 * @var array<string, string> $langs pages.locale => nombre del idioma (vacío con un solo idioma)
 * @var string $nonce
 * @var string|null $autoTranslate proveedor de la traducción asistida (null: módulo inactivo)
 * @var array{body: string|null, headings: string|null} $typography
 * @var array<string, array{label: string, category: string, stack: string, family: string, faces: list<array{file: string, weight: string, style: string}>}> $fonts
 * @var array<string, string> $categories
 */
$fontOptions = static function (?string $current, string $emptyLabel) use ($e, $fonts, $categories): string {
    $html = '<option value="">' . $e($emptyLabel) . '</option>';
    foreach ($categories as $cat => $catLabel) {
        $html .= '<optgroup label="' . $e($catLabel) . '">';
        foreach ($fonts as $key => $font) {
            if ($font['category'] === $cat) {
                $html .= '<option value="' . $e($key) . '"' . ($key === $current ? ' selected' : '') . '>' . $e($font['label']) . '</option>';
            }
        }
        $html .= '</optgroup>';
    }
    return $html;
};
?>
<p class="muted"><?= $e(t('Cabeceras, pies y sidebars que se reutilizan en varias páginas. Un cambio en una parte se ve al instante en todas las páginas que la usan.')) ?></p>
<p><a class="btn btn-sm" href="<?= $e($url('/admin/layout/theme')) ?>"><?= $e(t('Tema del sitio: colores, formas y fuentes')) ?> →</a></p>

<section class="panel">
  <h2><?= $e(t('Partes reutilizables')) ?></h2>
  <div class="table-wrap">
    <table>
      <thead><tr><th><?= $e(t('Nombre')) ?></th><th><?= $e(t('Tipo')) ?></th><?php if ($langs !== []): ?><th><?= $e(t('Idioma')) ?></th><?php endif; ?><th><?= $e(t('Uso')) ?></th><th><?= $e(t('Modificada')) ?></th><th><span class="sr-only"><?= $e(t('Acciones')) ?></span></th></tr></thead>
      <tbody>
        <?php foreach ($rows as $row): ?>
          <tr>
            <td><a href="<?= $e($url('/admin/layout/parts/' . $row['id'] . '/edit')) ?>"><?= $e($row['name']) ?></a>
              <?php if ($row['is_default']): ?><span class="pill pill-ok"><?= $e(t('por defecto')) ?></span><?php endif; ?></td>
            <td><?= $e($labels[$row['region']] ?? $row['region']) ?></td>
            <?php if ($langs !== []): ?><td><?= $e($langs[$row['locale']] ?? $row['locale']) ?></td><?php endif; ?>
            <td class="small"><?= $e($row['is_default']
                ? ($langs !== [] ? t('las páginas de su idioma que heredan') : t('todas las páginas que heredan'))
                : t('{n, plural, one {1 página} other {{n} páginas}}', ['n' => (int) $row['usage']])) ?></td>
            <td class="mono nowrap"><?= $e(tdate((string) $row['updated_at'])) ?></td>
            <td class="actions">
              <a class="btn btn-sm" href="<?= $e($url('/admin/layout/parts/' . $row['id'] . '/editor')) ?>"><?= $e(t('Editor visual')) ?></a>
              <?php if (!$row['is_default'] && $row['region'] !== 'sidebar'): ?>
                <form class="inline" method="post" action="<?= $e($url('/admin/layout/parts/' . $row['id'] . '/default')) ?>">
                  <?= $csrfField ?><button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Usar por defecto')) ?></button>
                </form>
              <?php endif; ?>
              <?php if ($row['is_default'] && $row['locale'] !== ''): ?>
                <form class="inline" method="post" action="<?= $e($url('/admin/layout/parts/' . $row['id'] . '/undefault')) ?>" data-confirm="<?= $e(t('Las páginas en {idioma} usarán la del idioma principal. ¿Seguir?', ['idioma' => $langs[$row['locale']] ?? $row['locale']])) ?>">
                  <?= $csrfField ?><button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Dejar de usar por defecto')) ?></button>
                </form>
              <?php endif; ?>
              <?php $missing = array_diff_key($langs, [$row['locale'] => true]); ?>
              <?php if ($missing !== [] && $row['region'] !== 'sidebar'): ?>
                <form class="inline" method="post" action="<?= $e($url('/admin/layout/parts/' . $row['id'] . '/copy')) ?>">
                  <?= $csrfField ?>
                  <select name="locale" aria-label="<?= $e(t('Idioma de la nueva versión')) ?>">
                    <?php foreach ($missing as $loc => $name): ?><option value="<?= $e((string) $loc) ?>"><?= $e($name) ?></option><?php endforeach; ?>
                  </select>
                  <?php if (($autoTranslate ?? null) !== null): ?><label class="check small" title="<?= $e(t('Los textos se envían a {proveedor}', ['proveedor' => $autoTranslate])) ?>"><input type="checkbox" name="auto" value="1"> <?= $e(t('y traducir')) ?></label><?php endif; ?>
                  <button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Crear versión')) ?></button>
                </form>
              <?php endif; ?>
              <?php if ($row['is_default'] || $row['usage'] > 0): ?>
                <span class="muted small" title="<?= $e($row['is_default']
                    ? ($row['locale'] !== '' ? t('Para eliminarla, primero «Dejar de usar por defecto».') : t('Para eliminarla, elige antes otra por defecto.'))
                    : t('Para eliminarla, quítala antes de las páginas que la usan.')) ?>">ⓘ <?= $e(t('No se puede eliminar')) ?></span>
              <?php endif; ?>
              <?php if (!$row['is_default'] && $row['usage'] === 0): ?>
                <form class="inline" method="post" action="<?= $e($url('/admin/layout/parts/' . $row['id'] . '/delete')) ?>" data-confirm="<?= $e(t('¿Eliminar la parte «{nombre}»?', ['nombre' => $row['name']])) ?>">
                  <?= $csrfField ?><button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Eliminar')) ?></button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<section class="panel stack narrow">
  <h2><?= $e(t('Nueva parte')) ?></h2>
  <form method="post" action="<?= $e($url('/admin/layout/parts')) ?>" data-busy="<?= $e(t('Creando…')) ?>">
    <?= $csrfField ?>
    <div class="form-grid">
      <div class="field"><label for="name"><?= $e(t('Nombre')) ?></label><input id="name" name="name" required maxlength="100" placeholder="<?= $e(t('Barra del blog')) ?>"></div>
      <div class="field"><label for="region"><?= $e(t('Tipo')) ?></label>
        <select id="region" name="region" data-part-region><?php foreach ($labels as $value => $label): ?><option value="<?= $e($value) ?>"><?= $e($label) ?></option><?php endforeach; ?></select>
      </div>
    </div>
    <?php foreach ($variants as $region => $options): ?>
      <div class="field" data-part-variant="<?= $e($region) ?>">
        <label for="variant-<?= $e($region) ?>"><?= $e($region === 'header' ? t('Diseño de partida de la cabecera') : t('Diseño de partida del pie')) ?></label>
        <select id="variant-<?= $e($region) ?>" name="variant_<?= $e($region) ?>"><?php foreach ($options as $value => $label): ?><option value="<?= $e($value) ?>"><?= $e($label) ?></option><?php endforeach; ?></select>
        <p class="hint"><?= $e(t('Con el nombre del sitio, el primer menú y textos de ejemplo; los colores y las formas los pone el tema.')) ?></p>
      </div>
    <?php endforeach; ?>
    <button class="btn" type="submit"><?= $e(t('Crear')) ?></button>
  </form>
</section>

<script src="<?= $e($url('/assets/js/part-create.js')) ?>" defer nonce="<?= $e($nonce) ?>"></script>

<?php /* Muestrario: las pilas y archivos salen del catálogo cerrado de Fonts (constantes), no de datos del usuario. */ ?>
<style nonce="<?= $e($nonce) ?>">
<?php foreach ($fonts as $key => $font): foreach ($font['faces'] as $face): ?>
@font-face{font-family:<?= $font['family'] ?>;src:url(<?= $e($url('/assets/fonts/' . $face['file'])) ?>) format("woff2");font-weight:<?= $face['weight'] ?>;font-style:<?= $face['style'] ?>;font-display:swap}
<?php endforeach; endforeach; ?>
<?php foreach ($fonts as $key => $font): ?>
.font-sample-<?= $key ?>{font-family:<?= $font['stack'] ?>}
<?php endforeach; ?>
.font-samples{display:grid;grid-template-columns:repeat(auto-fill,minmax(15rem,1fr));gap:.6rem;margin:0;padding:0;list-style:none}
.font-samples li{border:1px solid var(--line);border-radius:8px;padding:.6rem .8rem}
.font-samples .name{display:block;font-size:.75rem;color:var(--muted);font-family:var(--font, system-ui, sans-serif)}
.font-samples .sample{font-size:1.15rem;line-height:1.35}
</style>

<section class="panel stack" id="tipografia">
  <h2><?= $e(t('Tipografía del sitio')) ?></h2>
  <p class="muted small"><?= $e(t('Fuente por defecto de todas las páginas. Cada página, región o elemento puede usar otra desde el editor visual (Inspector → Tipografía → Fuente). Las fuentes se sirven desde este servidor (sin Google Fonts ni terceros) y cada página solo descarga las que usa.')) ?></p>
  <form method="post" action="<?= $e($url('/admin/layout/typography')) ?>" data-busy="<?= $e(t('Guardando…')) ?>">
    <?= $csrfField ?>
    <div class="form-grid">
      <div class="field"><label for="font_body"><?= $e(t('Texto')) ?></label>
        <select id="font_body" name="font_body"><?= $fontOptions($typography['body'], t('Sistema (predeterminada)')) ?></select>
      </div>
      <div class="field"><label for="font_headings"><?= $e(t('Títulos')) ?></label>
        <select id="font_headings" name="font_headings"><?= $fontOptions($typography['headings'], t('La misma que el texto')) ?></select>
      </div>
    </div>
    <button class="btn" type="submit"><?= $e(t('Guardar tipografía')) ?></button>
  </form>
  <h3 class="small muted"><?= $e(t('Muestrario')) ?></h3>
  <ul class="font-samples">
    <?php foreach ($fonts as $key => $font): ?>
      <li class="font-sample-<?= $e($key) ?>"><span class="name"><?= $e($font['label']) ?> · <?= $e($categories[$font['category']] ?? '') ?></span>
        <span class="sample"><?= $e(t('El veloz murciélago hindú comía feliz cardillo y kiwi.')) ?> <b><?= $e(t('Negrita')) ?></b> <i><?= $e(t('cursiva')) ?></i> ¿¡ñ€!?</span></li>
    <?php endforeach; ?>
  </ul>
</section>
