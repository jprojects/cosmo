<?php
declare(strict_types=1);

namespace Cosmo\Services;

use Cosmo\Core\ConfigException;

/**
 * API de administración de AFI Login (login.aficat.com): cuentas, accesos y clientes OAuth.
 * config 'afi_login': url (la del login) y token (el de php bin/api-token.php de AFI Login).
 */
final class AfiLogin
{
    public function __construct(private readonly array $config, private readonly string $version)
    {
    }

    public function configured(): bool
    {
        return !empty($this->config['url']) && !empty($this->config['token']);
    }

    public function url(): string
    {
        return rtrim((string) ($this->config['url'] ?? ''), '/');
    }

    /** Dominio de las cuentas de cliente: lo que se añade si el email no lleva @ */
    public function clientDomain(): string
    {
        return (string) ($this->config['client_domain'] ?? 'clients.afi.cat');
    }

    /** Ruta de vuelta de cada aplicación (para proponer la redirect_uri al activar el login en una instalación) */
    public function callbackPath(string $app): ?string
    {
        $paths = (array) ($this->config['callbacks'] ?? []);
        return isset($paths[$app]) && is_string($paths[$app]) ? $paths[$app] : null;
    }

    // ---------------------------------------------------------------- «Entrar con AFI» en el propio Cosmo

    /** Cliente OIDC de Cosmo, o null si no tiene client_id y client_secret (entonces solo hay el login de siempre). */
    public function oidcClient(): ?\AfiLoginClient
    {
        if (empty($this->config['url']) || empty($this->config['client_id']) || empty($this->config['client_secret'])) {
            return null;
        }
        require_once CS_ROOT . '/src/Lib/AfiLoginClient.php';
        return new \AfiLoginClient([
            'issuer' => $this->url(),
            'client_id' => (string) $this->config['client_id'],
            'client_secret' => (string) $this->config['client_secret'],
            'redirect_uri' => $this->redirectUri(),
            'timeout' => (int) ($this->config['timeout'] ?? 10),
        ]);
    }

    /** Tiene que coincidir exactamente con la registrada en AFI Login */
    public function redirectUri(): string
    {
        return (string) ($this->config['redirect_uri'] ?? '') ?: self::baseUrl() . '/index.php?r=afi-callback';
    }

    public function postLogoutUri(): string
    {
        return (string) ($this->config['post_logout_uri'] ?? '') ?: self::baseUrl() . '/index.php?r=login';
    }

    public function require2fa(): bool
    {
        return ($this->config['require_2fa'] ?? true) !== false;
    }

    /** https://cosmo.aficat.com (o con la carpeta, si Cosmo no está en la raíz del dominio) */
    private static function baseUrl(): string
    {
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $dir = rtrim(str_replace('\\', '/', dirname((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/') . 'x')), '/');
        return ($https ? 'https' : 'http') . '://' . $host . $dir;
    }

    // ---------------------------------------------------------------- llamadas

    public function status(): array
    {
        return $this->call('GET', 'status');
    }

    /** @return list<array> */
    public function accounts(): array
    {
        return (array) ($this->call('GET', 'accounts')['accounts'] ?? []);
    }

    public function account(string $sub): array
    {
        return $this->call('GET', 'accounts/' . rawurlencode($sub));
    }

    /** @return array{account: array, password: string} */
    public function createAccount(array $data, string $actor): array
    {
        return $this->call('POST', 'accounts', $data, $actor);
    }

    public function updateAccount(string $sub, array $data, string $actor): array
    {
        return $this->call('PATCH', 'accounts/' . rawurlencode($sub), $data, $actor);
    }

    public function deleteAccount(string $sub, string $actor): void
    {
        $this->call('DELETE', 'accounts/' . rawurlencode($sub), null, $actor);
    }

    /** password | reset-otp | unlock | logout */
    public function accountAction(string $sub, string $action, string $actor): array
    {
        if (!in_array($action, ['password', 'reset-otp', 'unlock', 'logout'], true)) {
            throw new \InvalidArgumentException('Acción desconocida');
        }
        return $this->call('POST', 'accounts/' . rawurlencode($sub) . '/' . $action, [], $actor);
    }

    public function grant(string $sub, ?string $clientId, ?string $app, string $role, string $actor): void
    {
        $this->call('PUT', 'accounts/' . rawurlencode($sub) . '/grants', array_filter(['client_id' => $clientId, 'app' => $app, 'role' => $role]), $actor);
    }

    public function revoke(string $sub, ?string $clientId, ?string $app, string $actor): void
    {
        $this->call('DELETE', 'accounts/' . rawurlencode($sub) . '/grants', array_filter(['client_id' => $clientId, 'app' => $app]), $actor);
    }

    /** @return list<array> */
    public function clients(): array
    {
        return (array) ($this->call('GET', 'clients')['clients'] ?? []);
    }

    public function client(string $clientId): array
    {
        return $this->call('GET', 'clients/' . rawurlencode($clientId));
    }

    /** Cliente vinculado a una instalación de Cosmo, o null */
    public function clientForInstallation(string $installationId): ?array
    {
        foreach ($this->clients() as $c) {
            if (($c['cosmo_id'] ?? null) === $installationId) {
                return $c;
            }
        }
        return null;
    }

    /** @return array{client: array, client_secret: string, issuer: string} */
    public function createClient(array $data, string $actor): array
    {
        return $this->call('POST', 'clients', $data, $actor);
    }

    public function updateClient(string $clientId, array $data, string $actor): array
    {
        return $this->call('PATCH', 'clients/' . rawurlencode($clientId), $data, $actor);
    }

    /** @return array{client: array, client_secret: string, issuer: string} */
    public function rotateClient(string $clientId, string $actor): array
    {
        return $this->call('POST', 'clients/' . rawurlencode($clientId) . '/rotate', [], $actor);
    }

    public function deleteClient(string $clientId, string $actor): void
    {
        $this->call('DELETE', 'clients/' . rawurlencode($clientId), null, $actor);
    }

    /** @return list<array> */
    public function audit(int $limit = 100): array
    {
        return (array) ($this->call('GET', 'audit?limit=' . $limit)['audit'] ?? []);
    }

    // ---------------------------------------------------------------- HTTP

    /**
     * @throws ConfigException sin configurar
     * @throws \RuntimeException si no responde o responde con error (el mensaje es el de AFI Login)
     */
    private function call(string $method, string $path, ?array $body = null, ?string $actor = null): array
    {
        if (!$this->configured()) {
            throw new ConfigException("AFI Login no está configurado: falta 'afi_login' (url y token) en config.local.php");
        }
        $ch = curl_init($this->url() . '/api/v1/' . $path);
        $headers = [
            'Authorization: Bearer ' . $this->config['token'],
            'Accept: application/json',
            'User-Agent: Cosmo/' . $this->version,
        ];
        if ($actor !== null) {
            $headers[] = 'X-Actor: ' . preg_replace('/[^\w.:@-]/', '', $actor);
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => (int) ($this->config['timeout'] ?? 10),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => ($this->config['verify_ssl'] ?? true) !== false,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        if ($raw === false) {
            throw new \RuntimeException('AFI Login no responde: ' . $err);
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException("AFI Login ha respondido $status sin JSON");
        }
        if ($status === 401) {
            throw new \RuntimeException('AFI Login rechaza el token de Cosmo (afi_login.token)');
        }
        if (($data['ok'] ?? false) !== true) {
            throw new \RuntimeException((string) ($data['error'] ?? "AFI Login ha respondido $status"));
        }
        return $data;
    }
}
