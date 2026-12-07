<?php
defined('KALYX_ENTRY') || exit;

use Kalyx\Domain\User\UserRepository;

/**
 * @var callable $e
 * @var callable $url
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $pages
 * @var array{q: string, role: int|null, status: string, kind: string} $filters
 * @var list<array<string, mixed>> $roles
 * @var array<string, mixed> $me
 * @var array<int, true> $mfa cuentas con verificación en dos pasos (ADR-0049)
 */
$query = static fn (array $extra): string => '?' . http_build_query(array_filter($extra + $filters, static fn ($v): bool => $v !== '' && $v !== null));
?>
<div class="toolbar">
  <form class="filters" method="get" action="<?= $e($url('/admin/users')) ?>" role="search">
    <input type="search" name="q" value="<?= $e($filters['q']) ?>" placeholder="<?= $e(t('Buscar por nombre o email')) ?>" aria-label="<?= $e(t('Buscar')) ?>">
    <select name="role" aria-label="<?= $e(t('Rol')) ?>">
      <option value=""><?= $e(t('Todos los roles')) ?></option>
      <?php foreach ($roles as $role): ?>
        <option value="<?= $e($role['id']) ?>"<?= $filters['role'] === (int) $role['id'] ? ' selected' : '' ?>><?= $e($role['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="kind" aria-label="<?= $e(t('Tipo de cuenta')) ?>">
      <option value=""><?= $e(t('Equipo y clientes')) ?></option>
      <option value="team"<?= $filters['kind'] === 'team' ? ' selected' : '' ?>><?= $e(t('Equipo')) ?></option>
      <option value="customers"<?= $filters['kind'] === 'customers' ? ' selected' : '' ?>><?= $e(t('Clientes')) ?></option>
    </select>
    <select name="status" aria-label="<?= $e(t('Estado')) ?>">
      <option value=""><?= $e(t('Todos')) ?></option>
      <option value="active"<?= $filters['status'] === 'active' ? ' selected' : '' ?>><?= $e(t('Activos')) ?></option>
      <option value="inactive"<?= $filters['status'] === 'inactive' ? ' selected' : '' ?>><?= $e(t('Inactivos')) ?></option>
    </select>
    <button class="btn btn-ghost" type="submit"><?= $e(t('Filtrar')) ?></button>
  </form>
  <a class="btn" href="<?= $e($url('/admin/users/new')) ?>"><?= $e(t('+ Nuevo usuario')) ?></a>
</div>

<section class="panel">
  <h2><?= $e(t('{n, plural, one {1 usuario} other {{n} usuarios}}', ['n' => $total])) ?></h2>
  <?php if ($rows === []): ?>
    <p class="muted"><?= $e(t('No hay usuarios que coincidan con el filtro.')) ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th><?= $e(t('Nombre')) ?></th><th><?= $e(t('Email')) ?></th><th><?= $e(t('Rol')) ?></th><th><?= $e(t('Estado')) ?></th><th><abbr title="<?= $e(t('Verificación en dos pasos')) ?>"><?= $e(t('2FA')) ?></abbr></th><th><?= $e(t('Alta')) ?></th><th><span class="sr-only"><?= $e(t('Acciones')) ?></span></th></tr></thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
            <tr<?= $row['is_active'] ? '' : ' class="dim"' ?>>
              <td>
                <?= $e(UserRepository::displayName($row)) ?>
                <?php if ((int) $row['id'] === (int) $me['id']): ?><span class="pill pill-info"><?= $e(t('tú')) ?></span><?php endif; ?>
              </td>
              <td class="mono"><?= $e($row['email']) ?></td>
              <td><span class="pill <?= $row['is_full_access'] ? 'pill-warn' : 'pill-info' ?>"><?= $e($row['role_name']) ?></span></td>
              <td><span class="pill <?= $row['is_active'] ? 'pill-ok' : 'pill-fail' ?>"><?= $e($row['is_active'] ? t('activo') : t('inactivo')) ?></span></td>
              <td><?= isset($mfa[(int) $row['id']]) ? '<span class="pill pill-ok">' . $e(t('activa')) . '</span>' : '<span class="muted">—</span>' ?></td>
              <td class="mono"><?= $e(tdate((string) $row['created_at'], 'date')) ?></td>
              <td class="actions"><a href="<?= $e($url('/admin/users/' . $row['id'] . '/edit')) ?>"><?= $e(t('Editar')) ?></a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>

  <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="<?= $e(t('Paginación')) ?>">
      <?php if ($page > 1): ?><a href="<?= $e($url('/admin/users') . $query(['page' => $page - 1])) ?>"><?= $e(t('← Anterior')) ?></a><?php endif; ?>
      <span class="muted"><?= $e(t('Página {n} de {total}', ['n' => $page, 'total' => $pages])) ?></span>
      <?php if ($page < $pages): ?><a href="<?= $e($url('/admin/users') . $query(['page' => $page + 1])) ?>"><?= $e(t('Siguiente →')) ?></a><?php endif; ?>
    </nav>
  <?php endif; ?>
</section>
