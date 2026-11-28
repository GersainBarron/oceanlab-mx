<?php
// OceanLab MX · Conector Open-Meteo (Marine y Weather): construir URL, parsear,
// validar y normalizar. La persistencia y el registro de estado viven en Ingest.php.
declare(strict_types=1);

namespace OceanLab;

final class OpenMeteo
{
    public const SOURCES = ['open-meteo-marine', 'open-meteo-weather'];

    /** Una sola solicitud multi-punto por fuente (Open-Meteo cuenta una llamada por punto). */
    public static function buildUrl(string $source, array $stations, string $mode): string
    {
        $src = Catalog::source($source) ?? throw new \InvalidArgumentException("Fuente desconocida: $source");
        $q = [
            'latitude' => implode(',', array_map(static fn ($s) => number_format((float) $s['latitude'], 4, '.', ''), $stations)),
            'longitude' => implode(',', array_map(static fn ($s) => number_format((float) $s['longitude'], 4, '.', ''), $stations)),
            'timezone' => 'GMT',
            'timeformat' => 'iso8601',
        ];
        if ($mode === 'current') {
            $q['current'] = implode(',', Catalog::paramsFor($source));
        } else {
            $q['hourly'] = implode(',', Catalog::paramsFor($source));
            $q['forecast_days'] = '7';
        }
        if ($source === 'open-meteo-weather') {
            $q['wind_speed_unit'] = 'ms';
        }
        return $src['base_url'] . '?' . str_replace('%2C', ',', http_build_query($q));
    }

    /** @return array<int, array>|null */
    private static function locations(mixed $json, int $n): ?array
    {
        if ($n === 1 && is_array($json) && !array_is_list($json)) {
            return [$json];
        }
        if (is_array($json) && array_is_list($json) && count($json) === $n) {
            return $json;
        }
        return null;
    }

    private static function checkLocation(mixed $loc, array $st, array &$structural): bool
    {
        if (!is_array($loc)) {
            $structural[] = "{$st['code']}: ubicación no es un objeto";
            return false;
        }
        if (($loc['utc_offset_seconds'] ?? null) !== 0) {
            $structural[] = "{$st['code']}: utc_offset_seconds=" . json_encode($loc['utc_offset_seconds'] ?? null) . ' (se esperaba 0)';
            return false;
        }
        if (!Normalize::coordinatesMatch((float) $st['latitude'], (float) $st['longitude'], $loc['latitude'] ?? null, $loc['longitude'] ?? null)) {
            $structural[] = "{$st['code']}: celda devuelta (" . json_encode($loc['latitude'] ?? null) . ', ' . json_encode($loc['longitude'] ?? null) . ') lejos de la estación';
            return false;
        }
        return true;
    }

    /**
     * Bloque `current`: valores de modelo de los últimos 15 min ⇒ MODEL_ANALYSIS (nunca OBSERVED).
     * @return array{records: array, rejected: array, received: int, structural: string[]}
     */
    public static function parseCurrent(string $source, mixed $json, array $stations, \DateTimeImmutable $now): array
    {
        $out = ['records' => [], 'rejected' => [], 'received' => 0, 'structural' => []];
        $locs = self::locations($json, count($stations));
        if ($locs === null) {
            $out['structural'][] = 'La respuesta no tiene una ubicación por estación';
            return $out;
        }
        foreach ($stations as $i => $st) {
            $loc = $locs[$i];
            if (!self::checkLocation($loc, $st, $out['structural'])) {
                continue;
            }
            $cur = $loc['current'] ?? null;
            $units = is_array($loc['current_units'] ?? null) ? $loc['current_units'] : [];
            if (!is_array($cur)) {
                $out['structural'][] = "{$st['code']}: falta el bloque current";
                continue;
            }
            $time = Normalize::parseUtcTime($cur['time'] ?? null, $now, 1, 1);
            if ($time === null) {
                $out['structural'][] = "{$st['code']}: hora inválida o fuera de ventana (" . json_encode($cur['time'] ?? null) . ')';
                continue;
            }
            foreach (Catalog::paramsFor($source) as $param) {
                $out['received']++;
                $v = Catalog::variableByParam($source, $param);
                $raw = $cur[$param] ?? null;
                if ($raw === null) {
                    $out['rejected'][] = ['station' => $st['code'], 'variable' => $v['code'], 'reason' => 'sin valor (null)'];
                    continue;
                }
                if (!is_int($raw) && !is_float($raw)) {
                    $out['rejected'][] = ['station' => $st['code'], 'variable' => $v['code'], 'reason' => 'valor no numérico: ' . json_encode($raw)];
                    continue;
                }
                $unit = $units[$param] ?? null;
                $conv = Normalize::toCanonical((float) $raw, $unit, $v['canonical_unit']);
                if ($conv === null) {
                    $out['rejected'][] = ['station' => $st['code'], 'variable' => $v['code'], 'reason' => 'unidad inesperada: ' . json_encode($unit)];
                    continue;
                }
                $out['records'][] = [
                    'station' => $st['code'], 'source' => $source, 'variable' => $v['code'], 'time' => $time,
                    'value' => $conv['value'], 'original_value' => (float) $raw, 'original_unit' => $unit,
                    'data_class' => 'MODEL_ANALYSIS', 'quality_flag' => Normalize::quality($conv['value'], $v),
                    'transform' => $conv['transform'], 'source_lat' => (float) $loc['latitude'], 'source_lon' => (float) $loc['longitude'],
                ];
            }
        }
        return $out;
    }

    /**
     * Bloque `hourly` como pronóstico. Solo horas futuras respecto a issued_at.
     * @return array{records: array, rejected: array, received: int, structural: string[]}
     */
    public static function parseForecast(string $source, mixed $json, array $stations, \DateTimeImmutable $issuedAt): array
    {
        $out = ['records' => [], 'rejected' => [], 'received' => 0, 'structural' => []];
        $locs = self::locations($json, count($stations));
        if ($locs === null) {
            $out['structural'][] = 'La respuesta no tiene una ubicación por estación';
            return $out;
        }
        foreach ($stations as $i => $st) {
            $loc = $locs[$i];
            if (!self::checkLocation($loc, $st, $out['structural'])) {
                continue;
            }
            $h = $loc['hourly'] ?? null;
            $units = is_array($loc['hourly_units'] ?? null) ? $loc['hourly_units'] : [];
            if (!is_array($h) || !is_array($h['time'] ?? null)) {
                $out['structural'][] = "{$st['code']}: falta el bloque hourly";
                continue;
            }
            $times = array_map(static fn ($t) => Normalize::parseUtcTime($t, $issuedAt, 2, 20), $h['time']);
            foreach (Catalog::paramsFor($source) as $param) {
                $v = Catalog::variableByParam($source, $param);
                $series = $h[$param] ?? null;
                if (!is_array($series) || count($series) !== count($times)) {
                    $out['structural'][] = "{$st['code']}: serie $param ausente o de longitud distinta";
                    continue;
                }
                foreach ($series as $k => $raw) {
                    $t = $times[$k];
                    if ($t === null || $t <= $issuedAt) {
                        continue; // el pasado no es pronóstico
                    }
                    $out['received']++;
                    if (!is_int($raw) && !is_float($raw)) {
                        $out['rejected'][] = ['station' => $st['code'], 'variable' => $v['code'], 'reason' => 'sin valor'];
                        continue;
                    }
                    $conv = Normalize::toCanonical((float) $raw, $units[$param] ?? null, $v['canonical_unit']);
                    if ($conv === null) {
                        $out['rejected'][] = ['station' => $st['code'], 'variable' => $v['code'], 'reason' => 'unidad inesperada'];
                        continue;
                    }
                    if (Normalize::quality($conv['value'], $v) === 'BAD') {
                        $out['rejected'][] = ['station' => $st['code'], 'variable' => $v['code'], 'reason' => 'fuera de rango físico: ' . $conv['value']];
                        continue;
                    }
                    $out['records'][] = [
                        'station' => $st['code'], 'source' => $source, 'variable' => $v['code'],
                        'issued_at' => $issuedAt, 'valid_at' => $t,
                        'horizon_hours' => (int) round(($t->getTimestamp() - $issuedAt->getTimestamp()) / 3600),
                        'value' => $conv['value'],
                    ];
                }
            }
        }
        return $out;
    }
}
