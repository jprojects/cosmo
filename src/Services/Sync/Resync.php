<?php
declare(strict_types=1);

namespace Cosmo\Services\Sync;

/**
 * Pide a una web que relance una sincronización (o solo unos registros): POST a su resync_url, firmado con su
 * secreto HMAC. La web lo valida con client/SyncPanelResync.php, responde 202 y la lanza con trigger 'panel'.
 *
 *   X-SP-Timestamp: 1763460000
 *   X-SP-Signature: hex(HMAC_SHA256(timestamp + body, hmac_secret))
 *   {"integration": "factusol_pedidos", "local_refs": ["1234"] | null, "dry": false}
 */
final class Resync
{
    public function __construct(private readonly SyncStore $store)
    {
    }

    /**
     * @param list<string>|null $refs
     * @return array{ok:bool,status:int,message:string}
     */
    public function send(array $site, string $integration, ?array $refs = null, bool $dry = false): array
    {
        if ($site['resync_url'] === '') {
            return ['ok' => false, 'status' => 0, 'message' => 'La web no tiene dirección de resync'];
        }
        $secret = $this->store->hmacSecret($site);
        if ($secret === '') {
            return ['ok' => false, 'status' => 0, 'message' => 'La web no tiene secreto HMAC'];
        }
        $body = (string) json_encode(['integration' => $integration, 'local_refs' => $refs ? array_values($refs) : null, 'dry' => $dry], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ts = (string) time();
        try {
            [$status, $raw] = Channels::http('POST', $site['resync_url'], [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-SP-Timestamp: ' . $ts,
                'X-SP-Signature: ' . self::sign($ts, $body, $secret),
            ], $body, 20);
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'message' => 'No responde: ' . $e->getMessage()];
        }
        $data = json_decode($raw, true);
        $ok = $dry ? $status >= 200 && $status < 300 : in_array($status, [200, 202], true);
        $message = is_array($data) ? (string) ($data['message'] ?? $data['error'] ?? '') : '';
        if ($message === '') {
            $message = $ok ? ($dry ? 'La web responde y acepta la firma' : 'La web ha recibido la petición') : 'La web ha respondido ' . $status;
        }
        return ['ok' => $ok, 'status' => $status, 'message' => mb_substr($message, 0, 300)];
    }

    public static function sign(string $timestamp, string $body, string $secret): string
    {
        return hash_hmac('sha256', $timestamp . $body, $secret);
    }
}
