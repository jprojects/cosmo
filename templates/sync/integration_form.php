<?php
/** @var \Cosmo\Core\View $this */
/** @var array $integration */
/** @var ?array $site */
/** @var array $values */
/** @var array<string,string> $errors */
/** @var list<string> $channels canales configurados */
/** @var array<string,array> $open */
/** @var list<array> $recent */
use Cosmo\Services\Sync\SyncAlerts;
use Cosmo\Services\Sync\SyncStore;

$v = static fn (string $k, mixed $default = '') => $values[$k] ?? $default;
$err = fn (string $k) => isset($errors[$k]) ? '<span class="cs-error">' . $this->e($errors[$k]) . '</span>' : '';
$cls = static fn (string $k, string $extra = '') => 'cs-field' . ($extra !== '' ? ' ' . $extra : '') . (isset($errors[$k]) ? ' has-error' : '');
$manage = $this->can('manage');
$key = $integration['key'];
$silenced = SyncAlerts::silenced($integration);
?>
<?php $this->slot('subtitle') ?>
  <?= $this->e($site['name'] ?? $integration['site']) ?> · <span class="cs-mono"><?= $this->e($integration['code']) ?></span> · <?= $integration['active'] ? $this->syncStatus($integration['last_status']) : 'Inactiva' ?>
<?php $this->endSlot() ?>
<?php $this->slot('actions') ?>
  <a class="cs-btn" href="<?= $this->url('sync-runs', ['key' => $key]) ?>"><?= $this->icon('list') ?> Ejecuciones</a>
  <?php if ($this->can('operate') && $site && $site['resync_url'] !== ''): ?>
    <form method="post" action="<?= $this->url('sync-resync') ?>" style="display:inline" data-busy="Relanzando…">
      <?= $this->csrfField() ?><input type="hidden" name="key" value="<?= $this->e($key) ?>">
      <input type="hidden" name="back" value="<?= $this->e($this->url('sync-integration', ['key' => $key])) ?>">
      <button class="cs-btn" type="submit" data-confirm="¿Relanzar «<?= $this->e($integration['label']) ?>» entera en la web?"><?= $this->icon('play') ?> Relanzar</button>
    </form>
  <?php endif ?>
<?php $this->endSlot() ?>

<?= $this->partial('sync/_tabs', ['openAlerts' => $openAlerts ?? 0]) ?>

<div class="cs-grid">
  <div>
    <form class="cs-card" method="post" action="<?= $this->url('sync-integration-save') ?>">
      <div class="cs-card-head"><h2>Configuración</h2></div>
      <?= $this->csrfField() ?>
      <input type="hidden" name="key" value="<?= $this->e($key) ?>">
      <div class="cs-card-body">
        <?php if ($integration['auto']): ?><div class="cs-flash cs-flash-info" style="margin-bottom:14px">Se ha dado de alta sola cuando la web ha informado de ella. Ponle nombre y, si se ejecuta con un cron, cada cuánto: así Cosmo avisará si deja de ejecutarse.</div><?php endif ?>
        <fieldset class="cs-form" <?= $manage ? '' : 'disabled' ?> style="border:0;padding:0;margin:0">
          <div class="<?= $cls('label', 'is-half') ?>">
            <label for="i-label">Nombre</label>
            <input class="cs-input" id="i-label" name="label" value="<?= $this->e($v('label')) ?>" maxlength="120" required placeholder="Pedidos → FactuSOL">
            <?= $err('label') ?>
          </div>
          <div class="<?= $cls('target', 'is-third') ?>">
            <label for="i-target">Sistema externo</label>
            <input class="cs-input" id="i-target" name="target" value="<?= $this->e($v('target')) ?>" maxlength="60" placeholder="factusol, campaign_monitor…">
            <?= $err('target') ?>
          </div>
          <div class="<?= $cls('direction', 'is-third') ?>">
            <label for="i-direction">Sentido</label>
            <select class="cs-select" id="i-direction" name="direction">
              <?php foreach (SyncStore::DIRECTIONS as $k => $label): ?><option value="<?= $k ?>" <?= $v('direction') === $k ? 'selected' : '' ?>><?= $this->e($label) ?></option><?php endforeach ?>
            </select>
          </div>
          <div class="<?= $cls('expected_every_min', 'is-third') ?>">
            <label for="i-every">Se ejecuta cada (min)</label>
            <input class="cs-input" id="i-every" name="expected_every_min" inputmode="numeric" value="<?= $this->e((string) $v('expected_every_min')) ?>" placeholder="Bajo demanda">
            <span class="cs-help">Vacío: bajo demanda, sin aviso de caída.</span>
            <?= $err('expected_every_min') ?>
          </div>
          <div class="<?= $cls('grace_min', 'is-third') ?>">
            <label for="i-grace">Margen (min)</label>
            <input class="cs-input" id="i-grace" name="grace_min" inputmode="numeric" value="<?= $this->e((string) $v('grace_min', 15)) ?>">
            <span class="cs-help">Avisa si pasa «cada» + margen sin ejecutarse.</span>
            <?= $err('grace_min') ?>
          </div>
          <div class="cs-field">
            <label>Avisos por</label>
            <div class="cs-actions">
              <?php foreach (SyncStore::CHANNELS as $k => $label): ?>
                <label class="cs-check"><input type="checkbox" name="alert_channels[]" value="<?= $k ?>" <?= in_array($k, (array) $v('alert_channels', []), true) ? 'checked' : '' ?>>
                  <?= $this->e($label) ?><?php if (!in_array($k, $channels, true)): ?> <span class="cs-muted cs-small">(sin configurar)</span><?php endif ?></label>
              <?php endforeach ?>
            </div>
            <span class="cs-help">Los canales se configuran en <code>sync</code> de <code>config.local.php</code> (el webhook es el de <code>notify</code>). La incidencia va al proyecto de SAT de la web.</span>
          </div>
          <div class="cs-field">
            <label class="cs-check"><input type="checkbox" name="active" value="1" <?= $v('active', true) ? 'checked' : '' ?>> Activa (desactivada: se siguen guardando sus ejecuciones, pero no avisa)</label>
          </div>
          <?php if ($manage): ?>
            <div class="cs-form-actions">
              <button class="cs-btn cs-btn-danger" type="submit" form="integration-delete" data-confirm="¿Eliminar la integración «<?= $this->e($integration['label']) ?>»? Sus ejecuciones se quedan hasta la retención; si la web vuelve a informar, se dará de alta otra vez."><?= $this->icon('trash-2') ?> Eliminar</button>
              <span style="flex:1"></span>
              <a class="cs-btn" href="<?= $this->url('sync-integrations') ?>">Cancelar</a>
              <button class="cs-btn cs-btn-primary" type="submit"><?= $this->icon('save') ?> Guardar</button>
            </div>
          <?php endif ?>
        </fieldset>
      </div>
    </form>
    <?php if ($manage): ?>
      <form id="integration-delete" method="post" action="<?= $this->url('sync-integration-delete') ?>" hidden><?= $this->csrfField() ?><input type="hidden" name="key" value="<?= $this->e($key) ?>"></form>
    <?php endif ?>
  </div>

  <div>
    <div class="cs-card">
      <div class="cs-card-head"><h2><?= $this->icon($silenced ? 'bell-off' : 'bell') ?> Avisos</h2></div>
      <div class="cs-card-body">
        <p style="margin-top:0"><?= $silenced ? 'Silenciados hasta el ' . $this->e($this->datetime($integration['silenced_until'])) . '. Las alertas se registran igual.' : 'Activos.' ?>
          <?= $open ? ' · <a href="' . $this->url('sync-alerts') . '">' . count($open) . ' abierta' . (count($open) > 1 ? 's' : '') . '</a>' : '' ?></p>
        <?php if ($this->can('operate')): ?>
          <form method="post" action="<?= $this->url('sync-silence') ?>" class="cs-input-group">
            <?= $this->csrfField() ?><input type="hidden" name="key" value="<?= $this->e($key) ?>">
            <input type="hidden" name="back" value="<?= $this->e($this->url('sync-integration', ['key' => $key])) ?>">
            <select class="cs-select" name="hours" style="width:auto">
              <?php foreach ([1 => '1 hora', 4 => '4 horas', 12 => '12 horas', 24 => '1 día', 72 => '3 días', 168 => '1 semana'] as $h => $label): ?><option value="<?= $h ?>"><?= $label ?></option><?php endforeach ?>
            </select>
            <button class="cs-btn" type="submit"><?= $this->icon('bell-off') ?> Silenciar</button>
            <?php if ($silenced): ?><button class="cs-btn" type="submit" name="hours" value="0"><?= $this->icon('bell') ?> Reactivar</button><?php endif ?>
          </form>
        <?php endif ?>
      </div>
    </div>

    <div class="cs-card">
      <div class="cs-card-head"><h2>Últimas ejecuciones</h2></div>
      <?php if (!$recent): ?>
        <div class="cs-card-body cs-muted cs-small">Ninguna en los últimos 14 días.</div>
      <?php else: ?>
        <table class="cs-table">
          <tbody>
            <?php foreach ($recent as $r): ?>
              <tr>
                <td class="cs-nowrap"><a href="<?= $this->url('sync-run', ['uuid' => $r['uuid'], 'd' => $r['d']]) ?>"><?= $this->e($this->datetime($r['started_at'])) ?></a></td>
                <td><?= $this->syncStatus($r['status']) ?></td>
                <td class="cs-right cs-small"><?= (int) $r['items_ok'] ?> / <span class="<?= $r['items_failed'] ? 'cs-c-danger' : '' ?>"><?= (int) $r['items_failed'] ?></span></td>
                <td class="cs-right cs-small cs-nowrap"><?= $this->e($this->duration(isset($r['duration_ms']) ? (int) $r['duration_ms'] : null)) ?></td>
              </tr>
            <?php endforeach ?>
          </tbody>
        </table>
      <?php endif ?>
    </div>
  </div>
</div>
