<?php
/** @var \Cosmo\Core\View $this */
/** @var bool $configured */
/** @var string $loginUrl */
/** @var ?string $error */
/** @var ?array $status */
/** @var list<array> $accounts */
/** @var list<array> $clients */
/** @var array<string,string> $installations id => nombre */
/** @var string $tab */
/** @var string $q */
$canManage = $this->can('manage');
?>
<?php $this->slot('actions') ?>
  <?php if ($configured): ?>
    <a class="cs-btn" href="<?= $this->e($loginUrl) ?>" target="_blank" rel="noopener"><?= $this->icon('external-link') ?> Abrir el login</a>
    <?php if ($canManage && $tab === 'accounts'): ?><a class="cs-btn cs-btn-primary" href="<?= $this->url('afi-account-edit') ?>"><?= $this->icon('plus') ?> Nueva cuenta</a><?php endif ?>
    <?php if ($canManage && $tab === 'clients'): ?><a class="cs-btn cs-btn-primary" href="<?= $this->url('afi-client-edit') ?>"><?= $this->icon('plus') ?> Nueva aplicación</a><?php endif ?>
  <?php endif ?>
<?php $this->endSlot() ?>

<?php if (!$configured): ?>
  <div class="cs-card"><div class="cs-empty">
    AFI Login no está configurado. En <code>config/config.local.php</code> de Cosmo:
    <div class="cs-snippet" style="margin-top:10px;text-align:left"><pre>'afi_login' => ['url' => 'https://login.aficat.com', 'token' => '…'],</pre></div>
    <p class="cs-help">El token lo genera <code>php bin/api-token.php</code> en AFI Login, que enseña también la línea para su <code>config.local.php</code>.</p>
  </div></div>
<?php elseif ($error): ?>
  <div class="cs-flash cs-flash-error"><?= $this->e($error) ?></div>
<?php else: ?>

<?php if ($status): ?>
  <div class="cs-stats">
    <div class="cs-stat"><span class="cs-stat-value"><?= (int) $status['accounts'] ?></span><span class="cs-stat-label">cuentas</span></div>
    <div class="cs-stat"><span class="cs-stat-value"><?= (int) $status['clients'] ?></span><span class="cs-stat-label">aplicaciones</span></div>
    <div class="cs-stat"><span class="cs-stat-value"><?= (int) $status['logins_24h'] ?></span><span class="cs-stat-label">entradas en 24 h</span></div>
    <div class="cs-stat"><span class="cs-stat-value <?= $status['failures_24h'] > 20 ? 'cs-c-warning' : '' ?>"><?= (int) $status['failures_24h'] ?></span><span class="cs-stat-label">intentos fallidos en 24 h</span></div>
  </div>
<?php endif ?>

<nav class="cs-tabs">
  <a href="<?= $this->url('afi') ?>" class="<?= $tab === 'accounts' ? 'is-active' : '' ?>">Cuentas <span class="cs-badge"><?= count($accounts) ?></span></a>
  <a href="<?= $this->url('afi', ['tab' => 'clients']) ?>" class="<?= $tab === 'clients' ? 'is-active' : '' ?>">Aplicaciones <span class="cs-badge"><?= count($clients) ?></span></a>
</nav>

<?php if ($tab === 'accounts'): ?>
  <div class="cs-card">
    <form class="cs-toolbar" method="get">
      <input type="hidden" name="r" value="afi">
      <input class="cs-input" type="search" name="q" value="<?= $this->e($q) ?>" placeholder="Buscar por nombre o email" aria-label="Buscar">
      <button class="cs-btn" type="submit"><?= $this->icon('search') ?> Buscar</button>
    </form>
    <?php if (!$accounts): ?>
      <div class="cs-empty"><?= $q !== '' ? 'Ninguna cuenta coincide.' : 'Todavía no hay cuentas.' ?></div>
    <?php else: ?>
      <div class="cs-table-wrap">
        <table class="cs-table">
          <thead><tr><th>Cuenta</th><th>Tipo</th><th>Estado</th><th>2FA</th><th class="cs-right">Accesos</th><th>Último acceso</th></tr></thead>
          <tbody>
            <?php foreach ($accounts as $a): ?>
              <tr>
                <td>
                  <a class="cs-row-name" href="<?= $this->url('afi-account', ['sub' => $a['sub']]) ?>"><?= $this->e($a['name']) ?></a>
                  <div class="cs-row-sub cs-mono"><?= $this->e($a['email']) ?><?php if ($a['contact_email'] && $a['contact_email'] !== $a['email']): ?> · <span class="cs-muted"><?= $this->e($a['contact_email']) ?></span><?php endif ?></div>
                </td>
                <td><?= $a['type'] === 'staff' ? '<span class="cs-badge cs-badge-primary">AFI</span>' : '<span class="cs-badge">Cliente</span>' ?></td>
                <td><?= $this->partial('afi/state', ['a' => $a]) ?></td>
                <td><?= $a['totp'] ? '<span class="cs-c-success">' . $this->icon('shield-check', 'cs-icon-sm') . ' sí</span>' : ($a['totp_required'] ? '<span class="cs-c-warning">pendiente</span>' : '<span class="cs-muted">no</span>') ?></td>
                <td class="cs-right"><?= (int) $a['grants'] ?></td>
                <td class="cs-nowrap"><?= $a['last_login_at'] ? $this->time($a['last_login_at']) : '<span class="cs-muted">nunca</span>' ?></td>
              </tr>
            <?php endforeach ?>
          </tbody>
        </table>
      </div>
    <?php endif ?>
  </div>
<?php else: ?>
  <div class="cs-card">
    <div class="cs-card-head"><strong>Aplicaciones que usan AFI Login</strong><span class="cs-muted cs-small">Para activarlo en una instalación, ábrela y usa «Activar AFI Login».</span></div>
    <?php if (!$clients): ?>
      <div class="cs-empty">Todavía no hay ninguna aplicación.</div>
    <?php else: ?>
      <div class="cs-table-wrap">
        <table class="cs-table">
          <thead><tr><th>Aplicación</th><th>Tipo</th><th>Instalación</th><th class="cs-right">Cuentas</th><th>Estado</th><?php if ($canManage): ?><th></th><?php endif ?></tr></thead>
          <tbody>
            <?php foreach ($clients as $c): ?>
              <tr>
                <td><span class="cs-row-name"><?= $this->e($c['name']) ?></span><div class="cs-row-sub cs-mono"><?= $this->e($c['client_id']) ?></div></td>
                <td><?= $this->e($c['app']) ?></td>
                <td><?php if ($c['cosmo_id'] && isset($installations[$c['cosmo_id']])): ?><a href="<?= $this->url('install', ['id' => $c['cosmo_id']]) ?>"><?= $this->e($installations[$c['cosmo_id']]) ?></a><?php elseif ($c['cosmo_id']): ?><span class="cs-c-warning">ya no existe</span><?php else: ?><span class="cs-muted">—</span><?php endif ?></td>
                <td class="cs-right" title="Con acceso a esta instalación concreta (sin contar los accesos a toda la aplicación)"><?= (int) $c['grants'] ?></td>
                <td><?= $c['active'] ? '<span class="cs-badge cs-badge-success">activa</span>' : '<span class="cs-badge cs-badge-danger">desactivada</span>' ?></td>
                <?php if ($canManage): ?>
                  <td class="cs-right cs-nowrap"><?= $this->partial('afi/client_actions', ['c' => $c, 'back' => 'afi']) ?></td>
                <?php endif ?>
              </tr>
            <?php endforeach ?>
          </tbody>
        </table>
      </div>
    <?php endif ?>
  </div>
<?php endif ?>
<?php endif ?>
