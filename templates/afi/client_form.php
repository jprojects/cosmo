<?php
/** @var \Cosmo\Core\View $this */
/** @var array $values */
/** @var array<string,string> $errors */
/** @var array<string,string> $apps */
/** @var array<string,string> $installations */
$v = static fn (string $k) => (string) ($values[$k] ?? '');
?>
<form class="cs-card" method="post" action="<?= $this->url('afi-client-save') ?>">
  <?= $this->csrfField() ?>
  <div class="cs-card-body">
    <?php if (isset($errors['form'])): ?><div class="cs-flash cs-flash-error" style="margin-bottom:14px"><?= $this->e($errors['form']) ?></div><?php endif ?>
    <div class="cs-form">
      <div class="cs-field is-half">
        <label for="c-name">Nombre</label>
        <input class="cs-input" id="c-name" name="name" value="<?= $this->e($v('name')) ?>" maxlength="190" required placeholder="Web FC Canigó">
        <span class="cs-help">Es lo que ve la persona en «Per entrar a …» y en su lista de aplicaciones.</span>
      </div>
      <div class="cs-field is-half">
        <label for="c-app">Aplicación</label>
        <select class="cs-select" id="c-app" name="app">
          <?php foreach ($apps as $id => $name): ?><option value="<?= $this->e($id) ?>" <?= $v('app') === $id ? 'selected' : '' ?>><?= $this->e($name) ?></option><?php endforeach ?>
        </select>
      </div>
      <div class="cs-field">
        <label for="c-inst">Instalación de Cosmo</label>
        <select class="cs-select" id="c-inst" name="cosmo_id">
          <option value="">Ninguna (p. ej. Cosmo o el SAT)</option>
          <?php foreach ($installations as $id => $name): ?><option value="<?= $this->e($id) ?>" <?= $v('cosmo_id') === $id ? 'selected' : '' ?>><?= $this->e($name) ?></option><?php endforeach ?>
        </select>
      </div>
      <div class="cs-field">
        <label for="c-redirect">URL de vuelta</label>
        <textarea class="cs-textarea cs-mono" id="c-redirect" name="redirect_uris" rows="2" required placeholder="https://web.cat/admin/afi-callback.php"><?= $this->e($v('redirect_uris')) ?></textarea>
        <span class="cs-help">Adónde vuelve el login con el código. Tiene que coincidir exactamente con la de la aplicación (https). Una por línea.</span>
      </div>
      <div class="cs-field">
        <label for="c-logout">URL después de salir</label>
        <textarea class="cs-textarea cs-mono" id="c-logout" name="post_logout_uris" rows="1"><?= $this->e($v('post_logout_uris')) ?></textarea>
        <span class="cs-help">Opcional: adónde puede volver al salir también de AFI Login.</span>
      </div>
      <div class="cs-field">
        <label for="c-home">URL para abrirla</label>
        <input class="cs-input cs-mono" id="c-home" name="home_url" value="<?= $this->e($v('home_url')) ?>" placeholder="https://web.cat/admin/">
        <span class="cs-help">El botón «Obre» de la lista de aplicaciones de la cuenta. Sin ella, la raíz del dominio.</span>
      </div>
      <div class="cs-form-actions">
        <span style="flex:1"></span>
        <a class="cs-btn" href="<?= $v('cosmo_id') !== '' ? $this->url('install', ['id' => $v('cosmo_id')]) : $this->url('afi', ['tab' => 'clients']) ?>">Cancelar</a>
        <button class="cs-btn cs-btn-primary" type="submit"><?= $this->icon('save') ?> Dar de alta</button>
      </div>
    </div>
  </div>
</form>
