<?php
/** @var \Cosmo\Core\View $this */
/** @var array<string,array> $sites */
/** @var array<string,int> $counts */
use Cosmo\Services\Sync\SyncStore;
?>
<?php $this->slot('actions') ?>
  <a class="cs-btn" href="<?= $this->url('sync-client', ['f' => 'SyncLogger.php']) ?>"><?= $this->icon('download') ?> SyncLogger.php</a>
  <?php if ($this->can('manage')): ?>
    <a class="cs-btn cs-btn-primary" href="<?= $this->url('sync-site-edit') ?>"><?= $this->icon('plus') ?> Nueva web</a>
  <?php endif ?>
<?php $this->endSlot() ?>

<?= $this->partial('sync/_tabs', ['openAlerts' => $openAlerts ?? 0]) ?>

<div class="cs-card">
  <?php if (!$sites): ?>
    <div class="cs-empty">Aún no hay ninguna web. Cada web tiene su token para informar de sus sincronizaciones.</div>
  <?php else: ?>
    <div class="cs-table-wrap">
      <table class="cs-table">
        <thead><tr><th>Web</th><th>Plataforma</th><th class="cs-right">Integraciones</th><th>Token</th><th>Resync</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($sites as $id => $s): ?>
            <tr>
              <td>
                <div class="cs-row-name"><?= $this->e($s['name']) ?><?php if (!$s['active']): ?> <span class="cs-badge">Desactivada</span><?php endif ?></div>
                <div class="cs-row-sub"><a href="<?= $this->e($s['url']) ?>" target="_blank" rel="noopener"><?= $this->e(preg_replace('~^https?://~', '', $s['url'])) ?></a></div>
              </td>
              <td><?= $this->e(SyncStore::PLATFORMS[$s['platform']] ?? $s['platform']) ?></td>
              <td class="cs-right"><a href="<?= $this->url('sync-integrations', ['site' => $id]) ?>"><?= (int) ($counts[$id] ?? 0) ?></a></td>
              <td class="cs-mono cs-small">…<?= $this->e((string) $s['token_hint']) ?></td>
              <td><?= $s['resync_url'] !== '' ? '<span class="cs-badge cs-badge-success">Sí</span>' : '<span class="cs-muted">—</span>' ?></td>
              <td class="cs-right cs-nowrap">
                <a class="cs-btn cs-btn-sm" href="<?= $this->url('sync-runs', ['site' => $id]) ?>"><?= $this->icon('list') ?> Ejecuciones</a>
                <?php if ($this->can('manage')): ?><a class="cs-btn cs-btn-sm" href="<?= $this->url('sync-site-edit', ['id' => $id]) ?>"><?= $this->icon('pencil') ?> Editar</a><?php endif ?>
              </td>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
  <?php endif ?>
</div>
