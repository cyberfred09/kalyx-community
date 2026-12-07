<?php
defined('KALYX_ENTRY') || exit;

use Kalyx\Admin\AuditLabels;
use Kalyx\Domain\User\UserRepository;

/**
 * @var callable $e
 * @var callable $url
 * @var array<string, mixed> $user
 * @var array<string, int> $stats
 * @var array<string, string>|null $system
 * @var list<array{0: string, 1: string}> $alerts
 * @var list<array<string, mixed>>|null $activity
 * @var int|null $auditBroken
 * @var list<array<string, mixed>>|null $tasks
 * @var bool $cron
 */
?>
<p class="muted"><?= $e(t('Hola, {nombre}. Este es el estado de tu sitio.', ['nombre' => UserRepository::displayName($user)])) ?></p>

<?php foreach ($alerts as [$level, $message]): ?>
  <div class="alert alert-<?= $e($level) ?>" role="<?= $level === 'fail' ? 'alert' : 'status' ?>"><?= $e($message) ?></div>
<?php endforeach; ?>

<section class="grid-stats" aria-label="<?= $e(t('Resumen')) ?>">
  <?php foreach ($stats as $label => $value): ?>
    <div class="stat"><div class="label"><?= $e($label) ?></div><div class="value"><?= $e($value) ?></div></div>
  <?php endforeach; ?>
</section>

<div class="cols">
  <?php if ($activity !== null): ?>
    <section class="panel">
      <h2><?= $e(t('Actividad reciente')) ?>
        <?php if ($auditBroken === null): ?>
          <span class="pill pill-ok" title="<?= $e(t('La cadena de hashes del registro de auditoría es íntegra')) ?>"><?= $e(t('cadena íntegra')) ?></span>
        <?php else: ?>
          <span class="pill pill-fail"><?= $e(t('cadena rota en #{id}', ['id' => $auditBroken])) ?></span>
        <?php endif; ?>
      </h2>
      <div class="table-wrap">
        <table>
          <thead><tr><th><?= $e(t('Cuándo')) ?></th><th><?= $e(t('Evento')) ?></th><th><?= $e(t('Usuario')) ?></th><th>IP</th></tr></thead>
          <tbody>
            <?php foreach ($activity as $row): ?>
              <tr>
                <td class="mono"><?= $e(tdate((string) $row['created_at'], 'short')) ?></td>
                <td>
                  <span class="pill <?= $e(AuditLabels::pill((string) $row['action'])) ?>"><?= $e($row['action']) ?></span>
                  <span class="muted"><?= $e(AuditLabels::label((string) $row['action'])) ?></span>
                </td>
                <td><?= $e($row['actor'] ?? '—') ?></td>
                <td class="mono"><?= $e($row['ip_address']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p class="stack"><a href="<?= $e($url('/admin/audit')) ?>"><?= $e(t('Ver el registro completo →')) ?></a></p>
    </section>
  <?php endif; ?>

  <?php if ($system !== null): ?>
    <section class="panel">
      <h2><?= $e(t('Sistema')) ?></h2>
      <dl class="kv">
        <?php foreach ($system as $label => $value): ?>
          <dt><?= $e($label) ?></dt><dd><?= $e($value) ?></dd>
        <?php endforeach; ?>
      </dl>
    </section>
  <?php endif; ?>

  <?php if ($tasks !== null && $tasks !== []): ?>
    <section class="panel">
      <h2><?= $e(t('Tareas automáticas')) ?>
        <span class="pill pill-info" title="<?= $e($cron ? t('Las ejecuta el cron del servidor (php kalyx schedule:run)') : t('Se ejecutan solas al final de las visitas, sin cron')) ?>"><?= $e($cron ? t('por cron') : t('sin cron')) ?></span>
      </h2>
      <div class="table-wrap">
        <table>
          <thead><tr><th><?= $e(t('Tarea')) ?></th><th><?= $e(t('Última')) ?></th><th><?= $e(t('Resultado')) ?></th></tr></thead>
          <tbody>
            <?php foreach ($tasks as $task): ?>
              <tr>
                <td><?= $e(t($task['label'])) ?></td>
                <td class="mono"><?= $task['last_run'] !== null ? $e(tdate('@' . (int) $task['last_run'], 'short')) : '—' ?></td>
                <td>
                  <?php if ($task['status'] === 'pending'): ?>
                    <span class="muted"><?= $e(t('aún no se ha ejecutado')) ?></span>
                  <?php else: ?>
                    <span class="pill <?= $task['status'] === 'ok' ? 'pill-ok' : 'pill-fail' ?>"><?= $e($task['status'] === 'ok' ? t('ok') : t('error')) ?></span>
                    <span class="muted"><?= $e($task['message']) ?></span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  <?php endif; ?>
</div>
