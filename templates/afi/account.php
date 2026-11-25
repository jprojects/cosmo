<?php
/** @var \Cosmo\Core\View $this */
/** @var array $account */
/** @var list<array> $grants */
/** @var list<array> $sessions */
/** @var list<array> $audit */
/** @var array<string,array> $clients client_id => cliente */
/** @var array<string,string> $apps id => nombre */
/** @var list<string> $roles */
/** @var string $loginUrl */
$a = $account;
$canManage = $this->can('manage');
$events = [
    'login' => 'Entra', 'login_failed' => 'Contraseña incorrecta', 'login_locked' => 'Bloqueada por intentos', 'otp_failed' => 'Código 2FA incorrecto',
    'logout' => 'Sale', 'authorize' => 'Entra en una aplicación', 'authorize_denied' => 'Sin acceso a una aplicación', 'token' => 'Token',
    'token_reused' => 'Código reutilizado', 'password_changed' => 'Cambia la contraseña', 'otp_enabled' => 'Activa el 2FA', 'otp_disabled' => 'Quita el 2FA',
    'sessions_closed' => 'Sesiones cerradas', 'admin_account_created' => 'Cuenta creada', 'admin_account_updated' => 'Cuenta editada',
    'admin_password_reset' => 'Contraseña restablecida', 'admin_otp_reset' => '2FA quitado por AFI', 'admin_unlock' => 'Desbloqueada',
    'admin_grant' => 'Acceso dado', 'admin_revoke' => 'Acceso quitado', 'admin_account_enabled' => 'Activada', 'admin_account_disabled' => 'Desactivada',
];
$targetLabel = function (array $g) use ($clients, $apps): string {
    if ($g['client_id'] !== null) {
        return isset($clients[$g['client_id']]) ? $this->e($clients[$g['client_id']]['name']) . ' <span class="cs-muted cs-small">' . $this->e($clients[$g['client_id']]['app']) . '</span>' : '<span class="cs-mono">' . $this->e($g['client_id']) . '</span> <span class="cs-c-warning cs-small">ya no existe</span>';
    }
    return $g['app'] === '*' ? '<strong>Todas las aplicaciones</strong>' : 'Todas las instalaciones de <strong>' . $this->e($apps[$g['app']] ?? $g['app']) . '</strong>';
};
$action = function (string $act, string $label, string $icon, string $confirm = '', string $cls = '') use ($a): string {
    return '<form method="post" action="' . $this->url('afi-account-action') . '" style="display:inline"' . ($confirm !== '' ? ' data-confirm="' . $this->e($confirm) . '"' : '') . '>'
        . $this->csrfField() . '<input type="hidden" name="sub" value="' . $this->e($a['sub']) . '"><input type="hidden" name="email" value="' . $this->e($a['email']) . '">'
        . '<input type="hidden" name="action" value="' . $act . '"><button class="cs-btn cs-btn-sm ' . $cls . '" type="submit">' . $this->icon($icon) . ' ' . $label . '</button></form>';
};
?>
<?php $this->slot('subtitle') ?>
  <span class="cs-mono"><?= $this->e($a['email']) ?></span> · <?= $a['type'] === 'staff' ? 'Personal de AFI' : 'Cliente' ?> · <?= $this->partial('afi/state', ['a' => $a]) ?>
<?php $this->endSlot() ?>
<?php $this->slot('actions') ?>
  <?php if ($canManage): ?><a class="cs-btn" href="<?= $this->url('afi-account-edit', ['sub' => $a['sub']]) ?>"><?= $this->icon('pencil') ?> Editar</a><?php endif ?>
<?php $this->endSlot() ?>

<div class="cs-grid">
  <div class="cs-card">
    <div class="cs-card-head"><h2><?= $this->icon('user') ?> Datos</h2></div>
    <div class="cs-card-body">
      <dl class="cs-kv">
        <dt>Entra con</dt><dd class="cs-mono"><?= $this->e($a['email']) ?></dd>
        <dt>Email de contacto</dt><dd><?= $a['contact_email'] ? $this->e($a['contact_email']) : '<span class="cs-muted">ninguno: las aplicaciones no reciben email</span>' ?></dd>
        <dt>Verificación en dos pasos</dt><dd><?= $a['totp'] ? '<span class="cs-c-success">activada</span>' : ($a['totp_required'] ? '<span class="cs-c-warning">obligatoria, la activará al entrar</span>' : '<span class="cs-muted">no</span>') ?></dd>
        <dt>Último acceso</dt><dd><?= $a['last_login_at'] ? $this->e($this->datetime($a['last_login_at'])) : '<span class="cs-muted">nunca</span>' ?></dd>
        <dt>Creada</dt><dd><?= $this->e($this->datetime($a['created_at'])) ?></dd>
        <?php if (!empty($a['notes'])): ?><dt>Notas</dt><dd><?= nl2br($this->e($a['notes'])) ?></dd><?php endif ?>
      </dl>
    </div>
  </div>

  <?php if ($canManage): ?>
  <div class="cs-card">
    <div class="cs-card-head"><h2><?= $this->icon('shield-check') ?> Seguridad</h2></div>
    <div class="cs-card-body cs-actions">
      <?= $action('password', 'Restablecer contraseña', 'key-round', '¿Poner una contraseña provisional nueva a ' . $a['email'] . '? Se cierran sus sesiones.') ?>
      <?php if ($a['totp']): ?><?= $action('reset-otp', 'Quitar 2FA', 'rotate-ccw', '¿Quitar la verificación en dos pasos de ' . $a['email'] . '? (p. ej. si ha perdido el móvil)') ?><?php endif ?>
      <?php if ($a['locked']): ?><?= $action('unlock', 'Desbloquear', 'lock') ?><?php endif ?>
      <?= $action('logout', 'Cerrar sesiones', 'log-out') ?>
      <?= $a['active'] ? $action('disable', 'Desactivar', 'power', '¿Desactivar ' . $a['email'] . '? No podrá entrar en ninguna aplicación con AFI Login.') : $action('enable', 'Activar', 'play') ?>
      <?= $action('delete', 'Eliminar', 'trash-2', '¿Eliminar la cuenta ' . $a['email'] . ' para siempre? Las aplicaciones la seguirán teniendo vinculada pero no podrá entrar con AFI. Si dudas, desactívala.', 'cs-btn-danger') ?>
    </div>
  </div>
  <?php endif ?>
</div>

<div class="cs-card">
  <div class="cs-card-head"><h2><?= $this->icon('key-round') ?> Accesos</h2><span class="cs-muted cs-small">Manda el más concreto: instalación &gt; aplicación &gt; todas.</span></div>
  <?php if (!$grants): ?>
    <div class="cs-empty">No puede entrar en ninguna aplicación.</div>
  <?php else: ?>
    <div class="cs-table-wrap">
      <table class="cs-table">
        <thead><tr><th>Puede entrar en</th><th>Rol</th><th>Desde</th><?php if ($canManage): ?><th></th><?php endif ?></tr></thead>
        <tbody>
          <?php foreach ($grants as $g): $target = $g['client_id'] !== null ? 'client:' . $g['client_id'] : 'app:' . $g['app']; ?>
            <tr>
              <td><?= $targetLabel($g) ?></td>
              <td><span class="cs-badge"><?= $this->e($g['role']) ?></span></td>
              <td class="cs-nowrap"><?= $this->time($g['created_at']) ?></td>
              <?php if ($canManage): ?>
                <td class="cs-right">
                  <form method="post" action="<?= $this->url('afi-grant-delete') ?>" data-confirm="¿Quitar este acceso?">
                    <?= $this->csrfField() ?><input type="hidden" name="sub" value="<?= $this->e($a['sub']) ?>"><input type="hidden" name="email" value="<?= $this->e($a['email']) ?>"><input type="hidden" name="target" value="<?= $this->e($target) ?>">
                    <button class="cs-btn cs-btn-sm" type="submit"><?= $this->icon('x') ?> Quitar</button>
                  </form>
                </td>
              <?php endif ?>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
  <?php endif ?>
  <?php if ($canManage): ?>
    <form class="cs-toolbar" method="post" action="<?= $this->url('afi-grant-save') ?>" style="border-top:1px solid var(--border);border-bottom:0">
      <?= $this->csrfField() ?><input type="hidden" name="sub" value="<?= $this->e($a['sub']) ?>"><input type="hidden" name="email" value="<?= $this->e($a['email']) ?>">
      <select class="cs-input cs-select" name="target" required aria-label="A qué da acceso" style="max-width:340px">
        <option value="">Dar acceso a…</option>
        <?php if ($clients): ?>
          <optgroup label="Una instalación">
            <?php foreach ($clients as $c): ?><option value="client:<?= $this->e($c['client_id']) ?>"><?= $this->e($c['name']) ?> (<?= $this->e($c['app']) ?>)</option><?php endforeach ?>
          </optgroup>
        <?php endif ?>
        <?php if ($a['type'] === 'staff'): ?>
          <optgroup label="Todas las instalaciones de">
            <?php foreach ($apps as $id => $name): ?><option value="app:<?= $this->e($id) ?>"><?= $this->e($name) ?></option><?php endforeach ?>
          </optgroup>
          <option value="app:*">Todas las aplicaciones</option>
        <?php endif ?>
      </select>
      <input class="cs-input" name="role" value="admin" list="afi-roles" required pattern="[a-z0-9_-]{1,32}" aria-label="Rol" style="max-width:140px">
      <datalist id="afi-roles"><?php foreach ($roles as $r): ?><option value="<?= $this->e($r) ?>"><?php endforeach ?></datalist>
      <button class="cs-btn cs-btn-primary" type="submit"><?= $this->icon('plus') ?> Dar acceso</button>
      <?php if ($a['type'] !== 'staff'): ?><span class="cs-muted cs-small">A los clientes, solo instalaciones concretas.</span><?php endif ?>
    </form>
  <?php endif ?>
</div>

<?php if ($sessions): ?>
<div class="cs-card">
  <div class="cs-card-head"><h2><?= $this->icon('log-out') ?> Sesiones abiertas en el login</h2></div>
  <div class="cs-table-wrap">
    <table class="cs-table">
      <thead><tr><th>Desde</th><th>IP</th><th>Navegador</th><th>Última actividad</th></tr></thead>
      <tbody>
        <?php foreach ($sessions as $s): ?>
          <tr>
            <td class="cs-nowrap"><?= $this->time($s['created_at']) ?><?= str_contains($s['amr'], 'otp') ? ' <span class="cs-badge cs-badge-success">2FA</span>' : '' ?></td>
            <td class="cs-mono"><?= $this->e($s['ip']) ?></td>
            <td class="cs-small cs-muted"><?= $this->e(mb_strimwidth($s['user_agent'], 0, 80, '…')) ?></td>
            <td class="cs-nowrap"><?= $this->time($s['last_seen_at']) ?></td>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif ?>

<div class="cs-card">
  <div class="cs-card-head"><h2><?= $this->icon('history') ?> Registro</h2><span class="cs-muted cs-small">Últimos 50 movimientos en AFI Login</span></div>
  <?php if (!$audit): ?>
    <div class="cs-empty">Sin movimientos.</div>
  <?php else: ?>
    <div class="cs-table-wrap">
      <table class="cs-table">
        <thead><tr><th>Cuándo</th><th>Qué</th><th>Aplicación</th><th>IP</th><th>Detalle</th></tr></thead>
        <tbody>
          <?php foreach ($audit as $r): $bad = in_array($r['event'], ['login_failed', 'login_locked', 'otp_failed', 'authorize_denied', 'token_reused'], true); ?>
            <tr>
              <td class="cs-nowrap"><?= $this->time($r['at']) ?></td>
              <td class="<?= $bad ? 'cs-c-warning' : '' ?>"><?= $this->e($events[$r['event']] ?? $r['event']) ?></td>
              <td><?= $r['client_id'] ? $this->e($clients[$r['client_id']]['name'] ?? $r['client_id']) : '' ?></td>
              <td class="cs-mono cs-small"><?= $this->e($r['ip'] ?? '') ?></td>
              <td class="cs-small cs-muted"><?php if (is_array($r['detail'])): foreach ($r['detail'] as $k => $v): ?><?= $this->e($k) ?>: <?= $this->e(is_scalar($v) ? (string) $v : (is_array($v) && array_is_list($v) ? implode(', ', array_map('strval', $v)) : json_encode($v, JSON_UNESCAPED_UNICODE))) ?> <?php endforeach; endif ?></td>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
  <?php endif ?>
</div>
