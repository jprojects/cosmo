<?php
/** @var \Cosmo\Core\View $this */
/** @var array<string,array> $open */
/** @var array<string,array> $resolved */
/** @var array<string,array> $sites */
/** @var array<string,array> $integrations */
/** @var list<string> $channels canales configurados */
use Cosmo\Services\Sync\SyncAlerts;
use Cosmo\Services\Sync\SyncStore;

$name = fn (array $a) => ($sites[$a['site']]['name'] ?? $a['site']) . ' · ' . ($integrations[$a['key']]['label'] ?? $a['code']);
$typeBadge = fn (string $t) => '<span class="cs-badge cs-badge-' . ['error' => 'danger', 'stale' => 'danger', 'threshold' => 'warning', 'recovered' => 'success'][$t] . '">'
    . $this->e(SyncAlerts::TYPES[$t] ?? $t) . '</span>';
$channelList = fn (array $a) => $a['silenced'] ? '<span class="cs-muted">Silenciada</span>'
    : ($a['channels'] ? $this->e(implode(', ', array_map(static fn ($c) => SyncStore::CHANNELS[$c] ?? $c, $a['channels']))) : '<span class="cs-muted">—</span>');
?>
<?= $this->partial('sync/_tabs', ['openAlerts' => count($open)]) ?>

<?php if (!$channels): ?>
  <div class="cs-flash cs-flash-warning" style="margin-bottom:14px">No hay ningún canal de aviso configurado: las alertas solo se ven aquí. Configura el webhook (<code>notify</code>) o <code>sync.email</code>, <code>sync.telegram</code> o <code>sync.helpdesk</code> en <code>config.local.php</code>.</div>
<?php endif ?>

<div class="cs-card">
  <div class="cs-card-head"><h2>Abiertas</h2><span class="cs-muted cs-small">No se repiten mientras siguen abiertas: cuentan las veces y salen en un resumen periódico. Se resuelven solas con una ejecución correcta.</span></div>
  <?php if (!$open): ?>
    <div class="cs-empty"><?= $this->icon('circle-check', 'cs-c-success') ?><br>Ninguna alerta abierta.</div>
  <?php else: ?>
    <div class="cs-table-wrap">
      <table class="cs-table">
        <thead><tr><th>Integración</th><th>Tipo</th><th>Mensaje</th><th>Desde</th><th>Avisada por</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($open as $a): ?>
            <tr>
              <td><a href="<?= $this->url('sync-integration', ['key' => $a['key']]) ?>"><?= $this->e($name($a)) ?></a></td>
              <td><?= $typeBadge($a['type']) ?></td>
              <td class="cs-small"><?= $this->e($a['last_message'] ?? $a['message']) ?>
                <?php if ($a['count'] > 1): ?><span class="cs-muted">· <?= (int) $a['count'] ?> veces, la última <?= $this->time($a['last_at']) ?></span><?php endif ?>
                <?php $run = $a['last_run'] ?? $a['run']; if ($run): ?> · <a href="<?= $this->url('sync-run', $run) ?>">ejecución</a><?php endif ?>
                <?php if (!empty($a['issue']['url'])): ?> · <a href="<?= $this->e($a['issue']['url']) ?>" target="_blank" rel="noopener">incidencia #<?= (int) $a['issue']['id'] ?></a><?php endif ?></td>
              <td class="cs-nowrap"><?= $this->time($a['sent_at']) ?></td>
              <td class="cs-small"><?= $channelList($a) ?></td>
              <td class="cs-right cs-nowrap">
                <?php if ($this->can('operate')): ?>
                  <form method="post" action="<?= $this->url('sync-alert-resolve') ?>" style="display:inline">
                    <?= $this->csrfField() ?><input type="hidden" name="id" value="<?= $this->e($a['id']) ?>">
                    <button class="cs-btn cs-btn-sm" type="submit" title="Darla por resuelta sin esperar a una ejecución correcta"><?= $this->icon('check') ?> Resolver</button>
                  </form>
                  <form method="post" action="<?= $this->url('sync-silence') ?>" style="display:inline">
                    <?= $this->csrfField() ?><input type="hidden" name="key" value="<?= $this->e($a['key']) ?>"><input type="hidden" name="hours" value="24">
                    <input type="hidden" name="back" value="<?= $this->e($this->url('sync-alerts')) ?>">
                    <button class="cs-btn cs-btn-sm" type="submit" title="No avisar de esta integración durante 24 h"><?= $this->icon('bell-off') ?> 24 h</button>
                  </form>
                <?php endif ?>
              </td>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
  <?php endif ?>
</div>

<div class="cs-card">
  <div class="cs-card-head"><h2>Resueltas</h2></div>
  <?php if (!$resolved): ?>
    <div class="cs-empty">Ninguna todavía.</div>
  <?php else: ?>
    <div class="cs-table-wrap">
      <table class="cs-table">
        <thead><tr><th>Integración</th><th>Tipo</th><th>Mensaje</th><th>Desde</th><th>Resuelta</th><th>Avisada por</th></tr></thead>
        <tbody>
          <?php foreach ($resolved as $a): ?>
            <tr>
              <td><a href="<?= $this->url('sync-integration', ['key' => $a['key']]) ?>"><?= $this->e($name($a)) ?></a></td>
              <td><?= $typeBadge($a['type']) ?></td>
              <td class="cs-small"><?= $this->e($a['last_message'] ?? $a['message']) ?><?= $a['count'] > 1 ? ' <span class="cs-muted">· ' . (int) $a['count'] . ' veces</span>' : '' ?>
                <?php if (!empty($a['issue']['url'])): ?> · <a href="<?= $this->e($a['issue']['url']) ?>" target="_blank" rel="noopener">incidencia #<?= (int) $a['issue']['id'] ?></a><?php endif ?></td>
              <td class="cs-nowrap cs-small"><?= $this->e($this->datetime($a['sent_at'])) ?></td>
              <td class="cs-nowrap cs-small"><?= $this->e($this->datetime($a['resolved_at'])) ?> <span class="cs-muted"><?= $a['resolved_by'] === 'auto' ? '' : '· ' . $this->e((string) $a['resolved_by']) ?></span></td>
              <td class="cs-small"><?= $channelList($a) ?></td>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
  <?php endif ?>
</div>
