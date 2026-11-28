<?php
// OceanLab MX · Cliente HTTP de los conectores: timeout, reintentos limitados con backoff
// exponencial, límite de tamaño, solo HTTPS a hosts permitidos (anti-SSRF), sin redirecciones.
declare(strict_types=1);

namespace OceanLab;

final class Http
{
    public const ALLOWED_HOSTS = ['marine-api.open-meteo.com', 'api.open-meteo.com'];

    /**
     * @param array{timeout?: int, retries?: int, base_delay_ms?: int, max_bytes?: int, transport?: callable, sleep?: callable} $opts
     *   transport(url, timeout): array{0: int, 1: string}  (lanza \RuntimeException en error de red o timeout)
     * @return array{ok: bool, status: ?int, json: mixed, error: ?string, attempts: int, duration_ms: int}
     */
    public static function fetchJson(string $url, array $opts = []): array
    {
        $timeout = $opts['timeout'] ?? 15;
        $retries = $opts['retries'] ?? 2;
        $baseDelay = $opts['base_delay_ms'] ?? 1000;
        $maxBytes = $opts['max_bytes'] ?? 2_000_000;
        $transport = $opts['transport'] ?? [self::class, 'curlTransport'];
        $sleep = $opts['sleep'] ?? static function (int $ms): void { usleep($ms * 1000); };
        $t0 = hrtime(true);
        $result = static fn (bool $ok, ?int $status, mixed $json, ?string $error, int $attempts) => [
            'ok' => $ok, 'status' => $status, 'json' => $json, 'error' => $error, 'attempts' => $attempts,
            'duration_ms' => (int) ((hrtime(true) - $t0) / 1e6),
        ];

        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || !in_array($parts['host'] ?? '', self::ALLOWED_HOSTS, true)) {
            return $result(false, null, null, 'Host no permitido: ' . ($parts['host'] ?? '?'), 0);
        }

        $attempt = 0;
        $lastError = 'desconocido';
        $lastStatus = null;
        while ($attempt < $retries + 1) {
            $attempt++;
            try {
                [$status, $body] = $transport($url, $timeout, $maxBytes);
                $lastStatus = $status;
                if (strlen($body) > $maxBytes) {
                    return $result(false, $status, null, 'Respuesta demasiado grande (' . strlen($body) . ' B)', $attempt);
                }
                if ($status < 200 || $status >= 300) {
                    $lastError = "HTTP $status";
                    $j = json_decode($body, true);
                    if (is_array($j) && isset($j['reason'])) {
                        $lastError .= ': ' . mb_substr((string) $j['reason'], 0, 200);
                    }
                    $retryable = $status === 429 || $status >= 500;
                    if (!$retryable || $attempt > $retries) {
                        break;
                    }
                } else {
                    $json = json_decode($body, true);
                    if ($json === null && json_last_error() !== JSON_ERROR_NONE) {
                        return $result(false, $status, null, 'JSON inválido', $attempt);
                    }
                    return $result(true, $status, $json, null, $attempt);
                }
            } catch (\RuntimeException $e) {
                $lastStatus = null;
                $lastError = $e->getMessage();
                if ($attempt > $retries) {
                    break;
                }
            }
            $sleep($baseDelay * (2 ** ($attempt - 1))); // 1 s, 2 s, ...
        }
        return $result(false, $lastStatus, null, $lastError, $attempt);
    }

    /** @return array{0: int, 1: string} */
    public static function curlTransport(string $url, int $timeout, int $maxBytes): array
    {
        $ch = curl_init($url);
        $body = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => (string) (config()['user_agent'] ?? 'OceanLabMX/1.0'),
            // Corta la descarga si excede el límite, sin cargarla completa en memoria.
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, $maxBytes): int {
                $body .= $chunk;
                return strlen($body) > $maxBytes + 1 ? 0 : strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($ok === false && strlen($body) > $maxBytes) {
            return [$status, $body];
        }
        if ($ok === false || $errno !== 0) {
            throw new \RuntimeException($errno === CURLE_OPERATION_TIMEDOUT ? "Timeout de {$timeout} s" : "Error de red: $err");
        }
        return [$status, $body];
    }
}
