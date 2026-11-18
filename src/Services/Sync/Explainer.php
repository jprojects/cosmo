<?php
declare(strict_types=1);

namespace Cosmo\Services\Sync;

use Cosmo\Core\Log;

/**
 * «Explicar error (IA)»: manda el mensaje y los extractos (ya enmascarados) de un evento a la API de Claude y
 * devuelve la causa probable y la solución, en Markdown sencillo. HTTP directo con cURL, como el resto de Cosmo
 * (sin dependencias). Config 'sync.ai': api_key (o ANTHROPIC_API_KEY), model, effort.
 */
final class Explainer
{
    private const API = 'https://api.anthropic.com/v1/messages';
    private const VERSION = '2026-10-21';

    private const SYSTEM = <<<'TXT'
        Eres un técnico de AFI que diagnostica sincronizaciones entre las webs de los clientes (ecommerce en Joomla, el
        framework propio de AFI o PHP) y servicios externos como FactuSOL o Campaign Monitor. Recibes un evento de error
        de una ejecución: el mensaje, el código HTTP y extractos de la petición y la respuesta. Los datos personales ya
        están enmascarados (***).

        Responde en castellano, breve y concreto, con este formato exacto:

        **Causa probable:** una o dos frases.

        **Qué hacer:**
        - pasos concretos (máximo 4), empezando por el más probable

        **Reintentar:** sí o no, y por qué en una frase.

        Si los datos no bastan para saberlo, dilo y di qué mirar. No inventes campos ni valores que no aparezcan.
        TXT;

    public function __construct(private readonly array $config)
    {
    }

    public function available(): bool
    {
        return $this->apiKey() !== '';
    }

    /** @return array{text:string,model:string} */
    public function explain(array $site, array $integration, array $run, array $event): array
    {
        $key = $this->apiKey();
        if ($key === '') {
            throw new \RuntimeException('Falta la clave de la API de Claude (sync.ai.api_key o ANTHROPIC_API_KEY)');
        }
        $context = [
            'Web' => $site['name'] . ' (' . (SyncStore::PLATFORMS[$site['platform']] ?? $site['platform']) . ')',
            'Integración' => $integration['label'] . ' [' . $integration['code'] . ']'
                . ($integration['target'] !== '' ? ' → ' . $integration['target'] : '')
                . ' · ' . (SyncStore::DIRECTIONS[$integration['direction']] ?? $integration['direction']),
            'Ejecución' => $run['trigger'] . ', ' . (SyncStore::RUN_STATUSES[$run['status']] ?? $run['status'])
                . ', ' . (int) $run['items_ok'] . ' correctos y ' . (int) $run['items_failed'] . ' con fallos'
                . (!empty($run['error_message']) ? '. Error global: ' . $run['error_message'] : ''),
            'Nivel' => $event['level'],
            'Mensaje' => $event['message'],
            'HTTP' => $event['http_status'] ?? '—',
            'Referencia local' => $event['local_ref'] ?? '—',
            'Referencia remota' => $event['remote_ref'] ?? '—',
        ];
        $prompt = '';
        foreach ($context as $label => $value) {
            $prompt .= "$label: $value\n";
        }
        foreach (['request_excerpt' => 'Petición', 'response_excerpt' => 'Respuesta'] as $field => $label) {
            if (!empty($event[$field])) {
                $prompt .= "\n<$field>\n" . $event[$field] . "\n</$field>\n";
            }
        }

        $model = (string) ($this->config['model'] ?? 'claude-opus-5-5');
        $body = [
            'model' => $model,
            'max_tokens' => 8000,
            'system' => self::SYSTEM,
            'messages' => [['role' => 'user', 'content' => "Explica este error de sincronización:\n\n" . $prompt]],
            'output_config' => ['effort' => (string) ($this->config['effort'] ?? 'low')],
            // Si un clasificador de seguridad rechaza la petición, la API la repite con otro modelo
            'fallbacks' => 'default',
        ];
        [$status, $raw] = Channels::http('POST', self::API, [
            'Content-Type: application/json',
            'x-api-key: ' . $key,
            'anthropic-version: ' . self::VERSION,
            'anthropic-beta: server-side-fallback-2026-07-01',
        ], (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 120);
        $data = json_decode($raw, true);
        if ($status !== 200 || !is_array($data)) {
            $error = is_array($data) ? (string) ($data['error']['message'] ?? 'error ' . $status) : 'error ' . $status;
            Log::warning('Sync: la API de Claude ha fallado', ['status' => $status, 'error' => $error]);
            throw new \RuntimeException('La API de Claude ha respondido: ' . $error);
        }
        if (($data['stop_reason'] ?? null) === 'refusal') {
            throw new \RuntimeException('Claude no ha querido analizar este evento');
        }
        $text = '';
        foreach ((array) ($data['content'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'text') {
                $text .= $block['text'];
            }
        }
        if (trim($text) === '') {
            throw new \RuntimeException('La API de Claude no ha devuelto texto');
        }
        return ['text' => trim($text), 'model' => (string) ($data['model'] ?? $model)];
    }

    private function apiKey(): string
    {
        return (string) ($this->config['api_key'] ?? '') ?: (string) (getenv('ANTHROPIC_API_KEY') ?: '');
    }
}
