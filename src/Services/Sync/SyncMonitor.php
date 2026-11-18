<?php
declare(strict_types=1);

namespace Cosmo\Services\Sync;

/**
 * Tareas periódicas de las sincronizaciones (bin/cron.php, cada 5 minutos):
 *   - integración caída (stale): sin ejecución ni heartbeat en expected_every_min + grace_min
 *   - ejecución colgada: abierta más de 'hung_minutes' → error
 *   - resumen de las alertas abiertas cada 'reminder_hours'
 *   - retención, una vez al día a partir de las 3:00
 */
final class SyncMonitor
{
    public function __construct(
        private readonly SyncStore $store,
        private readonly SyncAlerts $alerts,
        private readonly SyncIngest $ingest,
        private readonly array $config,
    ) {
    }

    /** @return array{stale:list<string>,hung:list<string>,reminders:int,pruned:?array} */
    public function tick(): array
    {
        $hung = $this->hung();
        $stale = $this->stale();
        $reminders = $this->alerts->reminders((int) ($this->config['reminder_hours'] ?? 6));
        $pruned = null;
        $state = $this->store->state();
        if ((int) date('G') >= 3 && ($state['prune_day'] ?? '') !== date('Y-m-d')) {
            $pruned = $this->store->prune();
            $this->store->setState(['prune_day' => date('Y-m-d')]);
        }
        $this->store->setState(['tick_at' => date(DATE_ATOM)]);
        return ['stale' => $stale, 'hung' => $hung, 'reminders' => $reminders, 'pruned' => $pruned];
    }

    /** @return list<string> integraciones que han pasado a caídas */
    private function stale(): array
    {
        $now = time();
        $open = $this->store->openRuns();
        $out = [];
        foreach ($this->store->integrations() as $key => $i) {
            if (!$i['active'] || !$i['expected_every_min'] || !($site = $this->store->site($i['site'])) || !$site['active']) {
                continue;
            }
            // Última señal de vida: fin de ejecución, heartbeat o inicio de una que sigue abierta
            // (la fecha de alta solo cuenta si nunca ha dado señales: así una integración nueva que no arranca también avisa)
            $times = [strtotime((string) $i['last_run_at']), strtotime((string) $i['heartbeat_at'])];
            if (!array_filter($times)) {
                $times[] = strtotime((string) ($i['created_at'] ?? ''));
            }
            foreach ($open as $o) {
                if ($o['site'] === $i['site'] && $o['code'] === $i['code']) {
                    $times[] = strtotime((string) $o['started_at']);
                }
            }
            $last = max(array_map('intval', array_filter($times)) ?: [0]);
            $limit = $last + ((int) $i['expected_every_min'] + (int) $i['grace_min']) * 60;
            if ($last === 0 || $now <= $limit) {
                continue;
            }
            if ($i['last_status'] !== 'stale') {
                $this->store->touchIntegration($i['site'], $i['code'], static fn (array $x) => ['last_status' => 'stale'] + $x);
                $out[] = $key;
            }
            $this->alerts->raise($i, 'stale', sprintf('No se ha ejecutado desde el %s (se espera cada %d min, con %d de margen)',
                date('d/m/Y H:i', $last), $i['expected_every_min'], $i['grace_min']));
        }
        return $out;
    }

    /** @return list<string> uuid de las ejecuciones colgadas cerradas */
    private function hung(): array
    {
        $minutes = max(5, (int) ($this->config['hung_minutes'] ?? 120));
        $out = [];
        foreach ($this->store->openRuns() as $uuid => $o) {
            $started = strtotime((string) $o['started_at']);
            if ($started === false || time() - $started < $minutes * 60) {
                continue;
            }
            $run = $this->store->run((string) $uuid, $o['d']);
            if ($run === null || !empty($run['expired'])) {
                continue;
            }
            $run = $this->store->closeRun($run, [
                'status' => 'error',
                'finished_at' => SyncStore::now(),
                'duration_ms' => (time() - $started) * 1000,
                'error_message' => sprintf('Ejecución colgada: no ha terminado en %s', $minutes >= 60 ? round($minutes / 60, 1) . ' h' : $minutes . ' min'),
                'hung' => true,
            ]);
            $this->ingest->afterRun($run);
            $out[] = (string) $uuid;
        }
        return $out;
    }
}
