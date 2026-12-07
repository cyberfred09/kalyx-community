<?php
defined('KALYX_ENTRY') || exit;
/**
 * Base de conocimiento → un documento: su Markdown (editable), sus fragmentos y acciones.
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array<string, mixed> $doc
 * @var list<array{id: int, name: string}> $collections
 * @var array<string, string> $languages
 */
$base = '/admin/assistants/knowledge/documents/' . $doc['id'];
$retired = $doc['status'] === 'retired';
$automatic = in_array($doc['source_type'], \Kalyx\Domain\Knowledge\KnowledgeBase::AUTOMATIC, true);
?>
<p class="muted">
  <?= $e(t('Versión {n}', ['n' => $doc['version']])) ?> · <span class="mono"><?= $e($doc['format']) ?></span>
  <?php if ((string) $doc['original_name'] !== ''): ?> · <span class="mono"><?= $e($doc['original_name']) ?></span><?php endif; ?>
  · <?= $e(t('{n} fragmentos', ['n' => $doc['chunk_count']])) ?>
  <?php if (($doc['original']['mode'] ?? '') === 'public'): ?>
    · <?= $e(t('Original:')) ?> <a href="<?= $e($url($doc['original']['url'])) ?>" target="_blank" rel="noopener"><?= $e(t('enlace público')) ?></a>
    (<a href="<?= $e($url('/admin/media/' . $doc['original']['media_id'] . '/edit')) ?>"><?= $e(t('en la biblioteca de medios')) ?></a>)
  <?php elseif (($doc['original']['mode'] ?? '') === 'private'): ?>
    · <?= $e(t('Original privado:')) ?> <a href="<?= $e($url('/admin/assistants/knowledge/documents/' . $doc['id'] . '/original')) ?>"><?= $e(t('descargar')) ?></a>
  <?php endif; ?>
  <?php if ($doc['source_url'] !== null): ?> · <?= $e(t('Fuente:')) ?> <a href="<?= $e($url($doc['source_url'])) ?>" target="_blank" rel="noopener"><?= $e($doc['source_url']) ?></a><?php endif; ?>
  <?php if ($retired): ?> · <span class="pill pill-warn"><?= $e(t('Retirado: no se usa para responder')) ?></span><?php endif; ?>
</p>
<?php if ($doc['source_type'] === 'drive' && str_starts_with((string) $doc['source_ref'], 'drive:')): ?>
  <div class="panel narrow">
    <p><?= $e(t('Importado de Google Drive. Se actualiza solo cada día si el archivo cambia.')) ?>
      <a href="<?= $e('https://drive.google.com/open?id=' . rawurlencode(substr((string) $doc['source_ref'], 6))) ?>" target="_blank" rel="noopener noreferrer"><?= $e(t('Abrir en Drive')) ?></a></p>
    <?php if ($doc['status'] !== 'error' && ($doc['error'] ?? null) !== null): ?><p class="pill pill-fail"><?= $e(t('Última actualización desde Drive fallida: {motivo}', ['motivo' => (string) $doc['error']])) ?></p><?php endif; ?>
    <form method="post" action="<?= $e($url($base . '/drive-refresh')) ?>" class="inline" data-busy="<?= $e(t('Actualizando…')) ?>"><?= $csrfField ?>
      <button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Actualizar desde Drive')) ?></button></form>
    <form method="post" action="<?= $e($url($base . '/drive-refresh')) ?>" class="inline" data-busy="<?= $e(t('Actualizando…')) ?>" data-confirm="<?= $e(t('Se descarga de nuevo aunque Drive diga que no ha cambiado. ¿Seguir?')) ?>"><?= $csrfField ?>
      <input type="hidden" name="force" value="1"><button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Forzar la descarga')) ?></button></form>
    <p class="muted small"><?= $e(t('Si editas aquí el texto, la próxima actualización desde Drive lo sustituye cuando cambie el archivo.')) ?></p>
  </div>
<?php endif; ?>

<?php if ($doc['status'] === 'processing'): ?>
  <p class="pill pill-info"><?= $e(t('Convirtiéndose con IA… Recarga la página en unos minutos.')) ?></p>
<?php elseif ($doc['status'] === 'error'): ?>
  <p class="pill pill-fail"><?= $e(t('La conversión falló: {motivo}', ['motivo' => (string) ($doc['error'] ?? '')])) ?></p>
<?php endif; ?>

<section class="panel" id="editar">
  <h2><?= $e(t('Contenido')) ?></h2>
  <?php if ($automatic): ?>
    <p class="hint"><?= $e(t('Se actualiza solo desde el sitio (versión {n}). Para cambiarlo, edita la página o el producto.', ['n' => $doc['version']])) ?></p>
    <pre class="kb-chunk"><?= $e($doc['markdown']) ?></pre>
  <?php else: ?>
  <form method="post" action="<?= $e($url($base)) ?>">
    <?= $csrfField ?>
    <div class="form-grid">
      <div class="field"><label for="kb-d-title"><?= $e(t('Título')) ?></label><input id="kb-d-title" name="title" value="<?= $e($doc['title']) ?>" maxlength="200" required></div>
      <div class="field"><label for="kb-d-col"><?= $e(t('Colección')) ?></label>
        <select id="kb-d-col" name="collection_id"><?php foreach ($collections as $c): if ($c['source'] !== null) { continue; } ?><option value="<?= (int) $c['id'] ?>"<?= $c['id'] === $doc['collection_id'] ? ' selected' : '' ?>><?= $e($c['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="kb-d-locale"><?= $e(t('Idioma')) ?></label>
        <select id="kb-d-locale" name="locale"><option value=""><?= $e(t('Cualquiera')) ?></option>
          <?php foreach (array_unique(array_values($languages + ($doc['locale'] !== '' ? ['_' => $doc['locale']] : []))) as $code): ?><option value="<?= $e($code) ?>"<?= $code === $doc['locale'] ? ' selected' : '' ?>><?= $e($code) ?></option><?php endforeach; ?>
        </select></div>
    </div>
    <div class="field"><label for="kb-d-md"><?= $e(t('Markdown')) ?></label>
      <textarea id="kb-d-md" name="markdown" rows="24" class="mono" required><?= $e($doc['markdown']) ?></textarea>
      <p class="hint"><?= $e(t('Al cambiar el texto se crea una versión nueva y se vuelve a partir en fragmentos.')) ?></p></div>
    <button class="btn" type="submit"><?= $e(t('Guardar')) ?></button>
  </form>
  <?php endif; ?>
  <div class="toolbar stack">
    <form class="inline" method="post" action="<?= $e($url($base . ($retired ? '/restore' : '/retire'))) ?>">
      <?= $csrfField ?><button class="btn btn-ghost btn-sm" type="submit"><?= $e($retired ? t('Volver a usarlo') : t('Retirar (dejar de usarlo sin borrarlo)')) ?></button>
    </form>
    <?php if (!$automatic): ?>
    <form class="inline" method="post" action="<?= $e($url($base . '/delete')) ?>" data-confirm="<?= $e(t('¿Eliminar «{nombre}»? No se puede deshacer.', ['nombre' => $doc['title']])) ?>">
      <?= $csrfField ?><button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Eliminar')) ?></button>
    </form>
    <?php endif; ?>
  </div>
</section>

<section class="panel" id="fragmentos">
  <h2><?= $e(t('Fragmentos')) ?></h2>
  <p class="muted small"><?= $e(t('Así lo verá el asistente: cada fragmento con la ruta de sus encabezados.')) ?></p>
  <?php foreach ($doc['chunks'] as $c): ?>
    <details class="kb-fragment">
      <summary><span class="mono muted">#<?= (int) $c['position'] + 1 ?></span> <?= $e($c['heading_path'] !== '' ? $c['heading_path'] : $doc['title']) ?> <span class="muted small">· <?= $e(t('≈ {n} fichas', ['n' => $c['tokens']])) ?></span></summary>
      <pre class="kb-chunk"><?= $e($c['content']) ?></pre>
    </details>
  <?php endforeach; ?>
</section>
