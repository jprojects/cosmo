<?php
/** @var \Cosmo\Core\View $this */
/** @var array<string,array> $sites */
/** @var array<string,array> $integrations */
/** @var array{runs:int,success:?float,pending:int,alerts:int} $kpi */
/** @var array<int,array{ok:int,warning:int,error:int}> $hours */
/** @var array<string,array> $open */
/** @var ?string $tick */
use Cosmo\Services\Sync\SyncAlerts;

$bySite = [];
foreach ($integrations as $key => $i) {
    $bySite[$i['site']][$key] = $i;
}
$max = max(1, ...array_map(static fn ($h) => $h['ok'] + $h['warning'] + $h['error'], $hours));
$total48 = array_sum(array_map(static fn ($h) => $h['ok'] + $h['warning'] + $h['error'], $hours));
?>
<?php $this->slot('actions') ?>
  <a class="cs-btn" href="<?= $this->url('sync-search') ?>"><?= $this->icon('search') ?> Buscar referencia</a>
  <?php if ($this->can('manage')): ?>
    <a class="cs-btn cs-btn-primary" href="<?= $this->url('sync-site-edit') ?>"><?= $this->icon('plus') ?> Nueva web</a>
  <?php endif ?>
<?php $this->endSlot() ?>

<?= $this->partial('sync/_tabs', ['openAlerts' => $kpi['alerts']]) ?>

<?php if ($tick === null || strtotime($tick) < time() - 1800): ?>
  <div class="cs-flash cs-flash-warning" style="margin-bottom:14px"><?= $this->icon('clock') ?>
    <span>El cron de las sincronizaciones <?= $tick ? 'no pasa desde ' . $this->e($this->datetime($tick)) : 'no ha pasado nunca' ?>: sin él no hay avisos de caída ni de ejecuciones colgadas. <code>*/5 * * * * php bin/cron.php --sync --quiet</code></span></div>
<?php endif ?>

<div class="cs-stats">
  <div class="cs-stat"><div class="cs-stat-label"><?= $this->icon('activity') ?> Ejecuciones (24 h)</div><div class="cs-stat-value"><?= $kpi['runs'] ?></div></div>
  <div class="cs-stat <?= $kpi['success'] === null ? '' : ($kpi['success'] >= 95 ? 'is-success' : ($kpi['success'] >= 80 ? 'is-warning' : 'is-danger')) ?>">
    <div class="cs-stat-label"><?= $this->icon('circle-check') ?> Correctas (24 h)</div>
    <div class="cs-stat-value"><?= $kpi['success'] === null ? '—' : $this->e(number_format($kpi['success'], $kpi['success'] < 100 ? 1 : 0, ',', '.')) . ' %' ?></div>
  </div>
  <div class="cs-stat <?= $kpi['pending'] ? 'is-warning' : '' ?>" title="Registros con fallo en la última ejecución de cada integración">
    <div class="cs-stat-label"><?= $this->icon('triangle-alert') ?> Registros fallidos pendientes</div><div class="cs-stat-value"><?= $kpi['pending'] ?></div>
  </div>
  <a class="cs-stat <?= $kpi['alerts'] ? 'is-danger' : '' ?>" href="<?= $this->url('sync-alerts') ?>" style="color:inherit;text-decoration:none">
    <div class="cs-stat-label"><?= $this->icon('bell') ?> Alertas abiertas</div><div class="cs-stat-value"><?= $kpi['alerts'] ?></div>
  </a>
</div>

<div class="cs-card">
  <div class="cs-card-head">
    <h2>Ejecuciones por hora · últimas 48 h</h2>
    <span class="cs-legend">
      <span><i class="cs-swatch cs-swatch-ok"></i>Correctas</span>
      <span><i class="cs-swatch cs-swatch-warning"></i>Con fallos</span>
      <span><i class="cs-swatch cs-swatch-error"></i>Error</span>
    </span>
  </div>
  <div class="cs-card-body">
    <?php if ($total48 === 0): ?>
      <div class="cs-empty">Ninguna ejecución en las últimas 48 h.</div>
    <?php else: ?>
      <div class="cs-hbars" role="img" aria-label="Ejecuciones por hora en las últimas 48 horas: <?= $total48 ?> en total">
        <?php foreach ($hours as $t => $h):
            $n = $h['ok'] + $h['warning'] + $h['error'];
            $tip = date('d/m H:00', $t) . ' · ' . $n . ($n === 1 ? ' ejecución' : ' ejecuciones')
                . ($n ? ': ' . $h['ok'] . ' correctas, ' . $h['warning'] . ' con fallos, ' . $h['error'] . ' con error' : ''); ?>
          <a class="cs-hbar" href="<?= $this->url('sync-runs', ['from' => date('Y-m-d', $t), 'to' => date('Y-m-d', $t)]) ?>" title="<?= $this->e($tip) ?>" aria-label="<?= $this->e($tip) ?>">
            <span class="cs-hbar-stack" style="height:<?= round($n * 100 / $max, 1) ?>%">
              <?php foreach (['error', 'warning', 'ok'] as $s): if ($h[$s]): ?>
                <span class="cs-hbar-<?= $s ?>" style="flex-grow:<?= $h[$s] ?>"></span>
              <?php endif; endforeach ?>
            </span>
          </a>
        <?php endforeach ?>
      </div>
      <div class="cs-hbars-axis cs-muted cs-small">
        <span><?= $this->e(date('d/m H:00', array_key_first($hours))) ?></span>
        <span>máx. <?= $max ?>/h</span>
        <span>ahora</span>
      </div>
    <?php endif ?>
  </div>
</div>

<?php if ($open): ?>
  <div class="cs-card">
    <div class="cs-card-head"><h2><?= $this->icon('bell', 'cs-c-danger') ?> Alertas abiertas</h2><a class="cs-btn cs-btn-sm" href="<?= $this->url('sync-alerts') ?>">Ver todas</a></div>
    <ul class="cs-warnings">
      <?php foreach (array_slice($open, 0, 8) as $a): $i = $integrations[$a['key']] ?? null; ?>
        <li><?= $this->icon($a['type'] === 'stale' ? 'clock' : 'circle-x', $a['type'] === 'threshold' ? 'cs-c-warning' : 'cs-c-danger') ?>
          <span><strong><?= $this->e(($sites[$a['site']]['name'] ?? $a['site']) . ' · ' . ($i['label'] ?? $a['code'])) ?></strong>
            · <?= $this->e(SyncAlerts::TYPES[$a['type']] ?? $a['type']) ?>: <?= $this->e($a['last_message'] ?? $a['message']) ?>
            <span class="cs-muted cs-small">· <?= $this->time($a['sent_at']) ?><?= $a['count'] > 1 ? ' · ' . (int) $a['count'] . ' veces' : '' ?></span></span></li>
      <?php endforeach ?>
    </ul>
  </div>
<?php endif ?>

<?php if (!$sites): ?>
  <div class="cs-card"><div class="cs-empty"><?= $this->icon('arrow-left-right') ?><br>
    Aún no hay ninguna web. Da de alta la primera, instala <code>SyncLogger.php</code> en ella con su token y sus sincronizaciones aparecerán aquí solas.</div></div>
<?php endif ?>

<div class="cs-sitegrid">
  <?php foreach ($sites as $id => $site): $list = $bySite[$id] ?? []; ?>
    <div class="cs-card">
      <div class="cs-card-head">
        <h2><?= $this->e($site['name']) ?><?php if (!$site['active']): ?> <span class="cs-badge">Desactivada</span><?php endif ?></h2>
        <a class="cs-btn cs-btn-sm cs-btn-ghost" href="<?= $this->url('sync-runs', ['site' => $id]) ?>" title="Ejecuciones de esta web"><?= $this->icon('list') ?></a>
      </div>
      <?php if (!$list): ?>
        <div class="cs-card-body cs-muted cs-small">Todavía no ha informado de ninguna sincronización.</div>
      <?php else: ?>
        <ul class="cs-semaphore">
          <?php foreach ($list as $key => $i): ?>
            <li class="<?= $i['active'] ? '' : 'is-off' ?>">
              <a href="<?= $i['last_run'] ? $this->url('sync-run', ['uuid' => $i['last_run'], 'd' => $i['last_run_d']]) : $this->url('sync-integration', ['key' => $key]) ?>">
                <span class="cs-semaphore-name"><?= $this->e($i['label']) ?>
                  <?php if ($i['target'] !== ''): ?><span class="cs-muted cs-small">→ <?= $this->e($i['target']) ?></span><?php endif ?>
                  <?php if (SyncAlerts::silenced($i)): ?><?= $this->icon('bell-off', 'cs-icon-sm cs-muted') ?><?php endif ?></span>
                <span class="cs-muted cs-small cs-nowrap"><?= $i['last_run_at'] ? $this->time($i['last_run_at']) : '' ?></span>
                <?= $i['active'] ? $this->syncStatus($i['last_status']) : '<span class="cs-badge">Inactiva</span>' ?>
              </a>
            </li>
          <?php endforeach ?>
        </ul>
      <?php endif ?>
    </div>
  <?php endforeach ?>
</div>
