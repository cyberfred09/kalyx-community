<?php
defined('KALYX_ENTRY') || exit;
/**
 * Biblioteca de medios (L3a).
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $nonce
 * @var list<array<string, mixed>> $items
 * @var array<int, int> $usage
 * @var int $total
 * @var int $page
 * @var int $pages
 * @var array{q: string, kind: string} $filters
 * @var array<string, string> $kinds
 * @var int $maxMb
 * @var int $videoMb
 * @var int $documentMb
 */
$thumb = static function (array $m) use ($url): ?string {
    // El mayor derivado WebP de hasta 640 px; si no hay, el más pequeño.
    $webp = array_values(array_filter($m['variants'], static fn (array $v): bool => ($v['type'] ?? 'webp') === 'webp'));
    usort($webp, static fn (array $a, array $b): int => $a['w'] <=> $b['w']);
    $best = $webp[0] ?? null;
    foreach ($webp as $v) {
        if ($v['w'] <= 640) {
            $best = $v;
        }
    }
    return $best ? $url('/media/' . $best['path']) : null;
};
$size = static fn (int $bytes): string => $bytes >= 1048576 ? number_format($bytes / 1048576, 1, ',', '.') . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
$query = static fn (array $extra): string => http_build_query(array_filter($extra + $filters, static fn ($v): bool => $v !== '' && $v !== 1));
?>
<p class="muted"><?= $e(t('Imágenes, vídeos y documentos para tus páginas. Las imágenes se convierten a formatos web optimizados y se les quitan los datos ocultos (como la ubicación GPS de las fotos). Los documentos tienen un enlace público para usarlo en botones, menús y textos.')) ?></p>

<section class="panel">
  <h2><?= $e(t('Subir archivos')) ?></h2>
  <form id="media-upload" class="media-drop" method="post" action="<?= $e($url('/admin/media')) ?>" enctype="multipart/form-data"
        data-video="<?= $e($url('/admin/media/uploads')) ?>" data-video-max="<?= $e($videoMb * 1048576) ?>" data-image-max="<?= $e($maxMb * 1048576) ?>" data-document-max="<?= $e($documentMb * 1048576) ?>">
    <?= $csrfField ?>
    <p class="media-drop-text"><strong><?= $e(t('Arrastra aquí tus imágenes, vídeos o documentos')) ?></strong> <?= $e(t('o elígelos:')) ?></p>
    <input type="file" name="file[]" id="media-file" multiple accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/webm,.pdf,.docx,.xlsx,.pptx,.odt,.ods,.odp,.csv,.txt" required>
    <p class="hint"><?= $e(t('Imágenes JPEG, PNG, WebP o GIF (también animados), hasta {mb} MB y 8000 px por lado. Vídeos MP4 (H.264) o WebM hasta {video} MB. Documentos PDF, Word, Excel, PowerPoint, OpenDocument, CSV o texto hasta {doc} MB. Vídeos y documentos necesitan JavaScript: se suben por partes.', ['mb' => $maxMb, 'video' => $videoMb, 'doc' => $documentMb])) ?></p>
    <button class="btn" type="submit"><?= $e(t('Subir')) ?></button>
    <ul class="media-progress" id="media-progress" aria-live="polite"></ul>
  </form>
</section>

<section class="panel">
  <form class="toolbar" method="get" action="<?= $e($url('/admin/media')) ?>" role="search">
    <div class="filters">
      <label class="sr-only" for="q"><?= $e(t('Buscar')) ?></label>
      <input id="q" name="q" type="search" value="<?= $e($filters['q']) ?>" placeholder="<?= $e(t('Buscar por nombre o texto alternativo')) ?>" maxlength="100">
      <label class="sr-only" for="kind"><?= $e(t('Tipo')) ?></label>
      <select id="kind" name="kind">
        <?php foreach ($kinds as $value => $label): ?>
          <option value="<?= $e($value) ?>"<?= $filters['kind'] === $value ? ' selected' : '' ?>><?= $e($label) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-ghost" type="submit"><?= $e(t('Filtrar')) ?></button>
    </div>
    <span class="muted small"><?= $e(t('{n, plural, one {1 archivo} other {{n} archivos}}', ['n' => $total])) ?></span>
  </form>

  <?php if ($items === []): ?>
    <p class="muted"><?= $e($filters['q'] !== '' || $filters['kind'] !== '' ? t('No hay archivos que coincidan con la búsqueda.') : t('No hay archivos todavía: sube el primero.')) ?></p>
  <?php else: ?>
    <ul class="media-grid">
      <?php foreach ($items as $m): $src = $thumb($m); $uses = $usage[$m['id']] ?? 0; ?>
        <li class="media-card">
          <a href="<?= $e($url('/admin/media/' . $m['id'] . '/edit')) ?>">
            <span class="media-thumb"><?php if ($src): ?><img src="<?= $e($src) ?>" alt="" loading="lazy" width="320" height="240"><?php endif; ?>
              <?php if ($m['kind'] === 'video'): ?><span class="media-video-icon" aria-hidden="true">▶</span><?php endif; ?>
              <?php if ($m['kind'] === 'document'): ?><span class="media-doc-icon" aria-hidden="true"><?= $e(strtoupper((string) pathinfo((string) ($m['variants'][0]['path'] ?? ''), PATHINFO_EXTENSION))) ?></span><?php endif; ?>
              <?php if ($m['kind'] !== 'image'): ?><span class="pill"><?= $e(['gif' => 'GIF', 'video' => t('Vídeo'), 'document' => t('Documento')][$m['kind']] ?? $m['kind']) ?></span><?php endif; ?></span>
            <span class="media-name"><?= $e($m['original_name'] !== '' ? $m['original_name'] : t('Archivo #{id}', ['id' => $m['id']])) ?></span>
          </a>
          <span class="media-meta small muted"><?= $e($m['kind'] === 'document' ? '' : $m['width'] . '×' . $m['height'] . ' · ') ?><?= $e($size($m['bytes'])) ?>
            · <?= $e($uses > 0 ? t('en uso ({n})', ['n' => $uses]) : t('sin usar')) ?><?php if ($m['alt'] === '' && in_array($m['kind'], ['image', 'gif'], true)): ?> · <span class="warn-text"><?= $e(t('sin texto alternativo')) ?></span><?php endif; ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($pages > 1): ?>
      <nav class="pager" aria-label="<?= $e(t('Páginas')) ?>">
        <?php if ($page > 1): ?><a href="<?= $e($url('/admin/media') . '?' . $query(['page' => $page - 1])) ?>"><?= $e(t('← Anterior')) ?></a><?php endif; ?>
        <span><?= $e(t('Página {n} de {total}', ['n' => $page, 'total' => $pages])) ?></span>
        <?php if ($page < $pages): ?><a href="<?= $e($url('/admin/media') . '?' . $query(['page' => $page + 1])) ?>"><?= $e(t('Siguiente →')) ?></a><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</section>
<script type="application/json" id="k-i18n"><?= \Kalyx\Core\Security\Escaper::js(\Kalyx\Core\I18n\Translator::current()->scriptCatalog(['public/assets/js/media-library.js'])) ?></script>
<script type="module" src="<?= $e($url('/assets/js/media-library.js')) ?>" nonce="<?= $e($nonce) ?>"></script>
