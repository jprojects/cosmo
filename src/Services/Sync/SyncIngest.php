<?php
declare(strict_types=1);

namespace Cosmo\Services\Sync;

use Cosmo\Core\HttpException;

/**
 * Lo que reciben las rutas de la API de ingesta (/api/v1/…), ya autenticada la web. Valida todo lo que llega,
 * enmascara los extractos (segunda pasada) y registra sola las integraciones que aún no existen.
 */
final class SyncIngest
{
    public const MAX_EVENTS = 500;
    private const MAX_META = 8192;

    public function __construct(private readonly SyncStore $store, private readonly SyncAlerts $alerts, private readonly array $config)
    {
    }

    /** POST /runs/start {run_uuid, integration, trigger, started_at, meta} */
    public function start(array $site, array $b): array
    {
        $uuid = self::uuid($b);
        $code = self::code($b);
        $trigger = (string) ($b['trigger'] ?? 'cron');
        if (!isset(SyncStore::TRIGGERS[$trigger])) {
            throw new HttpException(422, 'trigger: cron, manual, webhook o panel');
        }
        $this->store->touchIntegration($site['id'], $code, static function (array $i): array {
            if (in_array($i['last_status'], [null, 'stale'], true)) {
                $i['last_status'] = 'running';
            }
            return $i;
        });
        [$run, $created] = $this->store->openRun($site['id'], $code, $uuid, $trigger, SyncStore::clientTime($b['started_at'] ?? null), self::meta($b));
        $this->own($site, $run);
        return ['ok' => true, 'run_uuid' => $uuid, 'created' => $created];
    }

    /** POST /runs/events {run_uuid, integration, events: [...]} */
    public function events(array $site, array $b): array
    {
        $uuid = self::uuid($b);
        $raw = $b['events'] ?? null;
        if (!is_array($raw) || !array_is_list($raw) || !$raw) {
            throw new HttpException(422, 'events: lista de eventos');
        }
        if (count($raw) > self::MAX_EVENTS) {
            throw new HttpException(422, 'Como mucho ' . self::MAX_EVENTS . ' eventos por petición');
        }
        $events = array_map(self::event(...), $raw);
        $run = $this->store->run($uuid);
        if ($run === null) {
            // Se perdió el start: se crea con lo que hay
            $code = self::code($b);
            $this->store->touchIntegration($site['id'], $code);
            [$run] = $this->store->openRun($site['id'], $code, $uuid, (string) ($b['trigger'] ?? 'cron'), $events[0]['created_at']);
        }
        $this->own($site, $run);
        if (!empty($run['expired'])) {
            throw new HttpException(409, 'Esa ejecución es demasiado antigua');
        }
        $this->store->addEvents($run, $events);
        return ['ok' => true, 'received' => count($events)];
    }

    /** POST /runs/finish {run_uuid, integration, status, finished_at, duration_ms, items_*, error_message, meta} */
    public function finish(array $site, array $b): array
    {
        $uuid = self::uuid($b);
        $finishedAt = SyncStore::clientTime($b['finished_at'] ?? null);
        $duration = self::int($b, 'duration_ms', 0, 2_000_000_000);
        $run = $this->store->run($uuid);
        if ($run === null) {
            // Se perdió el start: se crea igualmente (inicio = fin - duración)
            $code = self::code($b);
            $this->store->touchIntegration($site['id'], $code);
            $started = $duration !== null
                ? SyncStore::clientTime((new \DateTimeImmutable($finishedAt))->modify('-' . (int) round($duration / 1000) . ' seconds')->format(DATE_ATOM))
                : $finishedAt;
            [$run] = $this->store->openRun($site['id'], $code, $uuid, (string) ($b['trigger'] ?? 'cron'), $started);
        }
        $this->own($site, $run);
        if (!empty($run['expired'])) {
            throw new HttpException(409, 'Esa ejecución es demasiado antigua');
        }

        $data = ['finished_at' => $finishedAt, 'duration_ms' => $duration ?? max(0, (int) round((strtotime($finishedAt) - strtotime((string) $run['started_at'])) * 1000))];
        $ok = self::int($b, 'items_ok', 0, PHP_INT_MAX);
        $failed = self::int($b, 'items_failed', 0, PHP_INT_MAX);
        if ($ok !== null || $failed !== null) {
            $data['items_ok'] = $ok ?? 0;
            $data['items_failed'] = $failed ?? 0;
            $data['items_total'] = self::int($b, 'items_total', 0, PHP_INT_MAX) ?? ($data['items_ok'] + $data['items_failed']);
        }
        $error = isset($b['error_message']) && is_scalar($b['error_message']) && trim((string) $b['error_message']) !== ''
            ? Mask::cut(Mask::text(trim((string) $b['error_message'])), 2000) : null;
        $data['error_message'] = $error;
        $status = (string) ($b['status'] ?? '');
        if (!in_array($status, ['ok', 'warning', 'error'], true)) {
            $status = $error !== null ? 'error' : ((($data['items_failed'] ?? $run['seen_failed']) > 0) ? 'warning' : 'ok');
        }
        $data['status'] = $status;
        if ($meta = self::meta($b)) {
            $data['meta'] = array_merge((array) ($run['meta'] ?? []), $meta);
        }
        $run = $this->store->closeRun($run, $data);
        $this->afterRun($run);
        return ['ok' => true, 'status' => $status];
    }

    /** POST /heartbeat {integration, message?}: «estoy vivo» de procesos largos o daemons, sin ejecución */
    public function heartbeat(array $site, array $b): array
    {
        $code = self::code($b);
        $integration = $this->store->touchIntegration($site['id'], $code, static function (array $i): array {
            $i['heartbeat_at'] = SyncStore::now();
            if ($i['last_status'] === 'stale') {
                $i['last_status'] = $i['last_run_at'] ? 'ok' : null;
            }
            return $i;
        });
        if ($integration['active']) {
            $this->alerts->recover($integration, null, ['stale']);
        }
        return ['ok' => true];
    }

    /** Estado de la integración, alertas y umbrales después de cerrar una ejecución. */
    public function afterRun(array $run): void
    {
        $th = (array) ($this->config['threshold'] ?? []);
        $keep = max(20, (int) ($th['runs'] ?? 10));
        $integration = $this->store->touchIntegration($run['site'], $run['code'], static function (array $i) use ($run, $keep): array {
            // Una ejecución vieja que llega tarde no pisa el estado de una más reciente
            if ($i['last_run_at'] === null || strcmp((string) $run['finished_at'], (string) $i['last_run_at']) >= 0) {
                $i['last_run_at'] = $run['finished_at'];
                $i['last_status'] = $run['status'];
                $i['last_run'] = $run['uuid'];
                $i['last_run_d'] = $run['d'];
            }
            if ($run['status'] === 'ok') {
                $i['last_ok_at'] = max((string) $i['last_ok_at'], (string) $run['finished_at']);
            }
            $i['recent'] = array_slice(array_merge((array) $i['recent'], [[$run['status'], (int) $run['duration_ms'], (int) $run['items_failed']]]), -$keep);
            return $i;
        });
        if (!$integration['active']) {
            return;
        }

        if ($run['status'] === 'error') {
            $this->alerts->raise($integration, 'error', $run['error_message'] ?: 'La ejecución ha terminado con error', $run);
            return;
        }
        $this->alerts->recover($integration, $run, $run['status'] === 'ok' ? null : ['error', 'stale']);

        // Umbrales
        $recent = (array) $integration['recent'];
        $n = max(2, (int) ($th['runs'] ?? 10));
        $pct = (int) ($th['failed_pct'] ?? 50);
        $last = array_slice($recent, -$n);
        if ($pct > 0 && count($last) >= $n) {
            $bad = count(array_filter($last, static fn ($r) => $r[0] !== 'ok'));
            if ($bad * 100 / $n >= $pct && $run['status'] !== 'ok') {
                $this->alerts->raise($integration, 'threshold', "$bad de las últimas $n ejecuciones han tenido fallos", $run);
            }
        }
        $factor = (float) ($th['slow_factor'] ?? 3);
        $previous = array_slice($recent, 0, -1);
        if ($factor > 0 && count($previous) >= 5) {
            $avg = array_sum(array_column($previous, 1)) / count($previous);
            $duration = (int) $run['duration_ms'];
            if ($avg > 0 && $duration > $factor * $avg && $duration > 30_000) {
                $this->alerts->raise($integration, 'threshold', sprintf('Ha tardado %s (la media es %s)', self::secs($duration), self::secs((int) $avg)), $run);
            }
        }
    }

    // ------------------------------------------------------------------ validación

    private function own(array $site, array $run): void
    {
        if ($run['site'] !== $site['id']) {
            throw new HttpException(409, 'Ese run_uuid es de otra web');
        }
    }

    private static function uuid(array $b): string
    {
        $uuid = strtolower((string) ($b['run_uuid'] ?? ''));
        if (!preg_match(SyncStore::UUID_RE, $uuid)) {
            throw new HttpException(422, 'run_uuid: UUID no válido');
        }
        return $uuid;
    }

    private static function code(array $b): string
    {
        $code = strtolower(trim((string) ($b['integration'] ?? '')));
        if (!preg_match(SyncStore::CODE_RE, $code)) {
            throw new HttpException(422, 'integration: código de 1 a 80 caracteres (a-z, 0-9, _ . -)');
        }
        return $code;
    }

    private static function int(array $b, string $key, int $min, int $max): ?int
    {
        if (!isset($b[$key]) || $b[$key] === '') {
            return null;
        }
        if (!is_numeric($b[$key]) || (int) $b[$key] < $min || (int) $b[$key] > $max) {
            throw new HttpException(422, "$key: número no válido");
        }
        return (int) $b[$key];
    }

    private static function meta(array $b): array
    {
        if (!isset($b['meta']) || $b['meta'] === null || $b['meta'] === []) {
            return [];
        }
        if (!is_array($b['meta'])) {
            throw new HttpException(422, 'meta: objeto');
        }
        $meta = Mask::array($b['meta']);
        if (strlen((string) json_encode($meta)) > self::MAX_META) {
            throw new HttpException(422, 'meta: como mucho 8 KB');
        }
        return $meta;
    }

    private static function event(mixed $e): array
    {
        if (!is_array($e)) {
            throw new HttpException(422, 'Cada evento es un objeto');
        }
        $ref = static function (mixed $v): ?string {
            if ($v === null || $v === '' || !is_scalar($v)) {
                return null;
            }
            return mb_substr(trim((string) $v), 0, 120) ?: null;
        };
        $excerpt = static fn (mixed $v): ?string => is_scalar($v) ? Mask::excerpt((string) $v) : (is_array($v) ? Mask::excerpt((string) json_encode($v, JSON_UNESCAPED_UNICODE)) : null);
        $level = (string) ($e['level'] ?? 'info');
        $status = isset($e['http_status']) && is_numeric($e['http_status']) ? (int) $e['http_status'] : null;
        $message = is_scalar($e['message'] ?? null) ? trim((string) $e['message']) : '';
        return [
            'level' => in_array($level, SyncStore::LEVELS, true) ? $level : 'info',
            'item' => isset($e['item']) && is_bool($e['item']) ? $e['item'] : null,
            'message' => Mask::cut(Mask::text($message !== '' ? $message : '(sin mensaje)'), 500),
            'local_ref' => $ref($e['local_ref'] ?? null),
            'remote_ref' => $ref($e['remote_ref'] ?? null),
            'http_status' => $status !== null && $status >= 100 && $status <= 599 ? $status : null,
            'request_excerpt' => $excerpt($e['request_excerpt'] ?? null),
            'response_excerpt' => $excerpt($e['response_excerpt'] ?? null),
            'retryable' => !empty($e['retryable']),
            'created_at' => SyncStore::clientTime($e['created_at'] ?? null),
        ];
    }

    private static function secs(int $ms): string
    {
        $s = (int) round($ms / 1000);
        return $s >= 60 ? intdiv($s, 60) . ' min ' . ($s % 60) . ' s' : $s . ' s';
    }
}
