<?php
defined('KALYX_ENTRY') || exit;
/**
 * Asistentes → Base de conocimiento (v3, V3-b): colecciones y «Probar búsqueda».
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var list<array{id: int, slug: string, name: string, description: string, is_internal: bool, documents: int, chunks: int}> $collections
 * @var string $q
 * @var int|null $scope
 * @var array{terms: list<string>, results: list<array<string, mixed>>}|null $search
 * @var float $relevant
 * @var array<string, array{name: string, collection: int|null, available: bool}> $sources
 * @var array{available: bool, connection: string, model: string, chunks: int, done: int, pending: int, min_similarity: float, sql: bool, unsupported: array{name: string, provider: string}|null} $embeddings
 */
$names = array_column($collections, 'name', 'id');
?>
<p class="muted"><?= $e(t('Los documentos con los que responderán los asistentes de IA. Se guardan en Markdown y se parten en fragmentos por encabezados: un documento bien titulado da mejores respuestas. Los asistentes solo responden con lo que encuentran aquí.')) ?></p>
<p><a href="#probar"><?= $e(t('Probar búsqueda')) ?></a> · <a href="#fuentes"><?= $e(t('Fuentes automáticas')) ?></a> · <a href="#significado"><?= $e(t('Búsqueda por significado')) ?></a></p>

<section class="panel">
  <h2><?= $e(t('Colecciones')) ?></h2>
  <?php if ($collections === []): ?>
    <p class="muted"><?= $e(t('Aún no hay colecciones. Crea una (por ejemplo «Atención al cliente» o «Procedimientos internos») y añade documentos.')) ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th><?= $e(t('Colección')) ?></th><th><?= $e(t('Uso')) ?></th><th><?= $e(t('Documentos')) ?></th><th><?= $e(t('Fragmentos')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($collections as $c): ?>
          <tr>
            <td><a href="<?= $e($url('/admin/assistants/knowledge/collections/' . $c['id'])) ?>"><?= $e($c['name']) ?></a>
              <?php if ($c['description'] !== ''): ?><div class="muted small"><?= $e($c['description']) ?></div><?php endif; ?></td>
            <td><?= $c['is_internal'] ? '<span class="pill pill-warn">' . $e(t('Interna')) . '</span>' : '<span class="pill pill-muted">' . $e(t('Pública')) . '</span>' ?></td>
            <td><?= (int) $c['documents'] ?></td>
            <td><?= (int) $c['chunks'] ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<section class="panel" id="probar">
  <h2><?= $e(t('Probar búsqueda')) ?></h2>
  <p class="muted small"><?= $e(t('Escribe una pregunta como la haría un cliente para ver qué fragmentos encontraría el asistente. Por debajo de la relevancia mínima, el asistente dirá que no lo sabe en lugar de inventar.')) ?></p>
  <form method="get" action="<?= $e($url('/admin/assistants/knowledge')) ?>#probar" class="form-grid">
    <div class="field"><label for="kb-q"><?= $e(t('Pregunta')) ?></label><input id="kb-q" name="q" value="<?= $e($q) ?>" maxlength="300" required></div>
    <div class="field"><label for="kb-c"><?= $e(t('Colección')) ?></label>
      <select id="kb-c" name="c"><option value=""><?= $e(t('Todas')) ?></option>
        <?php foreach ($collections as $c): ?><option value="<?= (int) $c['id'] ?>"<?= $scope === $c['id'] ? ' selected' : '' ?>><?= $e($c['name']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="field"><button class="btn" type="submit"><?= $e(t('Buscar')) ?></button></div>
  </form>
  <?php if ($search !== null): ?>
    <p class="muted small"><?= $e(t('Términos buscados')) ?>: <?= $search['terms'] === [] ? '—' : $e(implode(' · ', $search['terms'])) ?>
      · <?= $e($search['semantic'] ? t('con búsqueda por significado') : t('solo texto completo')) ?></p>
    <?php if ($search['error'] !== null): ?><p class="pill pill-warn"><?= $e(t('La búsqueda por significado falló ({motivo}): resultados solo por texto.', ['motivo' => $search['error']])) ?></p><?php endif; ?>
    <?php if ($search['results'] === []): ?>
      <p><?= $e(t('Nada encontrado: con esta pregunta el asistente respondería que no tiene esa información.')) ?></p>
    <?php else: ?>
      <?php foreach ($search['results'] as $r): ?>
        <article class="panel">
          <h3><a href="<?= $e($url('/admin/assistants/knowledge/documents/' . $r['document_id'])) ?>"><?= $e($r['title']) ?></a>
            <?php if ($r['heading_path'] !== ''): ?><span class="muted small">› <?= $e($r['heading_path']) ?></span><?php endif; ?></h3>
          <p class="small">
            <span class="pill <?= $r['relevant'] ? 'pill-ok' : 'pill-muted' ?>"><?= $e($r['relevant'] ? t('Relevante') : t('Poco relevante')) ?></span>
            <span class="muted"><?= $e(t('Puntuación {n}', ['n' => number_format((float) $r['score'], 2)])) ?>
              (<?= $e(t('texto {n}', ['n' => number_format((float) $r['text_score'], 2)])) ?><?= $r['similarity'] !== null ? $e(' · ' . t('significado {n}', ['n' => number_format((float) $r['similarity'], 2)])) : '' ?>)
              · <?= $e($names[$r['collection_id']] ?? '') ?></span>
          </p>
          <?php if ($r['source_url'] !== null): ?><p class="small"><?= $e(t('Enlace que citará el asistente:')) ?> <a href="<?= $e($url($r['source_url'])) ?>" target="_blank" rel="noopener"><?= $e($r['source_url']) ?></a></p><?php endif; ?>
          <pre class="kb-chunk"><?= $e(mb_strimwidth((string) $r['content'], 0, 900, '…')) ?></pre>
        </article>
      <?php endforeach; ?>
    <?php endif; ?>
  <?php endif; ?>
</section>

<section class="panel narrow" id="fuentes">
  <h2><?= $e(t('Fuentes automáticas')) ?></h2>
  <p class="muted small"><?= $e(t('Colecciones que se llenan solas con lo publicado: el texto de las páginas (sin las reservadas ni las ocultas a buscadores) y el catálogo (productos con precios y disponibilidad, categorías y planes). Se actualizan cada hora; los documentos no se editan a mano.')) ?></p>
  <ul class="plain">
    <?php foreach ($sources as $key => $s): ?>
      <li><strong><?= $e($s['name']) ?></strong> —
        <?php if ($s['collection'] !== null): ?>
          <span class="pill pill-ok"><?= $e(t('Activada')) ?></span> <a href="<?= $e($url('/admin/assistants/knowledge/collections/' . $s['collection'])) ?>"><?= $e(t('Ver documentos')) ?></a>
        <?php elseif (!$s['available']): ?>
          <span class="muted"><?= $e(t('Activa antes el módulo de catálogo.')) ?></span>
        <?php else: ?>
          <form class="inline" method="post" action="<?= $e($url('/admin/assistants/knowledge/sources/' . $key . '/enable')) ?>"><?= $csrfField ?><button class="btn btn-sm" type="submit"><?= $e(t('Activar')) ?></button></form>
        <?php endif; ?></li>
    <?php endforeach; ?>
  </ul>
  <?php if (array_filter(array_column($sources, 'collection')) !== []): ?>
    <form method="post" action="<?= $e($url('/admin/assistants/knowledge/sources/sync')) ?>"><?= $csrfField ?><button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Sincronizar ahora')) ?></button></form>
    <p class="hint"><?= $e(t('Para desactivar una fuente, elimina su colección.')) ?></p>
  <?php endif; ?>
</section>

<section class="panel narrow" id="significado">
  <h2><?= $e(t('Búsqueda por significado')) ?></h2>
  <p class="muted small"><?= $e(t('Opcional. Encuentra respuestas aunque la pregunta no use las mismas palabras que el documento («¿cuánto tarda el envío?» → «plazos de entrega»). Cada fragmento y cada pregunta se convierten en un vector con un modelo de embeddings.')) ?></p>
  <?php if (!$embeddings['available'] && $embeddings['unsupported'] !== null): ?>
    <p class="pill pill-warn"><?= $e(t('El uso está asignado a «{conexion}» ({proveedor}), que no ofrece embeddings.', ['conexion' => $embeddings['unsupported']['name'], 'proveedor' => $embeddings['unsupported']['provider']])) ?></p>
    <p><?= $e(t('Crea una conexión de OpenAI u Ollama y marca en ella «Búsqueda por significado (embeddings)».')) ?> <a href="<?= $e($url('/admin/ai')) ?>"><?= $e(t('Configurar la inteligencia artificial')) ?></a></p>
  <?php elseif (!$embeddings['available']): ?>
    <p><?= $e(t('Desactivada: asigna una conexión de OpenAI u Ollama al uso «Búsqueda por significado (embeddings)».')) ?> <a href="<?= $e($url('/admin/ai')) ?>"><?= $e(t('Configurar la inteligencia artificial')) ?></a></p>
  <?php else: ?>
    <p><?= $e(t('Conexión «{conexion}», modelo {modelo}. Vectores: {hechos} de {total}.', ['conexion' => $embeddings['connection'], 'modelo' => $embeddings['model'], 'hechos' => $embeddings['done'], 'total' => $embeddings['chunks']])) ?>
      <span class="muted small"><?= $e($embeddings['sql'] ? t('Búsqueda con pgvector.') : t('Búsqueda en PHP (sin pgvector).')) ?></span></p>
    <?php if ($embeddings['pending'] > 0): ?>
      <form method="post" action="<?= $e($url('/admin/assistants/knowledge/embeddings/run')) ?>" data-busy="<?= $e(t('Calculando…')) ?>"><?= $csrfField ?>
        <button class="btn btn-sm" type="submit"><?= $e(t('Calcular ahora ({n} pendientes)', ['n' => $embeddings['pending']])) ?></button></form>
      <p class="hint"><?= $e(t('Si no, se calculan solos cada 15 minutos. Cada lote cuenta en el consumo del uso.')) ?></p>
    <?php endif; ?>
  <?php endif; ?>
  <form method="post" action="<?= $e($url('/admin/assistants/knowledge/embeddings/settings')) ?>" class="form-grid"><?= $csrfField ?>
    <div class="field"><label for="kb-sim"><?= $e(t('Similitud mínima para considerar relevante un fragmento')) ?></label>
      <input id="kb-sim" name="min_similarity" inputmode="decimal" value="<?= $e(number_format($embeddings['min_similarity'], 2, ',', '')) ?>" aria-describedby="kb-sim-hint">
      <p class="hint" id="kb-sim-hint"><?= $e(t('Entre 0,10 y 0,95. Usa «Probar búsqueda» para calibrarla: más alta, menos respuestas pero más seguras.')) ?></p></div>
    <div class="field"><button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Guardar')) ?></button></div>
  </form>
</section>

<section class="panel narrow" id="nueva">
  <h2><?= $e(t('Nueva colección')) ?></h2>
  <form method="post" action="<?= $e($url('/admin/assistants/knowledge/collections')) ?>">
    <?= $csrfField ?>
    <div class="field"><label for="kb-name"><?= $e(t('Nombre')) ?></label><input id="kb-name" name="name" maxlength="120" required></div>
    <div class="field"><label for="kb-desc"><?= $e(t('Descripción')) ?></label><input id="kb-desc" name="description" maxlength="500"></div>
    <label class="check"><input type="checkbox" name="is_internal" value="1"> <?= $e(t('Interna: solo para el asistente del panel, nunca para el del sitio público')) ?></label>
    <button class="btn" type="submit"><?= $e(t('Crear colección')) ?></button>
  </form>
</section>

