<?php
declare(strict_types=1);

namespace Cosmo\Services\Sync;

/**
 * Enmascarado de datos personales y credenciales en los extractos de los eventos (segunda pasada, en el servidor;
 * la primera la hace client/SyncLogger.php). Las mismas reglas que el cliente.
 */
final class Mask
{
    /** Claves que se enmascaran siempre (comparación exacta, sin mayúsculas) */
    public const KEYS = ['email', 'mail', 'correo', 'telefono', 'teléfono', 'phone', 'movil', 'móvil', 'mobile', 'tel',
        'nif', 'dni', 'cif', 'nie', 'vat', 'iban', 'bic', 'swift', 'ccc', 'card', 'tarjeta', 'cvv', 'pan',
        'password', 'pass', 'passwd', 'pwd', 'contrasena', 'contraseña', 'token', 'api_key', 'apikey', 'authorization',
        'cookie', 'secret', 'client_secret', 'access_token', 'refresh_token'];

    /** Claves que contienen alguna de estas partes también se enmascaran (user_password, x-api-key…) */
    public const KEY_PARTS = ['password', 'passwd', 'secret', 'token', 'apikey', 'api_key', 'api-key', 'email', 'iban', 'telefono', 'phone'];

    public const MASK = '***';

    /** Extracto ya serializado (JSON u otro texto): lo enmascara y lo recorta a $max bytes. */
    public static function excerpt(?string $text, int $max = 8000): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            $text = (string) json_encode(self::array($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        } else {
            $text = self::text($text);
        }
        return self::cut($text, $max);
    }

    /** @param array<mixed> $data */
    public static function array(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_string($k) && self::sensitiveKey($k)) {
                $data[$k] = self::MASK;
            } elseif (is_array($v)) {
                $data[$k] = self::array($v);
            } elseif (is_string($v)) {
                $data[$k] = self::text($v);
            }
        }
        return $data;
    }

    public static function sensitiveKey(string $key): bool
    {
        $k = mb_strtolower($key);
        if (in_array($k, self::KEYS, true)) {
            return true;
        }
        foreach (self::KEY_PARTS as $part) {
            if (str_contains($k, $part)) {
                return true;
            }
        }
        return false;
    }

    /** Texto libre (XML, formularios, mensajes): correos, IBAN, tarjetas, «Bearer …» y pares clave=valor sensibles. */
    public static function text(string $s): string
    {
        $rules = [
            '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i' => self::MASK . '@' . self::MASK,
            '/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){3,7}(?:[ ]?[A-Z0-9]{1,4})?\b/' => self::MASK,          // IBAN
            '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i' => '$1 ' . self::MASK,
            // password=…, "token": "…", <password>…</password>
            '/\b((?:[a-z_-]*)(?:password|passwd|pwd|secret|token|api_?key)[a-z_-]*)(\s*[=:]\s*"?)[^"&\s,<}]+/i' => '$1$2' . self::MASK,
            '/<((?:[a-z_:-]*)(?:password|passwd|secret|token|apikey|api_key|email|nif|dni|iban|telefono|phone)[a-z_-]*)>[^<]*<\/\1>/i' => '<$1>' . self::MASK . '</$1>',
        ];
        $s = (string) preg_replace(array_keys($rules), array_values($rules), $s);
        // Números de tarjeta: solo si pasan el algoritmo de Luhn (no se tocan referencias ni marcas de tiempo largas)
        return (string) preg_replace_callback('/\b\d(?:[ -]?\d){12,18}\b/', static function (array $m): string {
            return self::luhn((string) preg_replace('/\D/', '', $m[0])) ? self::MASK : $m[0];
        }, $s);
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($alt && ($n *= 2) > 9) {
                $n -= 9;
            }
            $sum += $n;
            $alt = !$alt;
        }
        return $sum % 10 === 0;
    }

    /** Recorta sin partir caracteres UTF-8. */
    public static function cut(string $s, int $max): string
    {
        if (strlen($s) <= $max) {
            return $s;
        }
        return mb_strcut($s, 0, $max, 'UTF-8') . '…';
    }
}
