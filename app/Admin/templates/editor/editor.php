<?php
defined('KALYX_ENTRY') || exit;

use Kalyx\Core\Security\Escaper;

/**
 * Editor visual (L2). La configuración va en un <script type="application/json"> (no ejecutable,
 * escapado con Escaper::js) y la lógica en módulos ES de public/assets/js/editor (ADR-0021).
 *
 * @var callable $e
 * @var callable $url
 * @var string $nonce
 * @var string $title
 * @var string $siteName
 * @var array<string, mixed> $config
 * @var list<array{name: string, code: string, status: string|null, url: string|null, current: bool}> $versions idioma y traducciones (solo páginas, sitio multilingüe)
 */
?>
<!DOCTYPE html>
<html lang="<?= $e($lang ?? 'es') ?>"<?= ($theme ?? null) !== null ? ' data-theme="' . $e($theme) . '"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $e(t('Editor')) ?> · <?= $e($title) ?> · <?= $e($siteName) ?></title>
<link rel="stylesheet" href="<?= $e($url('/assets/css/admin.css')) ?>">
<link rel="stylesheet" href="<?= $e($url('/assets/css/editor.css')) ?>">
</head>
<body class="k-editor is-loading">
<header class="ed-bar">
<?php $isPart = ($config['mode'] ?? 'page') === 'part'; $isPost = ($config['mode'] ?? 'page') === 'post'; ?>
  <button type="button" id="ed-toggle-left" class="ed-tool" aria-expanded="true" aria-controls="ed-left" title="<?= $e(t('Mostrar u ocultar el panel Añadir y estructura')) ?>">⇤</button>
  <a class="ed-back" href="<?= $e($config['back']) ?>" title="<?= $e($isPart ? t('Volver a la ficha de la parte') : ($isPost ? t('Volver a la ficha') : t('Volver a la ficha de la página'))) ?>">← <span class="ed-title"><?= $e($title) ?></span></a>
  <?php $statusLabels = ['published' => t('publicada'), 'draft' => t('borrador'), 'review' => t('en revisión')]; ?>
  <?php if (($versions ?? []) !== []): ?>
    <nav class="ed-langs" aria-label="<?= $e(t('Versiones en otros idiomas')) ?>">
      <?php foreach ($versions as $v): ?>
        <?php $tip = $v['name'] . ' · ' . ($v['status'] === null ? t('sin traducir') : ($statusLabels[$v['status']] ?? $v['status'])); ?>
        <?php if ($v['current']): ?>
          <span class="ed-lang is-current" aria-current="page" title="<?= $e($tip) ?>"><?= $e($v['code']) ?></span>
        <?php elseif ($v['url'] !== null): ?>
          <a class="ed-lang<?= $v['status'] === 'published' ? '' : ' is-draft' ?>" href="<?= $e($v['url']) ?>" title="<?= $e($tip) ?>"><?= $e($v['code']) ?></a>
        <?php else: ?>
          <span class="ed-lang is-missing" title="<?= $e($tip) ?>"><?= $e($v['code']) ?></span>
        <?php endif; ?>
      <?php endforeach; ?>
    </nav>
  <?php endif; ?>
  <div class="ed-tools" role="toolbar" aria-label="<?= $e(t('Edición')) ?>">
    <button type="button" id="ed-undo" class="ed-tool" title="<?= $e(t('Deshacer (Ctrl+Z)')) ?>" aria-label="<?= $e(t('Deshacer')) ?>">↶</button>
    <button type="button" id="ed-redo" class="ed-tool" title="<?= $e(t('Rehacer (Ctrl+Shift+Z)')) ?>" aria-label="<?= $e(t('Rehacer')) ?>">↷</button>
    <span class="ed-sep" aria-hidden="true"></span>
    <button type="button" id="ed-up" class="ed-tool" title="<?= $e(t('Subir (Alt+↑ en la estructura)')) ?>" aria-label="<?= $e(t('Subir')) ?>">↑</button>
    <button type="button" id="ed-down" class="ed-tool" title="<?= $e(t('Bajar (Alt+↓ en la estructura)')) ?>" aria-label="<?= $e(t('Bajar')) ?>">↓</button>
    <button type="button" id="ed-dup" class="ed-tool" title="<?= $e(t('Duplicar la selección (Ctrl+D)')) ?>" aria-label="<?= $e(t('Duplicar')) ?>">⧉</button>
    <button type="button" id="ed-del" class="ed-tool" title="<?= $e(t('Eliminar la selección (Supr)')) ?>" aria-label="<?= $e(t('Eliminar')) ?>">🗑</button>
    <span class="ed-sep" aria-hidden="true"></span>
    <div class="ed-bps" role="group" aria-label="<?= $e(t('Tamaño de pantalla')) ?>">
      <button type="button" class="ed-tool" data-bp="lg" aria-pressed="true" title="<?= $e(t('Escritorio')) ?>">🖥</button>
      <button type="button" class="ed-tool" data-bp="md" aria-pressed="false" title="<?= $e(t('Tablet (≤ 1024 px)')) ?>">▭</button>
      <button type="button" class="ed-tool" data-bp="sm" aria-pressed="false" title="<?= $e(t('Móvil (≤ 640 px)')) ?>">▯</button>
    </div>
  </div>
  <div class="ed-right">
    <span id="ed-status" class="ed-status" aria-live="polite"><?= $e(t('Cargando…')) ?></span>
    <?php if (!empty($config['translate']['retranslate'])): ?>
      <button type="button" id="ed-translate" class="btn btn-ghost btn-sm" aria-haspopup="dialog" title="<?= $e(t('Traduce de nuevo toda la página desde la versión original. Para un solo bloque, selecciónalo y usa «Traducir este bloque» en el inspector.')) ?>"><?= $e(t('Volver a traducir toda la página')) ?></button>
    <?php endif; ?>
<?php if (!empty($config['preview'])): ?>
    <a class="btn btn-ghost btn-sm" href="<?= $e($config['preview']) ?>" target="_blank" rel="noopener" title="<?= $e(t('Vista previa del borrador guardado')) ?>"><?= $e(t('Vista previa ↗')) ?></a>
<?php endif; ?>
    <button type="button" id="ed-save" class="btn btn-sm" title="<?= $e($isPart ? t('Guardar y publicar la parte (Ctrl+S)') : t('Guardar en el borrador (Ctrl+S)')) ?>"><?= $e(t('Guardar')) ?></button>
    <button type="button" id="ed-help" class="ed-tool" title="<?= $e(t('Atajos de teclado (?)')) ?>" aria-label="<?= $e(t('Atajos de teclado')) ?>" aria-haspopup="dialog">?</button>
    <button type="button" id="ed-toggle-insp" class="ed-tool" aria-expanded="true" aria-controls="ed-inspector" title="<?= $e(t('Mostrar u ocultar el inspector')) ?>">⇥</button>
  </div>
</header>

<div class="ed-main">
  <aside id="ed-left" class="ed-left" aria-label="<?= $e(t('Añadir y estructura')) ?>">
    <section class="ed-panel">
      <h2><?= $e(t('Añadir')) ?></h2>
      <p class="hint"><?= $e(t('Arrastra al lienzo, o pulsa para insertar junto a la selección.')) ?></p>
      <div id="ed-palette" class="ed-palette"></div>
    </section>
    <section class="ed-panel ed-panel-grow">
      <h2><?= $e(t('Estructura')) ?></h2>
      <ul id="ed-tree" class="ed-tree"></ul>
    </section>
  </aside>

  <section class="ed-center" aria-label="<?= $e(t('Lienzo')) ?>">
<?php if ($isPart): ?>
    <div class="ed-part-note" role="note"><?= $e(t('Las partes no tienen borrador: al guardar, el cambio se ve al instante en todas las páginas que la usan.')) ?></div>
<?php endif; ?>
    <div id="ed-errors" class="ed-errors" role="alert" hidden></div>
    <div id="ed-bp-note" class="ed-bp-note" role="status" hidden></div>
    <div class="ed-canvas">
      <div id="ed-stage" class="ed-stage" data-bp="lg">
        <iframe id="ed-frame" title="<?= $e($isPart ? t('Lienzo de la parte') : ($isPost ? t('Lienzo del contenido') : t('Lienzo de la página'))) ?>" sandbox="allow-same-origin" src="<?= $e($config['frame']) ?>"></iframe>
        <div id="ed-overlay" class="ed-overlay"></div>
      </div>
    </div>
  </section>

  <aside id="ed-inspector" class="ed-inspector" aria-label="<?= $e(t('Inspector')) ?>">
    <div id="ed-inspector-body"></div>
  </aside>
  <div id="ed-split-left" class="ed-split" role="separator" aria-orientation="vertical" aria-controls="ed-left" aria-label="<?= $e(t('Ancho del panel Añadir y estructura')) ?>" tabindex="0" title="<?= $e(t('Arrastra para cambiar el ancho (doble clic: restablecer)')) ?>"></div>
  <div id="ed-split-insp" class="ed-split" role="separator" aria-orientation="vertical" aria-controls="ed-inspector" aria-label="<?= $e(t('Ancho del inspector')) ?>" tabindex="0" title="<?= $e(t('Arrastra para cambiar el ancho (doble clic: restablecer)')) ?>"></div>
</div>

<div id="ed-toasts" class="ed-toasts"></div>
<div id="ed-live" class="sr-only" aria-live="polite"></div>
<dialog id="ed-dialog" class="ed-dialog"></dialog>
<?php if (!empty($config['translate']['retranslate'])): ?>
<dialog id="ed-translate-dialog" class="ed-dialog" aria-labelledby="ed-translate-title">
  <form method="dialog">
    <h2 id="ed-translate-title"><?= $e(t('Volver a traducir toda la página')) ?></h2>
    <p><?= $e(t('Se traduce de nuevo la versión en {idioma} (estructura y textos) y sustituye el borrador de esta página. El borrador actual queda en las revisiones.', ['idioma' => $config['translate']['sourceName']])) ?></p>
    <fieldset>
      <legend><?= $e(t('Con qué traducir')) ?></legend>
      <label class="check"><input type="radio" name="via" value="server" checked> <?= $e($config['translate']['provider']) ?> <span class="muted small">· <?= $e(t('los textos se envían a ese servicio')) ?></span></label>
      <label class="check"><input type="radio" name="via" value="browser" id="ed-translate-browser"> <?= $e(t('Traductor del navegador')) ?> <span class="muted small">· <?= $e(t('sin enviar nada fuera')) ?></span></label>
      <p class="muted small" id="ed-translate-browser-note" hidden><?= $e(t('Este navegador no tiene traductor integrado (está en Chrome y Edge de escritorio recientes).')) ?></p>
    </fieldset>
    <p class="muted small" id="ed-translate-status" role="status" aria-live="polite"></p>
    <div class="ed-dialog-actions">
      <button type="button" class="btn btn-ghost btn-sm" value="cancel" id="ed-translate-cancel"><?= $e(t('Cancelar')) ?></button>
      <button type="button" class="btn btn-sm" id="ed-translate-go"><?= $e(t('Traducir')) ?></button>
    </div>
  </form>
</dialog>
<?php endif; ?>
<noscript><div class="alert alert-fail"><?= $e(t('El editor visual necesita JavaScript. Puedes volver a la ficha con el enlace de arriba.')) ?></div></noscript>

<script type="application/json" id="k-i18n"><?= \Kalyx\Core\Security\Escaper::js(\Kalyx\Core\I18n\Translator::current()->scriptCatalog(['public/assets/js/editor/*.js'])) ?></script>
<script type="application/json" id="k-editor-config"><?= Escaper::js($config) ?></script>
<script type="module" src="<?= $e($url('/assets/js/editor/main.js')) ?>" nonce="<?= $e($nonce) ?>"></script>
</body>
</html>
