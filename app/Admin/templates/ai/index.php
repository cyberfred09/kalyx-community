<?php
defined('KALYX_ENTRY') || exit;
/**
 * Ajustes → Inteligencia artificial (ADR-0045): conexiones (sin claves: solo si hay) y sus usos.
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var list<array{id: int, name: string, provider: string, model: string, is_active: bool, has_key: bool, uses: list<string>}> $connections
 * @var array<string, array{label: string, description: string, available: bool}> $uses
 * @var array<string, array{label: string, host: string|null, default: string, custom?: bool, keyless?: bool, models: array<string, array{0: string, 1: float|null, 2: float|null}>}> $catalog
 * @var array<string, array<string, mixed>> $providers los que se pueden elegir en una conexión nueva (Ollama, si está configurado)
 * @var array{rows: list<array{use_key: string, connection: string, requests: int, input_tokens: int, output_tokens: int, cost: float|null}>, today: int, month: int, cost: float|null, days: int} $usage
 * @var array<string, array{hourly_limit: int|null, daily_limit: int|null}> $limits
 */
$money = static fn (?float $v): string => $v === null ? '—' : '$' . number_format($v, $v < 1 ? 4 : 2);
$num = static fn (int $v): string => number_format($v, 0, ',', '.');
$owner = [];
foreach ($connections as $c) {
    foreach ($c['uses'] as $u) {
        $owner[$u] = $c['name'];
    }
}
$modelSelect = static function (string $provider, string $current, string $id) use ($e, $catalog): string {
    if ($catalog[$provider]['custom'] ?? false) { // nombre libre con sugerencias (V3-a)
        $html = '<input id="' . $e($id) . '" name="model" value="' . $e($current) . '" maxlength="100" required list="' . $e($id) . '-list"><datalist id="' . $e($id) . '-list">';
        foreach ($catalog[$provider]['models'] as $model => [$label]) {
            $html .= '<option value="' . $e($model) . '">' . $e($label) . '</option>';
        }
        return $html . '</datalist>';
    }
    $html = '<select id="' . $e($id) . '" name="model">';
    foreach ($catalog[$provider]['models'] ?? [] as $model => [$label]) {
        $html .= '<option value="' . $e($model) . '"' . ($model === $current ? ' selected' : '') . '>' . $e($label) . '</option>';
    }
    return $html . '</select>';
};
$usesField = static function (array $connection) use ($e, $uses, $owner, $catalog): string {
    $html = '<fieldset class="fieldset"><legend>' . $e(t('Usar esta conexión para')) . '</legend>';
    foreach ($uses as $key => $use) {
        $mine = in_array($key, $connection['uses'] ?? [], true);
        $other = !$mine && isset($owner[$key]) ? $owner[$key] : null;
        // Usos que solo admiten ciertos proveedores (AiService::USE_PROVIDERS).
        $only = \Kalyx\Domain\Ai\AiService::USE_PROVIDERS[$key] ?? null;
        $unsupported = isset($connection['provider']) && !\Kalyx\Domain\Ai\AiService::supports($key, (string) $connection['provider']);
        $html .= '<label class="check"><input type="checkbox" name="uses[]" value="' . $e($key) . '"' . ($mine && !$unsupported ? ' checked' : '') . ($use['available'] && !$unsupported ? '' : ' disabled') . '> '
            . $e($use['label']) . ($use['available'] ? '' : ' <span class="pill pill-muted">' . $e(t('Próximamente')) . '</span>')
            . ($only !== null ? ' <span class="pill ' . ($unsupported ? 'pill-warn' : 'pill-muted') . '">' . $e(t('solo {proveedores}', ['proveedores' => implode(' / ', array_map(static fn (string $p): string => $catalog[$p]['label'] ?? $p, $only))])) . '</span>' : '')
            . ($mine && $unsupported ? ' <span class="muted small">· ' . $e(t('estaba asignado aquí, pero este proveedor no lo admite: al guardar se quita')) . '</span>' : '')
            . ($other !== null ? ' <span class="muted small">· ' . $e(t('ahora en «{conexion}»; marcarlo aquí lo pasa a esta', ['conexion' => $other])) . '</span>' : '')
            . '</label>';
        if ($use['description'] !== '') {
            $html .= '<p class="hint">' . $e($use['description']) . '</p>';
        }
    }
    return $html . '</fieldset>';
};
?>
<p class="muted"><?= $e(t('Las conexiones con los modelos de IA se configuran una vez aquí y cada funcionalidad usa la que tenga su uso marcado. Las claves se guardan cifradas y no se vuelven a mostrar.')) ?></p>

<?php foreach ($connections as $c): ?>
  <section class="panel narrow" id="conexion-<?= (int) $c['id'] ?>">
    <h2><?= $e($c['name']) ?>
      <span class="pill pill-muted"><?= $e($catalog[$c['provider']]['label'] ?? $c['provider']) ?></span>
      <?php if (!$c['is_active']): ?><span class="pill pill-warn"><?= $e(t('desactivada')) ?></span><?php endif; ?>
    </h2>
    <form method="post" action="<?= $e($url('/admin/ai/connections/' . $c['id'])) ?>" autocomplete="off">
      <?= $csrfField ?>
      <div class="form-grid">
        <div class="field"><label for="ai-name-<?= (int) $c['id'] ?>"><?= $e(t('Nombre')) ?></label>
          <input id="ai-name-<?= (int) $c['id'] ?>" name="name" value="<?= $e($c['name']) ?>" maxlength="100" required></div>
        <div class="field"><label for="ai-model-<?= (int) $c['id'] ?>"><?= $e(t('Modelo')) ?></label><?= $modelSelect($c['provider'], $c['model'], 'ai-model-' . $c['id']) ?></div>
      </div>
      <div class="field"><label for="ai-key-<?= (int) $c['id'] ?>"><?= $e(t('Clave de API')) ?></label>
        <input id="ai-key-<?= (int) $c['id'] ?>" type="password" name="api_key" value="" maxlength="300" placeholder="<?= $e($c['has_key'] ? t('•••• configurada (escribe otra para cambiarla)') : '') ?>"></div>
      <label class="check"><input type="checkbox" name="is_active" value="1"<?= $c['is_active'] ? ' checked' : '' ?>> <?= $e(t('Activa')) ?></label>
      <?= $usesField($c) ?>
      <button class="btn" type="submit"><?= $e(t('Guardar')) ?></button>
    </form>
    <div class="toolbar stack">
      <form class="inline" method="post" action="<?= $e($url('/admin/ai/connections/' . $c['id'] . '/test')) ?>" data-busy="<?= $e(t('Probando…')) ?>">
        <?= $csrfField ?><button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Probar conexión')) ?></button>
      </form>
      <form class="inline" method="post" action="<?= $e($url('/admin/ai/connections/' . $c['id'] . '/delete')) ?>" data-confirm="<?= $e($c['uses'] !== [] ? t('¿Eliminar «{nombre}»? Sus usos se quedarán sin conexión.', ['nombre' => $c['name']]) : t('¿Eliminar «{nombre}»?', ['nombre' => $c['name']])) ?>">
        <?= $csrfField ?><button class="btn btn-ghost btn-sm" type="submit"><?= $e(t('Eliminar')) ?></button>
      </form>
    </div>
  </section>
<?php endforeach; ?>

<section class="panel narrow" id="nueva">
  <h2><?= $e(t('Nueva conexión')) ?></h2>
  <?php if (!isset($providers['ollama'])): ?><p class="muted small"><?= $e(t('Para usar modelos gratuitos en un servidor propio con Ollama, quien administra el servidor escribe su dirección en config/app.php (ai.ollama_url).')) ?></p><?php endif; ?>
  <form method="post" action="<?= $e($url('/admin/ai/connections')) ?>" autocomplete="off">
    <?= $csrfField ?>
    <div class="form-grid">
      <div class="field"><label for="ai-new-name"><?= $e(t('Nombre')) ?></label>
        <input id="ai-new-name" name="name" maxlength="100" required placeholder="<?= $e(t('p. ej. Claude · panel')) ?>"></div>
      <div class="field"><label for="ai-new-provider"><?= $e(t('Proveedor y modelo')) ?></label>
        <select id="ai-new-provider" name="model" required>
          <?php foreach ($providers as $provider => $p): ?>
            <optgroup label="<?= $e($p['label']) ?>">
              <?php foreach ($p['models'] as $model => [$label]): ?><option value="<?= $e($model) ?>" data-provider="<?= $e($provider) ?>"<?= $model === $p['default'] && $provider === array_key_first($providers) ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
              <?php if ($p['custom'] ?? false): ?><option value="<?= $e($provider . ':*') ?>"><?= $e(t('{proveedor}: otro modelo (escríbelo abajo)', ['proveedor' => $p['label']])) ?></option><?php endif; ?>
            </optgroup>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <div class="field"><label for="ai-new-custom"><?= $e(t('Otro modelo')) ?></label>
      <input id="ai-new-custom" name="model_custom" maxlength="100" placeholder="<?= $e(t('p. ej. anthropic/claude-sonnet-5-5 o qwen2.5:14b')) ?>">
      <p class="hint"><?= $e(t('Solo con «otro modelo»: el nombre exacto que usa el proveedor (OpenRouter: «proveedor/modelo»; Ollama: el que tengas descargado).')) ?></p></div>
    <div class="field"><label for="ai-new-key"><?= $e(t('Clave de API')) ?></label>
      <input id="ai-new-key" type="password" name="api_key" maxlength="300">
      <p class="hint"><?= $e(t('Obligatoria salvo en Ollama, que no la necesita.')) ?></p></div>
    <?= $usesField(['uses' => []]) ?>
    <button class="btn" type="submit"><?= $e(t('Crear conexión')) ?></button>
  </form>
</section>

<section class="panel" id="consumo">
  <h2><?= $e(t('Consumo')) ?> <span class="muted small"><?= $e(t('últimos {n} días', ['n' => $usage['days']])) ?></span></h2>
  <div class="grid-stats">
    <div class="stat"><div class="label"><?= $e(t('Peticiones hoy')) ?></div><div class="value"><?= $e($num($usage['today'])) ?></div></div>
    <div class="stat"><div class="label"><?= $e(t('Peticiones este mes')) ?></div><div class="value"><?= $e($num($usage['month'])) ?></div></div>
    <div class="stat"><div class="label"><?= $e(t('Coste orientativo')) ?></div><div class="value"><?= $e($money($usage['cost'])) ?></div></div>
  </div>
  <?php if ($usage['rows'] === []): ?>
    <p class="muted"><?= $e(t('Aún no hay consumo.')) ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th><?= $e(t('Uso')) ?></th><th><?= $e(t('Conexión')) ?></th><th><?= $e(t('Peticiones')) ?></th><th><?= $e(t('Fichas de entrada')) ?></th><th><?= $e(t('Fichas de salida')) ?></th><th><?= $e(t('Coste orientativo')) ?></th></tr></thead>
        <tbody>
          <?php foreach ($usage['rows'] as $r): ?>
            <tr><td><?= $e($uses[$r['use_key']]['label'] ?? $r['use_key']) ?></td><td><?= $e($r['connection']) ?></td>
              <td class="mono"><?= $e($num($r['requests'])) ?></td><td class="mono"><?= $e($num($r['input_tokens'])) ?></td><td class="mono"><?= $e($num($r['output_tokens'])) ?></td>
              <td class="mono"><?= $e($money($r['cost'])) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
  <p class="hint"><?= $e(t('Calculado con el precio público de cada modelo y el modelo actual de la conexión; la factura real la da cada proveedor. No se guarda el contenido de las peticiones, solo cuántas y cuántas fichas.')) ?></p>
</section>

<section class="panel narrow" id="limites">
  <h2><?= $e(t('Límites por uso')) ?></h2>
  <p class="muted small"><?= $e(t('Al llegar a un límite, ese uso deja de llamar al proveedor hasta la hora o el día siguiente. Vacío = sin límite.')) ?></p>
  <?php $withConnection = array_intersect_key($uses, $limits); ?>
  <?php if ($withConnection === []): ?>
    <p class="muted"><?= $e(t('Ningún uso tiene conexión todavía.')) ?></p>
  <?php endif; ?>
  <?php foreach ($withConnection as $key => $use): ?>
    <form class="stack" method="post" action="<?= $e($url('/admin/ai/uses/' . $key . '/limits')) ?>">
      <?= $csrfField ?>
      <fieldset class="fieldset">
        <legend><?= $e($use['label']) ?></legend>
        <div class="form-grid">
          <div class="field"><label for="lim-h-<?= $e($key) ?>"><?= $e(t('Peticiones por hora y usuario')) ?></label>
            <input id="lim-h-<?= $e($key) ?>" name="hourly_limit" inputmode="numeric" pattern="[0-9]*" value="<?= $e((string) ($limits[$key]['hourly_limit'] ?? '')) ?>"></div>
          <div class="field"><label for="lim-d-<?= $e($key) ?>"><?= $e(t('Peticiones al día (todo el sitio)')) ?></label>
            <input id="lim-d-<?= $e($key) ?>" name="daily_limit" inputmode="numeric" pattern="[0-9]*" value="<?= $e((string) ($limits[$key]['daily_limit'] ?? '')) ?>"></div>
        </div>
        <button class="btn btn-sm" type="submit"><?= $e(t('Guardar límites')) ?></button>
      </fieldset>
    </form>
  <?php endforeach; ?>
</section>
