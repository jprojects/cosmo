<?php
/** @var \Cosmo\Core\View $this */
/** @var ?array $account null = nueva */
/** @var array $values */
/** @var array<string,string> $errors */
/** @var string $clientDomain */
$v = static fn (string $k, string $default = '') => (string) ($values[$k] ?? $default);
$err = fn (string $k) => isset($errors[$k]) ? '<span class="cs-error">' . $this->e($errors[$k]) . '</span>' : '';
$cls = static fn (string $k, string $extra = '') => 'cs-field' . ($extra !== '' ? ' ' . $extra : '') . (isset($errors[$k]) ? ' has-error' : '');
$new = $account === null;
?>
<form class="cs-card" method="post" action="<?= $this->url('afi-account-save') ?>">
  <?= $this->csrfField() ?>
  <?php if (!$new): ?><input type="hidden" name="sub" value="<?= $this->e($account['sub']) ?>"><input type="hidden" name="email" value="<?= $this->e($account['email']) ?>"><?php endif ?>
  <div class="cs-card-body">
    <?php if ($errors): ?><div class="cs-flash cs-flash-error" style="margin-bottom:14px">Revisa los campos marcados</div><?php endif ?>
    <div class="cs-form">
      <?php if ($new): ?>
        <div class="cs-field">
          <label>Tipo</label>
          <label class="cs-check"><input type="radio" name="type" value="client" <?= $v('type', 'client') === 'client' ? 'checked' : '' ?>> Cliente: entra con <code>nom@<?= $this->e($clientDomain) ?></code> (sin buzón)</label>
          <label class="cs-check"><input type="radio" name="type" value="staff" <?= $v('type') === 'staff' ? 'checked' : '' ?>> Personal de AFI: entra con su email de AFI y la verificación en dos pasos es obligatoria</label>
        </div>
      <?php endif ?>
      <div class="<?= $cls('name', 'is-half') ?>">
        <label for="a-name">Nombre</label>
        <input class="cs-input" id="a-name" name="name" value="<?= $this->e($v('name')) ?>" maxlength="190" required <?= $new ? '' : 'autofocus' ?>>
        <?= $err('name') ?>
      </div>
      <div class="<?= $cls('email', 'is-half') ?>">
        <label for="a-email">Email para entrar</label>
        <?php if ($new): ?>
          <input class="cs-input cs-mono" id="a-email" name="email" value="<?= $this->e($v('email')) ?>" maxlength="190" required autocomplete="off" placeholder="anna.puig">
          <span class="cs-help">Sin @, se añade <code>@<?= $this->e($clientDomain) ?></code> a los clientes. No se puede cambiar después.</span>
        <?php else: ?>
          <input class="cs-input cs-mono" id="a-email" value="<?= $this->e($account['email']) ?>" disabled>
          <span class="cs-help">No se puede cambiar: si hace falta otro, crea una cuenta nueva.</span>
        <?php endif ?>
        <?= $err('email') ?>
      </div>
      <div class="<?= $cls('contact_email') ?>">
        <label for="a-contact">Email de contacto</label>
        <input class="cs-input" id="a-contact" name="contact_email" type="email" value="<?= $this->e($v('contact_email')) ?>" maxlength="190" placeholder="el email real (opcional)">
        <span class="cs-help">Es el que reciben las aplicaciones para los avisos (p. ej. las incidencias de Asteroid). Sin él, no reciben ninguno.<?= $new ? ' Al personal de AFI se le pone el mismo con el que entra.' : '' ?></span>
        <?= $err('contact_email') ?>
      </div>
      <?php if (!$new): ?>
        <div class="cs-field is-half">
          <label for="a-type">Tipo</label>
          <select class="cs-select" id="a-type" name="type">
            <option value="client" <?= $v('type') === 'client' ? 'selected' : '' ?>>Cliente</option>
            <option value="staff" <?= $v('type') === 'staff' ? 'selected' : '' ?>>Personal de AFI</option>
          </select>
        </div>
      <?php endif ?>
      <div class="cs-field">
        <label for="a-notes">Notas</label>
        <textarea class="cs-textarea" id="a-notes" name="notes" rows="2" maxlength="2000" placeholder="Para AFI: de qué cliente es, quién la pidió…"><?= $this->e($v('notes')) ?></textarea>
      </div>
      <div class="cs-form-actions">
        <span style="flex:1"></span>
        <a class="cs-btn" href="<?= $new ? $this->url('afi') : $this->url('afi-account', ['sub' => $account['sub']]) ?>">Cancelar</a>
        <button class="cs-btn cs-btn-primary" type="submit"><?= $this->icon('save') ?> <?= $new ? 'Crear cuenta' : 'Guardar' ?></button>
      </div>
      <?php if ($new): ?><p class="cs-help">Se crea con una contraseña provisional que verás una sola vez; la tendrá que cambiar al entrar. Los accesos se dan después.</p><?php endif ?>
    </div>
  </div>
</form>
