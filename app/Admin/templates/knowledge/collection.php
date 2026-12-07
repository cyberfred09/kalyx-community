<?php
defined('KALYX_ENTRY') || exit;
/**
 * Base de conocimiento → una colección: subir documentos (varios a la vez, por trozos),
 * escribir uno en Markdown y la lista de documentos.
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $nonce
 * @var array{client_id: string, api_key: string, app_id: string, hint: string, scope: string, mimes: list<string>, max: int}|null $drive
 * @var array{id: int, name: string, description: string, is_internal: bool, documents: int, chunks: int, source: string|null} $collection
 * @var bool $canPublishOriginal
 * @var list<string> $mediaExtensions
 * @var list<array<string, mixed>> $documents
 * @var string $status
 * @var string $q
 * @var array<string, string> $languages
 * @var int $maxMb
 * @var list<string> $extensions
 * @var array{available: bool, problem: string, connection: string, provider: string}|null $aiConvert null sin «Convertir con IA» (Community)
 * @var array{available: bool, problem: string, connection: string, provider: string} $aiImages lo mismo para las imágenes (v4, V4-d)
 */
$base = '/admin/assistants/knowledge/collections/' . $collection['id'];
$statusLabel = ['ready' => [t('Listo'), 'pill-ok'], 'processing' => [t('Procesando'), 'pill-muted'], 'error' => [t('Error'), 'pill-warn'], 'retired' => [t('Retirado'), 'pill-muted']];
$langSelect = static function (string $id, string $name, string $current) use ($e, $languages): string {
    $html = '<select id="' . $e($id) . '" name="' . $e($name) . '"><option value="">' . $e(t('Cualquiera')) . '</option>';
    foreach (array_unique(array_values($languages)) as $code) {
        $html .= '<option value="' . $e($code) . '"' . ($code === $current ? ' selected' : '') . '>' . $e($code) . '</option>';
    }
    return $html . '</select>';
};
?>
<p class="muted"><?= $collection['is_internal'] ? $e(t('Colección interna: solo la usará el asistente del panel.')) : $e(t('Colección pública: la puede usar el asistente del sitio.')) ?>
  <?= $collection['description'] !== '' ? ' · ' . $e($collection['description']) : '' ?></p>

<?php if ($collection['source'] !== null): ?>
  <p class="pill pill-info"><?= $e(t('Esta colección se llena sola con lo publicado en el sitio y se actualiza cada hora. Para cambiar un documento, cambia la página o el producto.')) ?></p>
<?php else: ?>
<section class="panel" id="subir" data-kb-upload data-start="<?= $e($url($base . '/uploads')) ?>" data-chunk-base="<?= $e($url('/admin/assistants/knowledge/uploads')) ?>" data-max="<?= (int) $maxMb * 1048576 ?>">
  <h2><?= $e(t('Subir documentos')) ?></h2>
  <p class="muted small"><?= $e(t('Markdown (preferido), texto, HTML, CSV, PDF con texto y Word (DOCX), hasta {n} MB cada uno. Se convierten a Markdown; el original solo se guarda si lo eliges abajo. Un PDF escaneado o una imagen (JPEG, PNG, WebP o GIF) no tienen texto: pásalos a texto con IA o conviértelos antes de subirlos.', ['n' => $maxMb])) ?></p>
  <div class="form-grid">
    <div class="field"><label for="kb-files"><?= $e(t('Archivos')) ?></label>
      <input id="kb-files" type="file" multiple accept="<?= $e(implode(',', array_map(static fn (string $x): string => '.' . $x, $extensions))) ?>" data-kb-files></div>
    <div class="field"><label for="kb-up-locale"><?= $e(t('Idioma')) ?></label><?= $langSelect('kb-up-locale', 'locale', '') ?></div>
    <div class="field"><label for="kb-keep"><?= $e(t('Archivo original')) ?></label>
      <select id="kb-keep" data-kb-keep aria-describedby="kb-keep-hint" data-public-ext="<?= $e(implode(',', $mediaExtensions)) ?>">
        <option value="none"><?= $e(t('No guardarlo (solo el texto)')) ?></option>
        <?php if ($canPublishOriginal): ?><option value="public"><?= $e(t('En la biblioteca de medios (enlace público)')) ?></option><?php endif; ?>
        <option value="private"><?= $e(t('Privado (solo en el panel)')) ?></option>
      </select>
      <p class="hint" id="kb-keep-hint"><?= $e($collection['is_internal']
          ? t('Colección interna: el original solo se puede guardar como privado. Lo descargan quienes gestionan la base de conocimiento.')
          : t('Con enlace público, los asistentes pueden citar el documento con su enlace (PDF, Word, Excel, CSV o texto). Privado: fuera de la web, solo lo descargan quienes gestionan la base de conocimiento.')) ?></p></div>
  </div>
  <?php if ($aiConvert !== null): /* no en Community (ADR-0059) */ ?>
  <fieldset class="fieldset" id="convertir-ia">
    <legend><?= $e(t('Convertir con IA')) ?></legend>
    <?php if ($aiConvert['available']): ?>
      <p class="hint"><?= $e(t('Para PDF escaneados o que no se leen bien y para imágenes (fotos de documentos, capturas, carteles). Usa la conexión «{conexion}» ({proveedor}): el archivo se envía a ese proveedor y la conversión gasta fichas de tu cuenta. Antes de enviar nada verás el coste estimado y tendrás que confirmarlo.', ['conexion' => $aiConvert['connection'], 'proveedor' => $aiConvert['provider']])) ?></p>
      <label class="check"><input type="checkbox" data-kb-ai> <?= $e(t('Ofrecer la conversión con IA para todos los PDF que suba (no solo los que no tienen texto)')) ?></label>
    <?php elseif ($aiImages['available']): ?>
      <p class="hint"><?= $e(t('Para imágenes (fotos de documentos, capturas, carteles). Usa la conexión «{conexion}» ({proveedor}): la imagen se envía a ese proveedor y la conversión gasta fichas de tu cuenta. Antes de enviar nada verás el coste estimado y tendrás que confirmarlo.', ['conexion' => $aiImages['connection'], 'proveedor' => $aiImages['provider']])) ?></p>
      <p class="hint"><?= $e($aiConvert['problem']) ?> <a href="<?= $e($url('/admin/ai')) ?>"><?= $e(t('Configurar la inteligencia artificial')) ?></a></p>
    <?php else: ?>
      <p class="hint"><?= $e($aiConvert['problem']) ?> <a href="<?= $e($url('/admin/ai')) ?>"><?= $e(t('Configurar la inteligencia artificial')) ?></a></p>
    <?php endif; ?>
    <p class="hint"><?= $e(t('¿Prefieres no usar IA? Herramientas gratuitas para convertir antes de subir: OCRmyPDF (añade texto a los escaneados), Docling o MarkItDown (a Markdown). Detalles en la documentación, docs/conversion-de-documentos.md.')) ?></p>
  </fieldset>
  <?php endif; ?>
  <div class="kb-drop" data-kb-drop><?= $e(t('…o arrastra los archivos aquí')) ?></div>
  <ul class="kb-queue" data-kb-queue></ul>
</section>
<?php if ($drive !== null): ?>
<section class="panel" id="drive" data-kb-drive data-import="<?= $e($url($base . '/drive')) ?>" data-client="<?= $e($drive['client_id']) ?>"
  data-key="<?= $e($drive['api_key']) ?>" data-app="<?= $e($drive['app_id']) ?>" data-hint="<?= $e($drive['hint']) ?>" data-scope="<?= $e($drive['scope']) ?>"
  data-mimes="<?= $e(implode(',', $drive['mimes'])) ?>" data-max="<?= (int) $drive['max'] ?>">
  <h2><?= $e(t('Importar de Google Drive')) ?></h2>
  <p class="muted small"><?= $e(t('Elige documentos de Google, hojas de cálculo, presentaciones, PDF o Word de tu Drive (hasta {n} a la vez). KALYX solo ve los archivos que elijas y los actualiza cada día si cambian. Usa la cuenta conectada: {cuenta}.', ['n' => $drive['max'], 'cuenta' => $drive['hint']])) ?></p>
  <div class="form-grid">
    <div class="field"><label for="kb-drive-locale"><?= $e(t('Idioma')) ?></label><?= $langSelect('kb-drive-locale', 'drive_locale', '') ?></div>
  </div>
  <p><button class="btn" type="button" data-kb-drive-open><?= $e(t('Elegir de Google Drive')) ?></button></p>
  <ul class="kb-queue" data-kb-drive-results aria-live="polite"></ul>
</section>
<?php endif; ?>
<?php endif; ?>

<section class="panel">
  <h2><?= $e(t('Documentos')) ?> <span class="muted small"><?= (int) $collection['documents'] ?> · <?= $e(t('{n} fragmentos', ['n' => $collection['chunks']])) ?></span></h2>
  <form method="get" action="<?= $e($url($base)) ?>" class="toolbar">
    <input name="q" value="<?= $e($q) ?>" placeholder="<?= $e(t('Buscar por título')) ?>" maxlength="100">
    <select name="estado"><option value=""><?= $e(t('Todos')) ?></option>
      <?php foreach ($statusLabel as $k => [$label]): ?><option value="<?= $e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
    </select>
    <button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Filtrar')) ?></button>
  </form>
  <?php if ($documents === []): ?>
    <p class="muted"><?= $e(t('No hay documentos.')) ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th><?= $e(t('Título')) ?></th><th><?= $e(t('Formato')) ?></th><th><?= $e(t('Idioma')) ?></th><th><?= $e(t('Fragmentos')) ?></th><th><?= $e(t('Versión')) ?></th><th><?= $e(t('Estado')) ?></th><th><?= $e(t('Actualizado')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($documents as $d): [$sl, $sc] = $statusLabel[$d['status']] ?? [$d['status'], 'pill-muted']; ?>
          <tr>
            <td><a href="<?= $e($url('/admin/assistants/knowledge/documents/' . $d['id'])) ?>"><?= $e($d['title']) ?></a>
              <?php if ($d['original_name'] !== ''): ?><div class="muted small mono"><?= $e($d['original_name']) ?></div><?php endif; ?></td>
            <td class="mono"><?= $e($d['format']) ?></td>
            <td><?= $e($d['locale'] !== '' ? $d['locale'] : '—') ?></td>
            <td><?= (int) $d['chunk_count'] ?></td>
            <td><?= (int) $d['version'] ?></td>
            <td><span class="pill <?= $e($sc) ?>"><?= $e($sl) ?></span></td>
            <td class="small"><?= $e(substr((string) $d['updated_at'], 0, 16)) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<?php if ($collection['source'] === null): ?>
<section class="panel narrow" id="escribir">
  <h2><?= $e(t('Escribir un documento')) ?></h2>
  <form method="post" action="<?= $e($url($base . '/text')) ?>">
    <?= $csrfField ?>
    <div class="form-grid">
      <div class="field"><label for="kb-title"><?= $e(t('Título')) ?></label><input id="kb-title" name="title" maxlength="200" placeholder="<?= $e(t('Si lo dejas vacío, el primer encabezado')) ?>"></div>
      <div class="field"><label for="kb-locale"><?= $e(t('Idioma')) ?></label><?= $langSelect('kb-locale', 'locale', '') ?></div>
    </div>
    <div class="field"><label for="kb-md"><?= $e(t('Contenido (Markdown)')) ?></label>
      <textarea id="kb-md" name="markdown" rows="14" required class="mono" placeholder="<?= $e(t('Escribe aquí en Markdown…')) ?>"></textarea>
      <p class="hint"><?= $e(t('Usa encabezados (#, ##, ###) para separar los temas: cada sección es un fragmento que el asistente puede citar.')) ?></p></div>
    <button class="btn" type="submit"><?= $e(t('Añadir documento')) ?></button>
  </form>
</section>
<?php endif; ?>

<section class="panel narrow" id="ajustes">
  <h2><?= $e(t('Ajustes de la colección')) ?></h2>
  <form method="post" action="<?= $e($url($base)) ?>">
    <?= $csrfField ?>
    <div class="field"><label for="kb-c-name"><?= $e(t('Nombre')) ?></label><input id="kb-c-name" name="name" value="<?= $e($collection['name']) ?>" maxlength="120" required></div>
    <div class="field"><label for="kb-c-desc"><?= $e(t('Descripción')) ?></label><input id="kb-c-desc" name="description" value="<?= $e($collection['description']) ?>" maxlength="500"></div>
    <label class="check"><input type="checkbox" name="is_internal" value="1"<?= $collection['is_internal'] ? ' checked' : '' ?>> <?= $e(t('Interna: solo para el asistente del panel, nunca para el del sitio público')) ?></label>
    <button class="btn" type="submit"><?= $e(t('Guardar')) ?></button>
  </form>
  <form class="inline" method="post" action="<?= $e($url($base . '/delete')) ?>" data-confirm="<?= $e(t('¿Eliminar la colección «{nombre}» con sus {n} documentos? No se puede deshacer.', ['nombre' => $collection['name'], 'n' => $collection['documents']])) ?>">
    <?= $csrfField ?><button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Eliminar la colección')) ?></button>
  </form>
</section>
<script type="application/json" id="k-i18n"><?= \Kalyx\Core\Security\Escaper::js(\Kalyx\Core\I18n\Translator::current()->scriptCatalog(['public/assets/js/knowledge-upload.js', 'public/assets/js/knowledge-drive.js'])) ?></script>
<script type="module" src="<?= $e($url('/assets/js/knowledge-upload.js')) ?>" nonce="<?= $e($nonce) ?>"></script>
<?php if ($drive !== null): ?><script type="module" src="<?= $e($url('/assets/js/knowledge-drive.js')) ?>" nonce="<?= $e($nonce) ?>"></script><?php endif; ?>
