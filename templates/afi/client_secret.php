<?php
/** @var \Cosmo\Core\View $this */
/** @var array $client */
/** @var ?array $inst */
/** @var string $snippet */
/** @var string $warning */
?>
<div class="cs-card">
  <div class="cs-card-body">
    <div class="cs-flash cs-flash-warning" style="margin-bottom:14px"><?= $this->icon('triangle-alert') ?> El secreto solo se ve ahora. <?= $this->e($warning) ?></div>
    <dl class="cs-kv">
      <dt>Aplicación</dt><dd><?= $this->e($client['name']) ?> · <?= $this->e($client['app']) ?><?= $inst ? ' · <a href="' . $this->url('install', ['id' => $inst['id']]) . '">' . $this->e($inst['name']) . '</a>' : '' ?></dd>
      <dt>client_id</dt><dd class="cs-mono"><?= $this->e($client['client_id']) ?></dd>
      <dt>URL de vuelta</dt><dd class="cs-mono"><?= $this->e(implode(' · ', $client['redirect_uris'])) ?></dd>
    </dl>
    <p class="cs-help" style="margin:14px 0 6px">En el <code>config.local.php</code> de la aplicación:</p>
    <div class="cs-snippet">
      <pre data-copy-text><?= $this->e($snippet) ?></pre>
      <button class="cs-btn cs-btn-sm" type="button" data-copy style="margin-top:6px"><?= $this->icon('copy') ?> Copiar</button>
    </div>
    <p class="cs-help" style="margin-top:12px">Después, da acceso a las cuentas desde su ficha (AFI Login → la cuenta → Accesos).</p>
    <div class="cs-actions" style="margin-top:14px">
      <a class="cs-btn cs-btn-primary" href="<?= $inst ? $this->url('install', ['id' => $inst['id']]) : $this->url('afi', ['tab' => 'clients']) ?>"><?= $this->icon('chevron-right') ?> Hecho</a>
    </div>
  </div>
</div>
