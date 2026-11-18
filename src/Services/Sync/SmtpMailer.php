<?php
declare(strict_types=1);

namespace Cosmo\Services\Sync;

/**
 * Cliente SMTP mínimo (sin dependencias) para los avisos por email: STARTTLS o SSL, AUTH LOGIN.
 * Config: host, port, user, pass, secure (tls | ssl | none).
 */
final class SmtpMailer
{
    /** @var resource|null */
    private $socket = null;

    public function __construct(private readonly array $config)
    {
    }

    /** @param list<string> $to */
    public function send(string $from, array $to, string $message): void
    {
        $secure = (string) ($this->config['secure'] ?? 'tls');
        $host = (string) $this->config['host'];
        $port = (int) ($this->config['port'] ?? ($secure === 'ssl' ? 465 : 587));
        $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $socket = @stream_socket_client($remote, $errno, $error, 15, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['peer_name' => $host]]));
        if ($socket === false) {
            throw new \RuntimeException("SMTP: no se puede conectar con $host:$port ($error)");
        }
        $this->socket = $socket;
        stream_set_timeout($socket, 20);
        try {
            $this->expect(220);
            $ehlo = 'EHLO ' . (gethostname() ?: 'cosmo');
            $this->command($ehlo, 250);
            if ($secure === 'tls') {
                $this->command('STARTTLS', 220);
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new \RuntimeException('SMTP: no se pudo activar TLS');
                }
                $this->command($ehlo, 250);
            }
            if (!empty($this->config['user'])) {
                $this->command('AUTH LOGIN', 334);
                $this->command(base64_encode((string) $this->config['user']), 334);
                $this->command(base64_encode((string) ($this->config['pass'] ?? '')), 235);
            }
            $this->command('MAIL FROM:<' . self::address($from) . '>', 250);
            foreach ($to as $rcpt) {
                $this->command('RCPT TO:<' . self::address($rcpt) . '>', [250, 251]);
            }
            $this->command('DATA', 354);
            // Puntos al principio de línea duplicados (RFC 5321)
            $data = preg_replace('/^\./m', '..', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $message));
            $this->command($data . "\r\n.", 250);
            $this->command('QUIT', 221);
        } finally {
            fclose($socket);
            $this->socket = null;
        }
    }

    /** @param int|list<int> $expected */
    private function command(string $line, int|array $expected): void
    {
        fwrite($this->socket, $line . "\r\n");
        $this->expect($expected);
    }

    /** @param int|list<int> $expected */
    private function expect(int|array $expected): void
    {
        $response = '';
        while (($line = fgets($this->socket, 1024)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        $code = (int) substr($response, 0, 3);
        if (!in_array($code, (array) $expected, true)) {
            throw new \RuntimeException('SMTP: ' . trim($response ?: 'sin respuesta'));
        }
    }

    private static function address(string $value): string
    {
        return preg_match('/<([^>]+)>/', $value, $m) ? trim($m[1]) : trim($value);
    }
}
