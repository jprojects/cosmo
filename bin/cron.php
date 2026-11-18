#!/usr/bin/env php
<?php
/**
 * Tareas periódicas: comprobar todas las instalaciones y hacer las copias programadas.
 *
 *   php bin/cron.php                 todo
 *   php bin/cron.php --check         solo comprobar
 *   php bin/cron.php --backups       solo copias programadas
 *   php bin/cron.php --sync          solo sincronizaciones (caídas, colgadas, resumen de alertas, retención)
 *   php bin/cron.php --quiet         sin salida salvo errores
 *
 * Crontab:
 *   *\/10 * * * * php /ruta/a/cosmo/bin/cron.php --check --backups --quiet
 *   *\/5 * * * *  php /ruta/a/cosmo/bin/cron.php --sync --quiet
 *
 * Las sincronizaciones tienen su propio bloqueo: una copia larga no retrasa sus avisos.
 *
 * Copias: diaria = una al día a partir de 'backup_hour'; semanal = cada 7 días a partir de esa hora.
 * Si una copia falla se reintenta pasada una hora. Nunca se ejecutan dos cron a la vez.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$config = require dirname(__DIR__) . '/src/bootstrap.php';

use Cosmo\Core\App;
use Cosmo\Core\Log;
use Cosmo\Services\Monitor;

$opts = getopt('', ['check', 'backups', 'sync', 'quiet']);
$all = !isset($opts['check']) && !isset($opts['backups']) && !isset($opts['sync']);
$doCheck = $all || isset($opts['check']);
$doBackups = $all || isset($opts['backups']);
$doSync = $all || isset($opts['sync']);
$quiet = isset($opts['quiet']);
$say = static function (string $line) use ($quiet): void {
    if (!$quiet) {
        echo '[' . date('H:i:s') . '] ' . $line . PHP_EOL;
    }
};

$app = new App($config);
$exit = 0;

if ($doSync) {
    $syncLock = fopen($app->storageDir('data') . '/sync-cron.lock', 'c');
    if ($syncLock && flock($syncLock, LOCK_EX | LOCK_NB)) {
        try {
            $r = $app->syncMonitor()->tick();
            $say(sprintf('Sincronizaciones: %d caídas nuevas, %d colgadas, %d alertas en el resumen%s',
                count($r['stale']), count($r['hung']), $r['reminders'],
                $r['pruned'] ? sprintf('; retención: %d días de eventos, %d de ejecuciones, %d alertas', $r['pruned']['events'], $r['pruned']['runs'], $r['pruned']['alerts']) : ''));
        } catch (\Throwable $e) {
            Log::error('Cron (sync): ' . $e->getMessage(), ['exception' => $e]);
            fwrite(STDERR, 'Error (sync): ' . $e->getMessage() . PHP_EOL);
            $exit = 1;
        } finally {
            flock($syncLock, LOCK_UN);
            fclose($syncLock);
        }
    } else {
        $say('Otro cron de sincronizaciones sigue en marcha');
    }
}
if (!$doCheck && !$doBackups) {
    exit($exit);
}

$lock = fopen($app->storageDir('data') . '/cron.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    $say('Otro cron sigue en marcha; salgo');
    exit($exit);
}
@set_time_limit(0);

try {
    if ($doCheck) {
        $snapshots = $app->monitor()->check(null, 'cron');
        $down = array_keys(array_filter($snapshots, static fn ($s) => !$s['ok']));
        $say(sprintf('Comprobadas %d, no responden %d%s', count($snapshots), count($down), $down ? ': ' . implode(', ', $down) : ''));
    }

    if ($doBackups) {
        $state = $app->store->read('schedule.json');
        $now = time();
        foreach ($app->installations()->all() as $id => $inst) {
            if ($inst['backup_schedule'] === 'off') {
                continue;
            }
            $last = isset($state[$id]['last_ok']) ? strtotime($state[$id]['last_ok']) : 0;
            $attempt = isset($state[$id]['last_attempt']) ? strtotime($state[$id]['last_attempt']) : 0;
            $todayAt = strtotime(date('Y-m-d') . sprintf(' %02d:00:00', (int) $inst['backup_hour']));
            $due = match ($inst['backup_schedule']) {
                'daily' => $now >= $todayAt && $last < $todayAt,
                'weekly' => (int) date('G') >= (int) $inst['backup_hour'] && $last < $now - 7 * 86400 + 3600,
                default => false,
            };
            if (!$due || ($attempt > $now - 3600 && $attempt > $last)) {
                continue;
            }
            $snap = $app->monitor()->snapshot($id);
            if (!($snap['ok'] ?? false) || !isset(Monitor::data($snap)['api'])) {
                $say("$id: copia pendiente, pero no responde o no tiene API remota");
                continue;
            }

            $say("$id: copia {$inst['backup_type']}…");
            $result = $app->operations()->backup($inst, $inst['backup_type'], (bool) $inst['backup_pull'], 'cron', 'Programada');
            foreach ($result['steps'] as $step) {
                $say("  " . ($step['ok'] ? '✓' : '✗') . ' ' . $step['text']);
            }
            $state = $app->store->update('schedule.json', static function (array $all) use ($id, $result): array {
                $all[$id]['last_attempt'] = date(DATE_ATOM);
                if ($result['ok']) {
                    $all[$id]['last_ok'] = date(DATE_ATOM);
                }
                return $all;
            });
            if (!$result['ok']) {
                $exit = 2;
            }
        }
    }
} catch (\Throwable $e) {
    Log::error('Cron: ' . $e->getMessage(), ['exception' => $e]);
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    $exit = 1;
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
exit($exit);
