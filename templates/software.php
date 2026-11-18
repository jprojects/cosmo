<?php
/** @var \Cosmo\Core\View $this */
/** @var list<array{name:string,url:string,host:string,description:string,icon:string}> $items */
?>
<?php if (!$items): ?>
  <div class="cs-card"><div class="cs-empty">No hay ningún software en <code>software</code> de la configuración.</div></div>
<?php else: ?>
  <div class="cs-apps">
    <?php foreach ($items as $s): ?>
      <a class="cs-app-card" href="<?= $this->e($s['url']) ?>" target="_blank" rel="noopener">
        <span class="cs-app-icon"><?= $this->icon($s['icon']) ?: $this->icon('external-link') ?></span>
        <span class="cs-app-text">
          <strong><?= $this->e($s['name']) ?></strong>
          <?php if ($s['description'] !== ''): ?><span class="cs-app-desc"><?= $this->e($s['description']) ?></span><?php endif ?>
          <span class="cs-app-host"><?= $this->e($s['host']) ?> <?= $this->icon('external-link', 'cs-icon-sm') ?></span>
        </span>
      </a>
    <?php endforeach ?>
  </div>
<?php endif ?>
