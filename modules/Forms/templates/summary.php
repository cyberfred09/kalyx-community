<?php
defined('KALYX_ENTRY') || exit;
/**
 * Resumen de las respuestas por campo (F8). Barras horizontales de una sola serie (un color,
 * sin leyenda) con el número y el porcentaje escritos al lado: el dato no depende del color.
 * Las barras son SVG con atributos (la CSP no admite style="").
 *
 * @var callable $e
 * @var callable $url
 * @var array<string, mixed> $form
 * @var array{status: string, from: string, to: string, q: string} $filters
 * @var int $total
 * @var list<array<string, mixed>> $summaries
 */
$num = static fn (?float $v, int $d = 1): string => $v === null ? '—' : number_format($v, $d, ',', '.');
$pct = static fn (int $n, int $of): float => $of > 0 ? $n * 100 / $of : 0.0;
$bar = static fn (float $p): string => '<svg class="sum-bar" viewBox="0 0 100 8" preserveAspectRatio="none" aria-hidden="true"><rect class="sum-track" width="100" height="8"/>'
    . '<rect class="sum-fill" width="' . round(max(0, min(100, $p)), 2) . '" height="8"/></svg>';
$query = http_build_query(array_filter($filters));
$states = ['new' => t('Nuevas'), 'read' => t('Leídas'), 'archived' => t('Archivadas')];
?>
<p><a href="<?= $e($url('/admin/forms')) ?>"><?= $e(t('← Formularios')) ?></a> · <a href="<?= $e($url('/admin/forms/' . $form['id'] . '/responses') . ($query ? '?' . $query : '')) ?>"><?= $e(t('Ver las respuestas')) ?></a></p>
<section class="panel">
  <form class="toolbar" method="get" action="<?= $e($url('/admin/forms/' . $form['id'] . '/summary')) ?>">
    <div class="filters">
      <label class="sr-only" for="s-st"><?= $e(t('Estado')) ?></label>
      <select id="s-st" name="status"><option value=""><?= $e(t('Todas')) ?></option>
        <?php foreach ($states as $k => $l): ?><option value="<?= $e($k) ?>"<?= $filters['status'] === $k ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select>
      <label class="small muted" for="s-from"><?= $e(t('Desde')) ?></label><input id="s-from" type="date" name="from" value="<?= $e($filters['from']) ?>">
      <label class="small muted" for="s-to"><?= $e(t('Hasta')) ?></label><input id="s-to" type="date" name="to" value="<?= $e($filters['to']) ?>">
      <button class="btn btn-ghost" type="submit"><?= $e(t('Filtrar')) ?></button>
    </div>
    <span class="muted small"><?= $e(t('{n, plural, one {1 respuesta} other {{n} respuestas}}', ['n' => $total])) ?></span>
  </form>
</section>

<?php if ($total === 0): ?>
  <section class="panel"><p class="muted"><?= $e(array_filter($filters) ? t('No hay respuestas con estos filtros.') : t('No hay respuestas todavía.')) ?></p></section>
<?php endif; ?>

<div class="sum-grid">
<?php foreach ($total === 0 ? [] : $summaries as $s): $f = $s['field']; $answered = $s['answered']; ?>
  <section class="panel sum-card">
    <h2><?= $e($f['label']) ?><?php if ($f['retired']): ?> <span class="muted small"><?= $e(t('(retirado)')) ?></span><?php endif; ?></h2>
    <p class="muted small"><?= $e(t('{n} de {total} respondieron', ['n' => $answered, 'total' => $total])) ?></p>
    <?php
    // Filas: [etiqueta, número] en el orden natural del campo.
    $rows = null;
    if (isset($s['counts'])) {
        $counts = $s['counts'];
        $order = match ($f['type']) {
            'select', 'radio', 'checkboxes' => $f['options'],
            'yesno' => ['true', 'false'],
            'consent' => ['true'],
            'rating' => array_map('strval', range(1, (int) $f['max'])),
            'scale' => array_map('strval', range((int) $f['min'], (int) $f['max'])),
            default => array_keys($counts),
        };
        $names = match ($f['type']) {
            'yesno' => ['true' => t('Sí'), 'false' => t('No')],
            'consent' => ['true' => t('Aceptado')],
            'rating' => array_combine($order, array_map(static fn (string $n): string => $n . ' ★', $order)),
            default => [],
        };
        $rows = [];
        foreach ([...$order, ...array_diff(array_keys($counts), $order)] as $value) {
            $rows[] = [$names[$value] ?? $value, $counts[$value] ?? 0];
        }
    }
    ?>
    <?php if (in_array($f['type'], ['rating', 'scale', 'number'], true)): ?>
      <div class="sum-stats">
        <div class="sum-stat"><span class="sum-big"><?= $e($num($s['avg'])) ?></span><span class="muted small"><?= $e($f['type'] === 'rating' ? t('media de {max}', ['max' => (int) $f['max']]) : t('media')) ?></span></div>
        <?php if ($f['type'] === 'scale' && (int) $f['min'] === 0 && (int) $f['max'] === 10 && $answered > 0):
            $c = $s['counts'];
            $prom = ($c['9'] ?? 0) + ($c['10'] ?? 0);
            $det = array_sum(array_map(static fn (int $i): int => $c[(string) $i] ?? 0, range(0, 6)));
            $nps = (int) round(($prom - $det) * 100 / $answered); ?>
          <div class="sum-stat" title="<?= $e(t('Promotores (9–10): {p} · Detractores (0–6): {d}', ['p' => $prom, 'd' => $det])) ?>"><span class="sum-big"><?= $e(($nps > 0 ? '+' : '') . $nps) ?></span><span class="muted small"><?= $e(t('NPS (−100 a +100)')) ?></span></div>
        <?php endif; ?>
        <div class="sum-stat"><span class="sum-big sum-mid"><?= $e($num($s['min'], $f['type'] === 'number' ? 2 : 0)) ?> – <?= $e($num($s['max'], $f['type'] === 'number' ? 2 : 0)) ?></span><span class="muted small"><?= $e(t('mínimo – máximo')) ?></span></div>
      </div>
    <?php endif; ?>
    <?php if ($rows !== null && $answered > 0): ?>
      <table class="sum-table">
        <caption class="sr-only"><?= $e(t('Respuestas a «{campo}»', ['campo' => $f['label']])) ?></caption>
        <tbody>
          <?php foreach ($rows as [$label, $n]): $p = $pct($n, $answered); ?>
            <tr title="<?= $e($label . ': ' . $n . ' (' . $num($p, 0) . ' %)') ?>">
              <th scope="row"><?= $e($label) ?></th>
              <td class="sum-bar-cell"><?= $bar($p) ?></td>
              <td class="sum-n"><?= $e($n) ?></td>
              <td class="sum-p muted"><?= $e($num($p, 0)) ?> %</td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php if ($f['type'] === 'checkboxes'): ?><p class="muted small"><?= $e(t('Se podía marcar más de una: los porcentajes no suman 100.')) ?></p><?php endif; ?>
    <?php elseif ($f['type'] === 'date' && $answered > 0): ?>
      <p><?= $e(t('Entre el {desde} y el {hasta}.', ['desde' => tdate((string) $s['min'], 'date'), 'hasta' => tdate((string) $s['max'], 'date')])) ?></p>
    <?php elseif (isset($s['latest']) && $s['latest'] !== []): ?>
      <p class="small muted"><?= $e(t('Últimas respuestas:')) ?></p>
      <ul class="sum-latest"><?php foreach ($s['latest'] as $v): ?><li><?= $e(mb_strimwidth((string) $v, 0, 240, '…')) ?></li><?php endforeach; ?></ul>
    <?php elseif (in_array($f['type'], ['email', 'phone', 'url'], true)): ?>
      <p class="small muted"><?= $e(t('Datos de contacto: se ven en cada respuesta y en el CSV.')) ?></p>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
</div>
