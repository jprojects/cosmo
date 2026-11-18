<?php
declare(strict_types=1);

namespace Cosmo\Services\Sync;

/**
 * Alertas de las sincronizaciones. Antispam: mientras una alerta (integración + tipo) sigue abierta no se repite
 * (cuenta las veces); las abiertas salen en un resumen cada 'reminder_hours'. Una ejecución correcta las resuelve y
 * avisa de que se ha recuperado. Con la integración silenciada, se registran pero no se avisa.
 */
final class SyncAlerts
{
    public const TYPES = ['error' => 'Error', 'stale' => 'Caída', 'threshold' => 'Umbral', 'recovered' => 'Recuperada'];

    public function __construct(
        private readonly SyncStore $store,
        private readonly Channels $channels,
        private readonly ?string $publicUrl,
    ) {
    }

    /** @return array<string,array> alertas abiertas (de una integración o todas) */
    public function open(?string $key = null): array
    {
        return array_filter($this->store->alerts(), static fn ($a) => empty($a['resolved_at']) && ($key === null || $a['key'] === $key));
    }

    public function raise(array $integration, string $type, string $message, ?array $run = null): void
    {
        $now = SyncStore::now();
        $key = $integration['key'];
        $repeated = false;
        $alert = null;
        $this->store->updateAlerts(static function (array $all) use ($key, $type, $message, $run, $now, $integration, &$repeated, &$alert): array {
            foreach ($all as $id => $a) {
                if ($a['key'] === $key && $a['type'] === $type && empty($a['resolved_at'])) {
                    $all[$id]['count'] = (int) ($a['count'] ?? 1) + 1;
                    $all[$id]['last_at'] = $now;
                    $all[$id]['last_message'] = $message;
                    if ($run) {
                        $all[$id]['last_run'] = ['uuid' => $run['uuid'], 'd' => $run['d']];
                    }
                    $repeated = true;
                    return $all;
                }
            }
            $id = bin2hex(random_bytes(6));
            $alert = $all[$id] = ['id' => $id, 'key' => $key, 'site' => $integration['site'], 'code' => $integration['code'],
                'type' => $type, 'message' => mb_substr($message, 0, 500), 'sent_at' => $now, 'last_at' => $now, 'count' => 1,
                'run' => $run ? ['uuid' => $run['uuid'], 'd' => $run['d']] : null, 'channels' => [], 'issue' => null,
                'silenced' => self::silenced($integration), 'resolved_at' => null, 'resolved_by' => null];
            return $all;
        });
        if ($repeated || $alert === null || $alert['silenced']) {
            return;
        }

        $title = $this->title($integration, self::TYPES[$type]);
        $link = $run ? $this->link('sync-run', ['uuid' => $run['uuid'], 'd' => $run['d']]) : $this->link('sync-integration', ['key' => $key]);
        $wanted = (array) $integration['alert_channels'];
        $sent = $this->channels->send($wanted, $type === 'stale' ? 'warning' : 'error', $title, $message, $link);
        $issue = null;
        if (in_array('helpdesk', $wanted, true)) {
            $site = $this->store->site($integration['site']);
            $issue = $this->channels->incident('Sync ' . $title, $message, $link, isset($site['helpdesk_project']) ? (int) $site['helpdesk_project'] : null);
            if ($issue) {
                $sent[] = 'helpdesk';
            }
        }
        $this->store->updateAlerts(static function (array $all) use ($alert, $sent, $issue): array {
            if (isset($all[$alert['id']])) {
                $all[$alert['id']]['channels'] = $sent;
                $all[$alert['id']]['issue'] = $issue;
            }
            return $all;
        });
    }

    /**
     * Una ejecución correcta (o un heartbeat): resuelve las alertas abiertas de la integración (de los tipos $types, o
     * todas) y avisa de que se ha recuperado.
     */
    public function recover(array $integration, ?array $run = null, ?array $types = null): void
    {
        $now = SyncStore::now();
        $resolved = [];
        $this->store->updateAlerts(static function (array $all) use ($integration, $run, $now, $types, &$resolved): array {
            foreach ($all as $id => $a) {
                if ($a['key'] === $integration['key'] && empty($a['resolved_at']) && ($types === null || in_array($a['type'], $types, true))) {
                    $all[$id]['resolved_at'] = $now;
                    $all[$id]['resolved_by'] = 'auto';
                    $resolved[] = $a;
                }
            }
            if ($resolved) {
                $id = bin2hex(random_bytes(6));
                $all[$id] = ['id' => $id, 'key' => $integration['key'], 'site' => $integration['site'], 'code' => $integration['code'],
                    'type' => 'recovered', 'message' => 'Vuelve a funcionar', 'sent_at' => $now, 'last_at' => $now, 'count' => 1,
                    'run' => $run ? ['uuid' => $run['uuid'], 'd' => $run['d']] : null, 'channels' => [], 'issue' => null,
                    'silenced' => self::silenced($integration), 'resolved_at' => $now, 'resolved_by' => 'auto'];
            }
            return $all;
        });
        // Solo se avisa de la recuperación si se había avisado de la caída
        $notified = array_filter($resolved, static fn ($a) => empty($a['silenced']) && !empty($a['channels']));
        if (!$notified || self::silenced($integration)) {
            return;
        }
        $types = implode(', ', array_unique(array_map(static fn ($a) => mb_strtolower(self::TYPES[$a['type']] ?? $a['type']), $resolved)));
        $issues = array_filter(array_map(static fn ($a) => $a['issue']['url'] ?? null, $resolved));
        $this->channels->send((array) $integration['alert_channels'], 'success', $this->title($integration, 'Recuperada'),
            "Vuelve a funcionar (alerta resuelta: $types)." . ($issues ? "\nRevisa y cierra la incidencia: " . implode(' ', $issues) : ''),
            $run ? $this->link('sync-run', ['uuid' => $run['uuid'], 'd' => $run['d']]) : null);
    }

    public function resolve(string $id, string $user): ?array
    {
        $found = null;
        $this->store->updateAlerts(static function (array $all) use ($id, $user, &$found): array {
            if (isset($all[$id]) && empty($all[$id]['resolved_at'])) {
                $all[$id]['resolved_at'] = SyncStore::now();
                $all[$id]['resolved_by'] = $user;
                $found = $all[$id];
            }
            return $all;
        });
        return $found;
    }

    /** Resumen de las alertas abiertas, cada 'reminder_hours'. @return int alertas en el resumen (0 si no tocaba) */
    public function reminders(int $hours): int
    {
        if ($hours <= 0) {
            return 0;
        }
        $last = strtotime((string) ($this->store->state()['reminder_at'] ?? '')) ?: 0;
        if (time() - $last < $hours * 3600) {
            return 0;
        }
        $cut = time() - $hours * 3600;
        $integrations = $this->store->integrations();
        $pending = [];
        $channels = [];
        foreach ($this->open() as $a) {
            $i = $integrations[$a['key']] ?? null;
            if ($i === null || self::silenced($i) || strtotime((string) $a['sent_at']) > $cut) {
                continue;
            }
            $pending[] = '· ' . $this->name($i) . ': ' . mb_strtolower(self::TYPES[$a['type']] ?? $a['type']) . ' desde '
                . date('d/m H:i', (int) strtotime((string) $a['sent_at'])) . ($a['count'] > 1 ? ' (' . $a['count'] . ' veces)' : '')
                . ' — ' . ($a['last_message'] ?? $a['message']);
            $channels = array_merge($channels, (array) $i['alert_channels']);
        }
        $this->store->setState(['reminder_at' => date(DATE_ATOM)]);
        if (!$pending) {
            return 0;
        }
        $this->channels->send(array_unique($channels), 'warning', count($pending) === 1 ? 'Sigue abierta 1 alerta de sincronización' : 'Siguen abiertas ' . count($pending) . ' alertas de sincronización',
            implode("\n", $pending), $this->link('sync-alerts'));
        return count($pending);
    }

    public static function silenced(array $integration): bool
    {
        return !empty($integration['silenced_until']) && strtotime((string) $integration['silenced_until']) > time();
    }

    private function title(array $integration, string $what): string
    {
        return $this->name($integration) . ': ' . $what;
    }

    private function name(array $integration): string
    {
        $site = $this->store->site($integration['site']);
        return ($site['name'] ?? $integration['site']) . ' · ' . ($integration['label'] ?: $integration['code']);
    }

    private function link(string $route, array $params = []): ?string
    {
        if (!$this->publicUrl) {
            return null;
        }
        return rtrim($this->publicUrl, '/') . '/index.php?' . http_build_query(['r' => $route] + $params);
    }
}
