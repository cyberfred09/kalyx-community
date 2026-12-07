<?php
defined('KALYX_ENTRY') || exit;
/**
 * Ficha de un medio (L3a; documentos en V3-b2): vista previa, enlace público de los documentos,
 * texto alternativo, título, usos y borrado.
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array<string, mixed> $media
 * @var list<array{type: string, id: int, title: string, state: string, blocking: bool}> $usages
 * @var bool $canDelete
 * @var array{available: bool, provider: string, connection: string, cost: array{0: float, 1: float}|null}|null $altAi (v4, V4-d)
 * @var string $nonce
 */
$preview = null;
foreach ($media['variants'] as $v) {
    if ($media['kind'] === 'gif' ? ($v['type'] ?? '') === 'gif' : (($v['type'] ?? 'webp') === 'webp' && $v['w'] <= 1024 && ($preview === null || $v['w'] > $preview['w']))) {
        $preview = $v;
    }
}
$blocking = array_filter($usages, static fn (array $u): bool => $u['blocking']);
$size = static fn (int $bytes): string => $bytes >= 1048576 ? number_format($bytes / 1048576, 1, ',', '.') . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
?>
<p><a href="<?= $e($url('/admin/media')) ?>"><?= $e(t('← Biblioteca de medios')) ?></a></p>

<div class="media-edit">
  <figure class="media-preview">
    <?php if ($media['kind'] === 'video' && ($v = $media['variants'][0] ?? null)): ?>
      <video controls preload="metadata" width="<?= $e($media['width']) ?>" height="<?= $e($media['height']) ?>"><source src="<?= $e($url('/media/' . $v['path'])) ?>" type="<?= $e($media['mime']) ?>"></video>
    <?php elseif ($media['kind'] === 'document' && ($v = $media['variants'][0] ?? null)): ?>
      <a class="media-thumb" href="<?= $e($url('/media/' . $v['path'])) ?>" target="_blank" rel="noopener"><span class="media-doc-icon"><?= $e(strtoupper((string) ($v['type'] ?? ''))) ?></span></a>
    <?php elseif ($preview): ?><img src="<?= $e($url('/media/' . $preview['path'])) ?>" alt="<?= $e($media['alt']) ?>" width="<?= $e($preview['w']) ?>" height="<?= $e($preview['h']) ?>"><?php endif; ?>
    <figcaption class="small muted">
      <?= $e(['gif' => t('GIF animado'), 'video' => t('Vídeo'), 'image' => t('Imagen'), 'document' => t('Documento')][$media['kind']] ?? $media['kind']) ?> · <?= $e($media['kind'] === 'document' ? $media['mime'] : $media['width'] . '×' . $media['height'] . ' px') ?> · <?= $e($size($media['bytes'])) ?>
      <?php if ($media['duration_ms']): ?>· <?= $e(gmdate($media['duration_ms'] >= 3600000 ? 'H:i:s' : 'i:s', intdiv((int) $media['duration_ms'], 1000))) ?><?php endif; ?>
      · <?= $e(t('subida el {fecha}', ['fecha' => tdate((string) $media['created_at'])])) ?>
      <?php if (in_array($media['kind'], ['image', 'gif'], true)): ?><br><?= $e(t('Tamaños generados: {lista}', ['lista' => implode(', ', array_map(static fn (array $v): string => ($v['type'] ?? 'webp') === 'gif' ? t('GIF original') : $v['w'] . ' px', $media['variants']))])) ?><?php endif; ?>
    </figcaption>
  </figure>

  <div class="stack">
    <?php if ($media['kind'] === 'document' && ($v = $media['variants'][0] ?? null)): ?>
      <section class="panel">
        <h2><?= $e(t('Enlace público')) ?></h2>
        <p class="media-doc-link"><label class="sr-only" for="doc-link"><?= $e(t('Enlace público')) ?></label>
          <input id="doc-link" readonly value="<?= $e($url('/media/' . $v['path'])) ?>">
          <a class="btn btn-ghost" href="<?= $e($url('/media/' . $v['path'])) ?>" target="_blank" rel="noopener"><?= $e(t('Abrir')) ?></a></p>
        <p class="hint"><?= $e($v['type'] === 'pdf' ? t('Cualquiera con el enlace puede verlo: los PDF se abren en el navegador. Úsalo en botones, menús o textos.') : t('Cualquiera con el enlace puede descargarlo. Úsalo en botones, menús o textos.')) ?>
          <?= $e(t('Los enlaces escritos en las páginas no cuentan en «Dónde se usa»: si lo eliminas, dejarán de funcionar.')) ?></p>
      </section>
    <?php endif; ?>
    <section class="panel">
      <h2><?= $e(t('Datos')) ?></h2>
      <form method="post" action="<?= $e($url('/admin/media/' . $media['id'])) ?>" data-busy="<?= $e(t('Guardando…')) ?>">
        <?= $csrfField ?>
        <?php if ($media['kind'] === 'document'): ?><input type="hidden" name="alt" value=""><?php else: ?>
        <div class="field">
          <label for="alt"><?= $e(t('Texto alternativo')) ?></label>
          <textarea id="alt" name="alt" rows="2" maxlength="300" aria-describedby="alt-hint"><?= $e($media['alt']) ?></textarea>
          <p class="hint" id="alt-hint"><?= $e(t('Describe la imagen para quien no puede verla (lectores de pantalla, buscadores). Se usa en todas las páginas salvo que el widget indique otro.')) ?></p>
          <?php if ($altAi !== null && $altAi['available']): ?>
            <p class="media-alt-ai" data-alt-ai="<?= $e($url('/admin/media/' . $media['id'] . '/alt-ai')) ?>">
              <button class="btn btn-sm btn-ghost" type="button" data-alt-ai-run><?= $e(t('Sugerir con IA')) ?></button>
              <span class="hint" data-alt-ai-status aria-live="polite"><?= $e(t('Envía la imagen a {proveedor} («{conexion}»): {coste}. La sugerencia no se guarda hasta que pulses «Guardar».', [
                  'proveedor' => $altAi['provider'], 'conexion' => $altAi['connection'],
                  'coste' => $altAi['cost'] !== null ? t('menos de {n} $', ['n' => number_format(max(0.001, $altAi['cost'][1]), 3, ',', '')]) : t('coste según tu proveedor')])) ?></span>
            </p>
          <?php endif; ?>
        </div>
        <?php endif; ?>
        <div class="field">
          <label for="title"><?= $e(t('Título (solo para el panel)')) ?></label>
          <input id="title" name="title" maxlength="200" value="<?= $e($media['title']) ?>">
        </div>
        <p class="small muted"><?= $e(t('Nombre original: {nombre}', ['nombre' => $media['original_name'] !== '' ? $media['original_name'] : '—'])) ?></p>
        <button class="btn" type="submit"><?= $e(t('Guardar')) ?></button>
      </form>
    </section>

    <section class="panel">
      <h2><?= $e(t('Dónde se usa')) ?></h2>
      <?php if ($usages === []): ?>
        <p class="muted"><?= $e(t('En ninguna página ni parte.')) ?></p>
      <?php else: ?>
        <ul>
          <?php foreach ($usages as $u): ?>
            <li>
              <?php if ($u['type'] === 'page'): ?>
                <?= $e(t('Página')) ?> <a href="<?= $e($url('/admin/pages/' . $u['id'] . '/edit')) ?>"><?= $e($u['title']) ?></a> <span class="muted small">(<?= $e($u['state']) ?>)</span>
              <?php elseif ($u['type'] === 'product'): ?>
                <?= $e(t('Producto')) ?> <a href="<?= $e($url('/admin/catalog/products/' . $u['id'] . '/edit')) ?>"><?= $e($u['title']) ?></a>
              <?php elseif ($u['type'] === 'blog' || $u['type'] === 'news'): ?>
                <?= $e($u['type'] === 'news' ? t('Noticia') : t('Entrada')) ?> <a href="<?= $e($url('/admin/' . $u['type'] . '/' . $u['id'] . '/edit')) ?>"><?= $e($u['title']) ?></a> <span class="muted small">(<?= $e(t($u['state'])) ?>)</span>
              <?php elseif ($u['type'] === 'knowledge'): ?>
                <?= $e(t('Original del documento de conocimiento')) ?> <a href="<?= $e($url('/admin/assistants/knowledge/documents/' . $u['id'])) ?>"><?= $e($u['title']) ?></a>
              <?php else: ?>
                <?= $e(t('Parte')) ?> <a href="<?= $e($url('/admin/layout/parts/' . $u['id'] . '/edit')) ?>"><?= $e($u['title']) ?></a>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <?php if ($canDelete): ?>
      <section class="panel">
        <h2><?= $e(t('Eliminar')) ?></h2>
        <?php if ($blocking !== []): ?>
          <p class="muted"><?= $e(t('No se puede eliminar mientras se use en el borrador o la versión publicada de una página, o en una parte. Quítalo de allí primero.')) ?></p>
        <?php else: ?>
          <?php if ($usages !== []): ?><p class="muted small"><?= $e(t('Solo aparece en revisiones antiguas: si lo eliminas, esas revisiones se verán sin él.')) ?></p><?php endif; ?>
          <form method="post" action="<?= $e($url('/admin/media/' . $media['id'] . '/delete')) ?>" data-confirm="<?= $e(t('¿Eliminar este archivo? No se puede deshacer.')) ?>">
            <?= $csrfField ?><button class="btn btn-danger" type="submit"><?= $e(t('Eliminar archivo')) ?></button>
          </form>
        <?php endif; ?>
      </section>
    <?php endif; ?>
  </div>
</div>
<?php if ($altAi !== null && $altAi['available']): ?>
<script type="application/json" id="k-i18n"><?= \Kalyx\Core\Security\Escaper::js(\Kalyx\Core\I18n\Translator::current()->scriptCatalog(['public/assets/js/media-alt-ai.js'])) ?></script>
<script type="module" src="<?= $e($url('/assets/js/media-alt-ai.js')) ?>" nonce="<?= $e($nonce) ?>"></script>
<?php endif; ?>
