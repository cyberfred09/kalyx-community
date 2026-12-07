<?php
defined('KALYX_ENTRY') || exit;
/**
 * Diseño → Tema (v4, V4-b): galería de temas, editor de fichas con vista previa en vivo,
 * exportar e importar. Las miniaturas son SVG con atributos (sin estilos en línea: CSP).
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $nonce
 * @var list<array{key: string, name: string, description: string, tokens: array<string, mixed>}> $catalog
 * @var list<array{id: int, name: string, base: string, tokens: array<string, mixed>, updated_at: string}> $customs
 * @var array{key: string, name: string, base: string, custom: int|null, tokens: array<string, mixed>} $active
 * @var bool $chosen
 * @var array{key: string, name: string, base: string, custom: int|null, tokens: array<string, mixed>} $editing
 * @var array<string, array{label: string, category: string}> $fonts
 * @var array<string, string> $categories
 */
use Kalyx\Domain\Theme\ThemeTokens;

$thumb = static function (array $t) use ($e): string {
    static $n = 0;
    $gid = 'thg' . (++$n);
    $c = $t['colors'];
    $r = static fn (int $px, int $max): int => min($px, $max);
    $bg = $t['background']['kind'] === 'color' ? $e($c['bg']) : 'url(#' . $gid . ')';
    $btnR = $t['shape']['radius_button'] === ThemeTokens::PILL ? 7 : $r($t['shape']['radius_button'], 7);
    $btn = match ($t['button']['style']) {
        'outline' => 'fill="none" stroke="' . $e($c['accent']) . '" stroke-width="1.5"',
        'soft' => 'fill="' . $e($c['accent']) . '" fill-opacity=".18"',
        default => 'fill="' . $e($c['accent']) . '"',
    };
    $shadow = $t['shape']['shadow'] !== 'none' ? '<rect x="22" y="31" width="76" height="46" rx="' . $r($t['shape']['radius_card'], 14) . '" fill="#000" fill-opacity="' . ($t['shape']['shadow'] === 'strong' ? '.28' : '.1') . '"/>' : '';
    return '<svg class="theme-thumb" viewBox="0 0 160 90" role="img" aria-hidden="true" focusable="false">'
        . ($t['background']['kind'] !== 'color' ? '<defs><linearGradient id="' . $gid . '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="' . $e($t['background']['from']) . '"/><stop offset="1" stop-color="' . $e($t['background']['to']) . '"/></linearGradient></defs>' : '')
        . '<rect width="160" height="90" fill="' . $bg . '"/>'
        . '<rect x="12" y="10" width="54" height="7" rx="2" fill="' . $e($c['text']) . '"/>'
        . '<rect x="12" y="20" width="36" height="4" rx="2" fill="' . $e($c['muted']) . '"/>'
        . $shadow
        . '<rect x="20" y="29" width="76" height="46" rx="' . $r($t['shape']['radius_card'], 14) . '" fill="' . $e($c['surface']) . '" stroke="' . $e($c['line']) . '" stroke-width="' . min(2, $t['shape']['border_width']) . '"/>'
        . '<rect x="28" y="37" width="40" height="5" rx="2" fill="' . $e($c['text']) . '"/>'
        . '<rect x="28" y="46" width="58" height="3" rx="1.5" fill="' . $e($c['muted']) . '"/>'
        . '<rect x="28" y="60" width="34" height="11" rx="' . $btnR . '" ' . $btn . '/>'
        . '<circle cx="128" cy="52" r="16" fill="' . $e($c['accent_2']) . '"/>'
        . '<circle cx="138" cy="40" r="8" fill="' . $e($c['accent']) . '"/>'
        . '</svg>';
};
$isActive = static fn (string $key): bool => $chosen && $active['key'] === $key;
$tk = $editing['tokens'];
$color = static function (string $name, string $label, string $value) use ($e): string {
    $id = 'th-' . preg_replace('/[^a-z0-9]+/', '-', $name);
    return '<div class="field theme-color"><label for="' . $e($id) . '">' . $e($label) . '</label><input type="color" id="' . $e($id) . '" name="' . $e($name) . '" value="' . $e($value) . '"></div>';
};
$select = static function (string $name, string $label, array $options, mixed $value) use ($e): string {
    $id = 'th-' . preg_replace('/[^a-z0-9]+/', '-', $name);
    $html = '<div class="field"><label for="' . $e($id) . '">' . $e($label) . '</label><select id="' . $e($id) . '" name="' . $e($name) . '">';
    foreach ($options as $v => $l) {
        $html .= '<option value="' . $e((string) $v) . '"' . ((string) $v === (string) $value ? ' selected' : '') . '>' . $e($l) . '</option>';
    }
    return $html . '</select></div>';
};
$radii = static function (bool $pill): array {
    $out = [];
    foreach (ThemeTokens::RADII as $px) {
        $out[$px] = $px === 0 ? t('Recto (0 px)') : $px . ' px';
    }
    if ($pill) {
        $out[ThemeTokens::PILL] = t('Píldora');
    }
    return $out;
};
$fontOptions = ['' => t('La del sistema')];
foreach ($categories as $cat => $catLabel) {
    foreach ($fonts as $key => $font) {
        if ($font['category'] === $cat && $key !== 'system') {
            $fontOptions[$key] = $font['label'];
        }
    }
}
$colorLabels = ['bg' => t('Fondo'), 'surface' => t('Tarjetas y cajas'), 'text' => t('Texto'), 'muted' => t('Texto secundario'),
    'accent' => t('Acento (botones y enlaces)'), 'accent_ink' => t('Texto sobre el acento'), 'accent_2' => t('Segundo acento'), 'line' => t('Líneas y bordes')];
?>
<p class="muted"><?= $e(t('El tema decide los colores, las esquinas (rectas, redondeadas o en píldora), las sombras, las fuentes y el fondo de todo el sitio. Cambiarlo no toca el contenido de tus páginas ni las cabeceras y pies.')) ?>
  <?php if (!$chosen): ?><?= $e(t('Ahora mismo el sitio usa el aspecto clásico de KALYX.')) ?><?php endif; ?></p>
<p><a href="#editor"><?= $e(t('Personalizar')) ?></a> · <a href="#importar"><?= $e(t('Exportar o importar')) ?></a> · <a href="<?= $e($url('/admin/layout')) ?>"><?= $e(t('Cabeceras, pies y sidebars')) ?></a></p>

<section class="panel panel-wide" id="temas">
  <h2><?= $e(t('Temas')) ?></h2>
  <ul class="theme-grid">
    <?php foreach ($catalog as $theme): ?>
      <li class="theme-card<?= $isActive($theme['key']) ? ' is-active' : '' ?>">
        <?= $thumb($theme['tokens']) ?>
        <div class="theme-card-body">
          <h3><?= $e($theme['name']) ?><?php if ($isActive($theme['key'])): ?> <span class="pill pill-ok"><?= $e(t('activo')) ?></span><?php endif; ?></h3>
          <p class="small muted"><?= $e($theme['description']) ?></p>
          <div class="theme-card-actions">
            <?php if (!$isActive($theme['key'])): ?>
              <form class="inline" method="post" action="<?= $e($url('/admin/layout/theme/activate')) ?>"><?= $csrfField ?>
                <button class="btn btn-sm" type="submit" name="theme" value="<?= $e($theme['key']) ?>"><?= $e(t('Usar')) ?></button></form>
            <?php endif; ?>
            <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/layout/theme?from=' . $theme['key'] . '#editor')) ?>"><?= $e(t('Personalizar')) ?></a>
          </div>
        </div>
      </li>
    <?php endforeach; ?>
    <?php foreach ($customs as $theme): $key = 'custom:' . $theme['id']; ?>
      <li class="theme-card<?= $isActive($key) ? ' is-active' : '' ?>">
        <?= $thumb($theme['tokens']) ?>
        <div class="theme-card-body">
          <h3><?= $e($theme['name']) ?> <span class="pill pill-info"><?= $e(t('personalizado')) ?></span><?php if ($isActive($key)): ?> <span class="pill pill-ok"><?= $e(t('activo')) ?></span><?php endif; ?></h3>
          <p class="small muted"><?= $e(t('Modificado el {fecha}.', ['fecha' => tdate($theme['updated_at'])])) ?></p>
          <div class="theme-card-actions">
            <?php if (!$isActive($key)): ?>
              <form class="inline" method="post" action="<?= $e($url('/admin/layout/theme/activate')) ?>"><?= $csrfField ?>
                <button class="btn btn-sm" type="submit" name="theme" value="<?= $e($key) ?>"><?= $e(t('Usar')) ?></button></form>
            <?php endif; ?>
            <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/layout/theme?from=' . $key . '#editor')) ?>"><?= $e(t('Editar')) ?></a>
            <form class="inline" method="post" action="<?= $e($url('/admin/layout/theme/' . $theme['id'] . '/delete')) ?>" data-confirm="<?= $e(t('¿Borrar el tema «{nombre}»? Si es el activo, el sitio vuelve al tema del que partió.', ['nombre' => $theme['name']])) ?>"><?= $csrfField ?>
              <button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Borrar')) ?></button></form>
          </div>
        </div>
      </li>
    <?php endforeach; ?>
  </ul>
</section>

<div class="theme-editor" id="editor">
  <section class="panel">
    <h2><?= $e($editing['custom'] !== null ? t('Editar «{nombre}»', ['nombre' => $editing['name']]) : t('Personalizar a partir de «{nombre}»', ['nombre' => $editing['name']])) ?></h2>
    <p class="muted small"><?= $e(t('Los cambios se ven al momento en la vista previa; el sitio no cambia hasta que guardas. Al guardar se crea (o actualiza) un tema personalizado y queda aplicado.')) ?></p>
    <form method="post" action="<?= $e($url('/admin/layout/theme/save')) ?>" data-theme-form data-variables="<?= $e($url('/admin/layout/theme/variables')) ?>" data-busy="<?= $e(t('Guardando…')) ?>">
      <?= $csrfField ?>
      <input type="hidden" name="id" value="<?= $e((string) ($editing['custom'] ?? '')) ?>">
      <input type="hidden" name="base" value="<?= $e($editing['base']) ?>">
      <div class="field"><label for="th-name"><?= $e(t('Nombre del tema')) ?></label>
        <input id="th-name" name="name" maxlength="80" required value="<?= $e($editing['custom'] !== null ? $editing['name'] : t('{nombre} personalizado', ['nombre' => $editing['name']])) ?>"></div>

      <fieldset><legend><?= $e(t('Colores')) ?></legend>
        <div class="theme-colors">
          <?php foreach (ThemeTokens::COLORS as $k): ?><?= $color('colors[' . $k . ']', $colorLabels[$k], $tk['colors'][$k]) ?><?php endforeach; ?>
        </div>
      </fieldset>

      <fieldset><legend><?= $e(t('Fondo del sitio')) ?></legend>
        <div class="form-grid">
          <?= $select('background[kind]', t('Tipo'), ['color' => t('Color liso (el de «Fondo»)'), 'linear' => t('Degradado lineal'), 'radial' => t('Degradado radial (luz arriba)')], $tk['background']['kind']) ?>
          <div class="field"><label for="th-angle"><?= $e(t('Ángulo del degradado lineal')) ?></label><input type="number" id="th-angle" name="background[angle]" min="0" max="360" step="15" value="<?= (int) $tk['background']['angle'] ?>"></div>
        </div>
        <div class="theme-colors">
          <?= $color('background[from]', t('Degradado: desde'), $tk['background']['from']) ?>
          <?= $color('background[to]', t('Degradado: hasta'), $tk['background']['to']) ?>
        </div>
      </fieldset>

      <fieldset><legend><?= $e(t('Forma')) ?></legend>
        <div class="form-grid">
          <?= $select('shape[radius_button]', t('Esquinas de los botones'), $radii(true), $tk['shape']['radius_button']) ?>
          <?= $select('shape[radius_input]', t('Esquinas de los campos'), $radii(true), $tk['shape']['radius_input']) ?>
          <?= $select('shape[radius_card]', t('Esquinas de tarjetas y cajas'), $radii(false), $tk['shape']['radius_card']) ?>
          <?= $select('shape[radius_image]', t('Esquinas de las imágenes'), $radii(false), $tk['shape']['radius_image']) ?>
          <?= $select('shape[border_width]', t('Borde de las tarjetas'), [0 => t('Sin borde'), 1 => '1 px', 2 => '2 px', 3 => '3 px'], $tk['shape']['border_width']) ?>
          <?= $select('shape[shadow]', t('Sombra de las tarjetas'), ['none' => t('Sin sombra'), 'soft' => t('Suave'), 'strong' => t('Marcada')], $tk['shape']['shadow']) ?>
        </div>
      </fieldset>

      <fieldset><legend><?= $e(t('Tipografía')) ?></legend>
        <div class="form-grid">
          <?= $select('type[font_body]', t('Fuente del texto'), $fontOptions, $tk['type']['font_body']) ?>
          <?= $select('type[font_headings]', t('Fuente de los títulos'), $fontOptions, $tk['type']['font_headings']) ?>
          <div class="field"><label for="th-size"><?= $e(t('Tamaño del texto (px)')) ?></label><input type="number" id="th-size" name="type[font_size]" min="14" max="20" value="<?= (int) $tk['type']['font_size'] ?>"></div>
          <?= $select('type[heading_weight]', t('Grosor de los títulos'), [400 => t('Normal'), 500 => t('Medio'), 600 => t('Seminegrita'), 700 => t('Negrita'), 800 => t('Extranegrita')], $tk['type']['heading_weight']) ?>
          <?= $select('type[heading_case]', t('Títulos'), ['none' => t('Como se escriben'), 'upper' => t('En mayúsculas')], $tk['type']['heading_case']) ?>
        </div>
      </fieldset>

      <fieldset><legend><?= $e(t('Botones')) ?></legend>
        <div class="form-grid">
          <?= $select('button[style]', t('Estilo del botón principal'), ['solid' => t('Relleno'), 'outline' => t('Con borde'), 'soft' => t('Suave (relleno claro)')], $tk['button']['style']) ?>
          <?= $select('button[case]', t('Texto de los botones'), ['none' => t('Como se escribe'), 'upper' => t('En mayúsculas')], $tk['button']['case']) ?>
        </div>
      </fieldset>

      <fieldset><legend><?= $e(t('Cabecera')) ?></legend>
        <label class="check"><input type="checkbox" name="header[sticky]" value="1"<?= $tk['header']['sticky'] ? ' checked' : '' ?>> <?= $e(t('Fija arriba al desplazarse por la página')) ?></label>
        <div class="form-grid">
          <?= $select('header[style]', t('Fondo de la cabecera'), ['plain' => t('Sin fondo (el de la página)'), 'solid' => t('El color de las tarjetas'), 'glass' => t('Translúcido con desenfoque (efecto cristal)')], $tk['header']['style']) ?>
        </div>
      </fieldset>

      <fieldset><legend><?= $e(t('Modo oscuro')) ?></legend>
        <label class="check"><input type="checkbox" name="dark[enabled]" value="1"<?= $tk['dark']['enabled'] ? ' checked' : '' ?>> <?= $e(t('Usar estos colores cuando el visitante tiene su sistema en modo oscuro')) ?></label>
        <p class="hint"><?= $e(t('Con el modo oscuro activo, el widget «Claro / oscuro» deja al visitante elegir claro, oscuro o el de su sistema.')) ?></p>
        <div class="theme-colors">
          <?php foreach (ThemeTokens::DARK_COLORS as $k): ?><?= $color('dark[' . $k . ']', $colorLabels[$k], $tk['dark'][$k]) ?><?php endforeach; ?>
        </div>
      </fieldset>

      <p class="theme-errors alert alert-fail" data-theme-errors role="alert" hidden></p>
      <div class="toolbar">
        <button class="btn" type="submit"><?= $e($editing['custom'] !== null ? t('Guardar y aplicar') : t('Guardar como tema personalizado y aplicar')) ?></button>
        <?php if ($editing['custom'] !== null): ?><button class="btn btn-ghost" type="submit" name="as_new" value="1"><?= $e(t('Guardar como uno nuevo')) ?></button><?php endif; ?>
      </div>
    </form>
  </section>

  <section class="panel theme-preview">
    <h2><?= $e(t('Vista previa')) ?></h2>
    <label class="check small"><input type="checkbox" data-theme-dark> <?= $e(t('Ver en modo oscuro')) ?></label>
    <iframe class="theme-frame" data-theme-frame src="<?= $e($url('/admin/layout/theme/sample?font_body=' . rawurlencode($tk['type']['font_body']) . '&font_headings=' . rawurlencode($tk['type']['font_headings']))) ?>"
      data-sample="<?= $e($url('/admin/layout/theme/sample')) ?>" title="<?= $e(t('Vista previa del tema')) ?>"></iframe>
  </section>
</div>

<section class="panel" id="importar">
  <h2><?= $e(t('Exportar o importar')) ?></h2>
  <p class="muted small"><?= $e(t('Un tema se guarda como un archivo JSON con sus fichas (colores, formas, fuentes y fondo), sin contenido ni datos del sitio. Sirve para llevarlo a otra instalación de KALYX.')) ?></p>
  <p><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/layout/theme/export')) ?>"><?= $e(t('Descargar el tema activo')) ?></a></p>
  <form method="post" action="<?= $e($url('/admin/layout/theme/import')) ?>" enctype="multipart/form-data" class="row-form"><?= $csrfField ?>
    <div class="field"><label for="th-import"><?= $e(t('Archivo del tema (.json)')) ?></label><input type="file" id="th-import" name="theme" accept="application/json,.json" required></div>
    <button class="btn btn-sm" type="submit"><?= $e(t('Importar y aplicar')) ?></button>
  </form>
</section>
<script src="<?= $e($url('/assets/js/theme-editor.js')) ?>" defer nonce="<?= $e($nonce) ?>"></script>
