<?php
defined('KALYX_ENTRY') || exit;
/**
 * Referencia de widgets y props para los editores JSON.
 *
 * @var callable $e
 * @var list<array{name: string, label: string, props_schema: array<string, array<string, mixed>>}> $catalog
 */
?>
<details class="reference">
  <summary><?= $e(t('Referencia: widgets y propiedades')) ?></summary>
  <?php foreach ($catalog as $widget): ?>
    <h4><code><?= $e($widget['name']) ?></code> · <?= $e($widget['label']) ?></h4>
    <ul class="small">
      <?php foreach ($widget['props_schema'] as $prop => $def): ?>
        <li><code><?= $e($prop) ?></code> — <?= $e($def['type']) ?><?= !empty($def['required']) ? $e(t(', obligatorio')) : '' ?>
          <?php if (isset($def['values'])): ?>: <?= $e(implode(' | ', array_map('strval', $def['values']))) ?><?php endif; ?>
          <?php if (isset($def['min'])): ?> (<?= $e($def['min']) ?>–<?= $e($def['max']) ?>)<?php endif; ?>
          <?php if (array_key_exists('default', $def)): ?><span class="muted"><?= $e(t(', por defecto {valor}', ['valor' => json_encode($def['default'], JSON_UNESCAPED_UNICODE)])) ?></span><?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endforeach; ?>
  <p class="small muted"><?= $e(t('Formato completo del AST: docs/diseno/layout-engine.md §3. Ids: s_ (Space), w_ (widget) o b_ (sidebar) más 8 minúsculas o dígitos.')) ?></p>
</details>
