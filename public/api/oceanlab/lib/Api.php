<?php
// OceanLab MX · API pública de solo lectura: respuestas, metadatos, validación y lógica de «actuales».
declare(strict_types=1);

namespace OceanLab;

final class Api
{
    public static function meta(array $extra = []): array
    {
        return ['contract_version' => Catalog::contractVersion(), 'generated_at' => now()->format('Y-m-d\TH:i:s\Z')] + $extra;
    }

    /** Envía JSON con ETag y Cache-Control. Devuelve el cuerpo (útil en pruebas). */
    public static function send(array $body, int $status = 200, int $maxAge = 60): string
    {
        $text = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $etag = 'W/"' . substr(rtrim(strtr(base64_encode(sha1($text, true)), '+/', '-_'), '='), 0, 22) . '"';
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header("Cache-Control: public, max-age=$maxAge");
            header("ETag: $etag");
            header('X-Content-Type-Options: nosniff');
            $origin = (Config::$cfg ?? [])['cors_origin'] ?? null;
            if ($origin) {
                header('Access-Control-Allow-Origin: ' . $origin);
                header('Vary: Origin');
            }
            if ($status === 200 && ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
                http_response_code(304);
                return '';
            }
            http_response_code($status);
        }
        echo $text;
        return $text;
    }

    /** Error consistente, sin detalles internos (ni SQL ni rutas). */
    public static function error(int $status, string $code, string $message): string
    {
        return self::send(['meta' => self::meta(), 'error' => ['code' => $code, 'message' => $message]], $status, 0);
    }

    public static function freshness(?string $observedAtSql, int $staleAfterMin, ?\DateTimeImmutable $now = null): string
    {
        if (!$observedAtSql) {
            return 'UNAVAILABLE';
        }
        $now ??= now();
        $t = new \DateTimeImmutable(substr($observedAtSql, 0, 19), new \DateTimeZone('UTC'));
        return ($now->getTimestamp() - $t->getTimestamp()) > $staleAfterMin * 60 ? 'STALE' : 'AVAILABLE';
    }

    /** Tarjetas de una estación: una por variable del catálogo, aunque falte el dato. */
    public static function buildCurrent(string $station, array $rows, ?\DateTimeImmutable $now = null): array
    {
        $values = [];
        foreach (Catalog::variables() as $v) {
            $r = null;
            foreach ($rows as $x) {
                if ($x['station'] === $station && $x['variable'] === $v['code']) {
                    $r = $x;
                    break;
                }
            }
            $src = Catalog::source($r['source'] ?? $v['source']);
            if ($r === null) {
                $values[] = ['variable' => $v['code'], 'name_es' => $v['name_es'], 'name_en' => $v['name_en'], 'value' => null,
                    'unit' => $v['canonical_unit'], 'valid_at' => null, 'ingested_at' => null, 'data_class' => 'UNAVAILABLE',
                    'quality_flag' => null, 'availability' => 'UNAVAILABLE', 'source' => $v['source'], 'attribution' => $src['attribution'] ?? null,
                    'transform' => null, 'original' => null, 'model_cell' => null];
                continue;
            }
            $avail = self::freshness($r['observed_at'], (int) ($r['stale_after_minutes'] ?? $src['stale_after_minutes'] ?? 90), $now);
            $values[] = [
                'variable' => $v['code'], 'name_es' => $v['name_es'], 'name_en' => $v['name_en'], 'value' => (float) $r['value'],
                'unit' => $v['canonical_unit'], 'valid_at' => iso($r['observed_at']), 'ingested_at' => iso($r['ingested_at']),
                // Un dato vencido se presenta como histórico, nunca como «en vivo».
                'data_class' => $avail === 'STALE' ? 'HISTORICAL' : $r['data_class'],
                'quality_flag' => $r['quality_flag'], 'availability' => $avail, 'source' => $r['source'], 'attribution' => $src['attribution'] ?? null,
                'transform' => $r['transform'], 'original' => ['value' => (float) $r['original_value'], 'unit' => $r['original_unit']],
                'model_cell' => $r['source_lat'] !== null ? ['latitude' => (float) $r['source_lat'], 'longitude' => (float) $r['source_lon']] : null,
            ];
        }
        $n = count(array_filter($values, static fn ($x) => $x['availability'] === 'AVAILABLE'));
        $stale = count(array_filter($values, static fn ($x) => $x['availability'] === 'STALE'));
        $availability = $n === count($values) ? 'AVAILABLE' : ($n > 0 ? 'PARTIAL' : ($stale > 0 ? 'STALE' : 'UNAVAILABLE'));
        return ['values' => $values, 'availability' => $availability];
    }

    /** Comparación en tiempo constante; el token debe tener al menos 24 caracteres. */
    public static function tokenOk(?string $given, ?string $expected): bool
    {
        return $expected !== null && strlen($expected) >= 24 && $given !== null && hash_equals($expected, $given);
    }

    public static function dateParam(?string $v, \DateTimeImmutable $fallback): ?\DateTimeImmutable
    {
        if ($v === null || $v === '') {
            return $fallback;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?Z?)?$/', $v)) {
            return null;
        }
        $v = rtrim($v, 'Z');
        $fmt = match (strlen($v)) { 10 => '!Y-m-d', 16 => '!Y-m-d\TH:i', default => '!Y-m-d\TH:i:s' };
        $d = \DateTimeImmutable::createFromFormat($fmt, $v, new \DateTimeZone('UTC'));
        $e = \DateTimeImmutable::getLastErrors();
        return ($d === false || ($e !== false && ($e['warning_count'] || $e['error_count']))) ? null : $d;
    }

    public static function intParam(?string $v, int $def, int $min, int $max): ?int
    {
        if ($v === null || $v === '') {
            return $def;
        }
        if (!preg_match('/^\d{1,9}$/', $v)) {
            return null;
        }
        $n = (int) $v;
        return ($n < $min || $n > $max) ? null : $n;
    }

    /** Filas «actuales» desde MySQL o, si falla, desde la caché. @return array{0: ?array, 1: string} */
    public static function latestRows(?string $station = null): array
    {
        try {
            $pdo = Db::pdo();
            if ($pdo !== null) {
                return [Repository::queryLatest($pdo, $station), 'database'];
            }
        } catch (\Throwable) {
            // cae a la caché
        }
        $c = Cache::read('latest');
        return [$c['rows'] ?? null, 'cache'];
    }
}
