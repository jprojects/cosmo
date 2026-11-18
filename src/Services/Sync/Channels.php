<?php
declare(strict_types=1);

namespace Cosmo\Services\Sync;

use Cosmo\Core\Log;
use Cosmo\Services\Notifier;

/**
 * Canales de los avisos de las sincronizaciones: webhook (el de 'notify'), email (SMTP o mail()), Telegram e
 * incidencia en el help desk (Asteroid, sat.aficat.com). Un fallo al avisar nunca interrumpe lo que lo provoca.
 */
final class Channels
{
    private const PRIORITIES = ['normal' => 0, 'urgent' => 1, 'panic' => 2];

    public function __construct(private readonly array $config, private readonly Notifier $notifier)
    {
    }

    /** Canales con lo necesario configurado. @return list<string> */
    public function available(): array
    {
        $out = [];
        if ($this->notifier->enabled()) {
            $out[] = 'webhook';
        }
        if (array_filter((array) ($this->config['email']['to'] ?? []))) {
            $out[] = 'email';
        }
        if (!empty($this->config['telegram']['bot_token']) && !empty($this->config['telegram']['chat_id'])) {
            $out[] = 'telegram';
        }
        if (!empty($this->config['helpdesk']['url']) && !empty($this->config['helpdesk']['token'])) {
            $out[] = 'helpdesk';
        }
        return $out;
    }

    /**
     * Envía un aviso por los canales pedidos (salvo el help desk, que va con incident()).
     * @param list<string> $channels
     * @param 'info'|'warning'|'error'|'success' $level
     * @return list<string> canales por los que ha salido
     */
    public function send(array $channels, string $level, string $title, string $text, ?string $link = null): array
    {
        $sent = [];
        $available = $this->available();
        foreach (array_unique($channels) as $channel) {
            if ($channel === 'helpdesk' || !in_array($channel, $available, true)) {
                continue;
            }
            try {
                $ok = match ($channel) {
                    'webhook' => $this->webhook($level, $title, $text, $link),
                    'email' => $this->email($title, $text, $link),
                    'telegram' => $this->telegram($level, $title, $text, $link),
                    default => false,
                };
                if ($ok) {
                    $sent[] = $channel;
                }
            } catch (\Throwable $e) {
                Log::warning("Sync: no se pudo avisar por $channel", ['error' => $e->getMessage()]);
            }
        }
        return $sent;
    }

    /**
     * Crea una incidencia en el help desk (Asteroid, API v1: POST issues). @return ?array{id:int,url:string}
     */
    public function incident(string $title, string $text, ?string $link, ?int $projectId): ?array
    {
        $cfg = (array) ($this->config['helpdesk'] ?? []);
        $projectId ??= isset($cfg['project_id']) && $cfg['project_id'] !== null ? (int) $cfg['project_id'] : null;
        if (!in_array('helpdesk', $this->available(), true) || !$projectId) {
            return null;
        }
        $base = rtrim((string) $cfg['url'], '/');
        $paragraphs = array_filter(array_merge(preg_split("/\n\s*\n/", trim($text)) ?: [], $link ? ['Detalle en Cosmo: ' . $link] : []));
        $body = [
            'title' => mb_substr($title, 0, 150),
            'project_id' => $projectId,
            'priority' => self::PRIORITIES[(string) ($cfg['priority'] ?? 'normal')] ?? 0,
            'description' => implode('', array_map(
                static fn (string $p) => '<p>' . nl2br(htmlspecialchars(trim($p), ENT_QUOTES, 'UTF-8'), false) . '</p>',
                $paragraphs
            )),
        ];
        try {
            [$status, $raw] = self::http('POST', $base . '/index.php?r=api&p=' . rawurlencode('v1/issues'), [
                'Accept: application/json', 'Content-Type: application/json',
                'Authorization: Bearer ' . $cfg['token'], 'X-Api-Key: ' . $cfg['token'],
            ], (string) json_encode($body, JSON_UNESCAPED_UNICODE));
            $data = json_decode($raw, true);
            if ($status >= 300 || !is_array($data) || empty($data['id'])) {
                Log::warning('Sync: el help desk no ha creado la incidencia', ['status' => $status, 'error' => is_array($data) ? ($data['error'] ?? null) : mb_substr($raw, 0, 200)]);
                return null;
            }
            return ['id' => (int) $data['id'], 'url' => $base . '/index.php?r=edit&m=issues&id=' . (int) $data['id']];
        } catch (\Throwable $e) {
            Log::warning('Sync: no se pudo crear la incidencia', ['error' => $e->getMessage()]);
            return null;
        }
    }

    // ------------------------------------------------------------------ canales

    private function webhook(string $level, string $title, string $text, ?string $link): bool
    {
        $this->notifier->send($level, $title, trim($text . ($link ? "\n" . $link : '')));
        return true;
    }

    private function telegram(string $level, string $title, string $text, ?string $link): bool
    {
        $cfg = (array) $this->config['telegram'];
        $emoji = ['info' => 'ℹ️', 'warning' => '⚠️', 'error' => '🔴', 'success' => '✅'][$level] ?? '';
        [$status, $raw] = self::http('POST', 'https://api.telegram.org/bot' . $cfg['bot_token'] . '/sendMessage', ['Content-Type: application/json'],
            (string) json_encode([
                'chat_id' => $cfg['chat_id'],
                'text' => mb_substr(trim("$emoji $title\n$text" . ($link ? "\n$link" : '')), 0, 4000),
                'disable_web_page_preview' => true,
            ] + (isset($cfg['thread_id']) ? ['message_thread_id' => (int) $cfg['thread_id']] : []), JSON_UNESCAPED_UNICODE));
        if ($status !== 200) {
            Log::warning('Sync: Telegram no ha aceptado el aviso', ['status' => $status, 'response' => mb_substr($raw, 0, 200)]);
            return false;
        }
        return true;
    }

    private function email(string $title, string $text, ?string $link): bool
    {
        $cfg = (array) $this->config['email'];
        $to = array_values(array_filter(array_map('trim', (array) $cfg['to'])));
        $from = (string) ($cfg['from'] ?? '') ?: 'cosmo@' . (gethostname() ?: 'localhost');
        $body = trim($text . ($link ? "\n\n" . $link : '')) . "\n\n-- \nCosmo · sincronizaciones\n";
        $subject = '=?UTF-8?B?' . base64_encode('[Cosmo] ' . $title) . '?=';
        $headers = [
            'From: ' . $from,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        $smtp = (array) ($cfg['smtp'] ?? []);
        if (empty($smtp['host'])) {
            return mail(implode(', ', $to), $subject, chunk_split(base64_encode($body)), implode("\r\n", $headers));
        }
        $message = implode("\r\n", array_merge([
            'Date: ' . date(DATE_RFC2822),
            'To: ' . implode(', ', $to),
            'Subject: ' . $subject,
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@cosmo>',
        ], $headers)) . "\r\n\r\n" . chunk_split(base64_encode($body));
        (new SmtpMailer($smtp))->send($from, $to, $message);
        return true;
    }

    /** @return array{0:int,1:string} */
    public static function http(string $method, string $url, array $headers, ?string $body, int $timeout = 15): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_USERAGENT => 'Cosmo-Sync/1.0',
        ] + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($raw === false) {
            throw new \RuntimeException(curl_error($ch) ?: 'Sin respuesta');
        }
        return [$status, (string) $raw];
    }
}
