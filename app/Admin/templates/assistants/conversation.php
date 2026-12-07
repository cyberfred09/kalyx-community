<?php
defined('KALYX_ENTRY') || exit;
/**
 * Transcripción de una conversación (v3, V3-c; agent.conversations): mensajes, fuentes citadas,
 * herramientas usadas, fichas y errores. El texto del modelo se muestra como texto (escapado).
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array<string, mixed> $conversation
 * @var list<array<string, mixed>> $messages
 * @var list<array<string, mixed>> $actions AgentActions::forConversation() (V3-c2)
 */
$statusLabels = ['proposed' => t('Propuesta, sin confirmar'), 'done' => t('Hecha'), 'failed' => t('Falló'), 'cancelled' => t('Cancelada por el visitante'), 'expired' => t('Caducada')];
$c = $conversation;
$l2 = (int) $c['level'] === 2;
?>
<p><a href="<?= $e($url('/admin/assistants/conversations' . ($l2 ? '?level=2' : ''))) ?>">← <?= $e(t('Conversaciones')) ?></a></p>
<section class="panel narrow">
  <dl class="kv kv-left">
    <dt><?= $e(t('Empezó')) ?></dt><dd><?= $e(tdate((string) $c['created_at'], 'full')) ?></dd>
    <dt><?= $e(t('Última actividad')) ?></dt><dd><?= $e(tdate((string) $c['last_at'], 'full')) ?></dd>
    <?php if ($l2): ?>
    <dt><?= $e(t('Cliente')) ?></dt><dd><?= $e((string) ($c['customer_email'] ?? '—')) ?> <span class="muted small"><?= $e(t('(nivel 2, con sesión)')) ?></span></dd>
    <?php else: ?>
    <dt><?= $e(t('Página')) ?></dt><dd class="mono"><?= $e($c['page_path'] !== '' ? $c['page_path'] : '—') ?></dd>
    <?php endif; ?>
    <dt><?= $e(t('Idioma')) ?></dt><dd><?= $e($c['locale'] !== '' ? $c['locale'] : t('principal')) ?></dd>
    <dt>IP</dt><dd class="mono"><?= $e($c['ip_prefix'] !== '' ? $c['ip_prefix'] : '—') ?> <span class="muted small"><?= $e(t('(abreviada)')) ?></span></dd>
    <dt><?= $e(t('Valoración')) ?></dt><dd><?= $c['rating'] === null ? '—' : ((int) $c['rating'] > 0 ? '👍' : '👎') ?></dd>
    <dt><?= $e(t('Fichas')) ?></dt><dd><?= $e(t('{entrada} de entrada, {salida} de salida', ['entrada' => (int) $c['input_tokens'], 'salida' => (int) $c['output_tokens']])) ?></dd>
  </dl>
</section>
<?php if ($actions !== []): ?>
<section class="panel narrow">
  <h2><?= $e(t('Acciones')) ?></h2>
  <div class="table-wrap"><table>
    <thead><tr><th><?= $e(t('Fecha')) ?></th><th><?= $e(t('Acción')) ?></th><th><?= $e(t('Datos')) ?></th><th><?= $e(t('Estado')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($actions as $a): $card = \Kalyx\Domain\Agent\AgentActions::card(['id' => (int) $a['id'], 'kind' => (string) $a['kind'], 'status' => (string) $a['status'], 'payload' => $a['payload']]); ?>
      <tr>
        <td><?= $e(tdate((string) $a['created_at'], 'short')) ?></td>
        <td><?= $e($card['title']) ?></td>
        <td class="small pre-wrap"><?= $e(implode("\n", $card['lines'])) ?></td>
        <td><?= $e($statusLabels[$a['status']] ?? (string) $a['status']) ?>
          <?php if ($a['result'] !== null): ?><br><span class="muted small mono"><?= $e((string) $a['result']) ?></span><?php endif; ?>
          <?php if ($a['appointment_id'] !== null): ?><br><a href="<?= $e($url('/admin/agenda')) ?>"><?= $e(t('Ver en la agenda')) ?></a><?php endif; ?>
          <?php if (($a['ticket_id'] ?? null) !== null): ?><br><a href="<?= $e($url('/admin/tickets/' . (int) $a['ticket_id'])) ?>"><?= $e(t('Ver el ticket #{n}', ['n' => (int) $a['ticket_id']])) ?></a><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
<?php endif; ?>
<section class="panel narrow">
  <h2><?= $e(t('Transcripción')) ?></h2>
  <?php foreach ($messages as $m): ?>
    <div class="agent-conv-msg<?= $m['role'] === 'user' ? ' is-user' : '' ?><?= $m['error'] !== null && $m['role'] === 'assistant' ? ' is-error' : '' ?>">
      <p class="muted small"><?= $e($m['role'] === 'user' ? ($l2 ? t('Cliente') : t('Visitante')) : t('Asistente')) ?> · <?= $e(tdate((string) $m['created_at'], 'short')) ?>
        <?php if ($m['role'] === 'assistant' && $m['model'] !== ''): ?> · <span class="mono"><?= $e($m['model']) ?></span> · <?= $e(t('{entrada} + {salida} fichas', ['entrada' => (int) $m['input_tokens'], 'salida' => (int) $m['output_tokens']])) ?><?php endif; ?></p>
      <?php if ($m['role'] === 'assistant' && $m['error'] !== null): ?>
        <p><?= $e(t('Sin respuesta: {motivo}', ['motivo' => $m['error']])) ?></p>
      <?php else: ?>
        <div class="pre-wrap"><?= $e($m['content']) ?></div>
      <?php endif; ?>
      <?php if ($m['sources'] !== []): ?>
        <p class="small"><?= $e(t('Fuentes:')) ?>
          <?php foreach ($m['sources'] as $i => $s): ?><?= $i > 0 ? ' · ' : '' ?><a href="<?= $e(\Kalyx\Core\Security\Escaper::safeUrl((string) ($s['url'] ?? ''))) ?>" target="_blank" rel="noopener"><?= $e($s['title'] ?? $s['url'] ?? '') ?></a><?php endforeach; ?></p>
      <?php endif; ?>
      <?php if ($m['tools'] !== []): ?>
        <p class="muted small"><?= $e(t('Herramientas: {lista}', ['lista' => implode(', ', array_map(static fn (array $x): string => (string) $x['name'] . (($x['ok'] ?? false) ? '' : ' ✗'), $m['tools']))])) ?></p>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  <form method="post" action="<?= $e($url('/admin/assistants/conversations/' . (int) $c['id'] . '/delete')) ?>" data-confirm="<?= $e(t('¿Eliminar esta conversación? No se puede deshacer.')) ?>"><?= $csrfField ?>
    <button class="btn btn-danger btn-sm" type="submit"><?= $e(t('Eliminar conversación')) ?></button></form>
</section>
