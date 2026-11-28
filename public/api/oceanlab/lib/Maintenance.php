<?php
// OceanLab MX · Mantenimiento diario (Fase 9): resúmenes diarios, verificación de pronósticos,
// retención configurable y reporte diario. Lo invoca el cron: php cron.php maintenance
declare(strict_types=1);

namespace OceanLab;

final class Maintenance
{
    /** Valores por omisión; se pueden cambiar con la clave 'retention' de oceanlab-config.php. */
    public const RETENTION = [
        'observations_detail_days' => 90,  // después: se conserva solo el valor de cada hora en punto
        'forecasts_days' => 400,           // pronósticos ya vencidos (para evaluar el desempeño)
        'runs_days' => 180,                // bitácora de ejecuciones
        'resolved_events_days' => 365,     // eventos de calidad ya resueltos
    ];
    /** Horizontes evaluados: los mismos que se conservan de las corridas antiguas (ADR-008). */
    public const HORIZONS = [1, 3, 6, 12, 24, 48, 72];
    private const BATCH = 5000;

    public static function retention(): array
    {
        $cfg = config()['retention'] ?? [];
        $out = self::RETENTION;
        foreach ($out as $k => $v) {
            if (isset($cfg[$k]) && is_int($cfg[$k]) && $cfg[$k] >= 7) {
                $out[$k] = $cfg[$k];
            }
        }
        return $out;
    }

    /**
     * @return array{locked: bool, summaries: int, deleted: array<string,int>, verification: array, report: ?string, duration_ms: int}
     */
    public static function run(\PDO $pdo, ?\DateTimeImmutable $now = null, float $timeBudgetS = 240.0): array
    {
        $now ??= now();
        $t0 = hrtime(true);
        $out = ['locked' => false, 'summaries' => 0, 'deleted' => [], 'verification' => [], 'report' => null, 'duration_ms' => 0];
        $st = $pdo->prepare("SELECT GET_LOCK('oceanlab:maintenance', 0)");
        $st->execute();
        if ((int) $st->fetchColumn() !== 1) {
            $out['locked'] = true;
            return $out;
        }
        try {
            $deadline = microtime(true) + $timeBudgetS;
            $out['summaries'] = self::summarize($pdo, $now);
            $out['deleted'] = self::prune($pdo, $now, $deadline);
            $out['verification'] = self::verification($pdo, $now, 30);
            $out['report'] = self::writeReport($pdo, $now, $out);
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('oceanlab:maintenance')")->fetchAll();
        }
        $out['duration_ms'] = (int) ((hrtime(true) - $t0) / 1e6);
        return $out;
    }

    /** Agrega los días UTC completos de los últimos 35 días (idempotente: recalcula y reemplaza). */
    public static function summarize(\PDO $pdo, \DateTimeImmutable $now): int
    {
        $today = $now->setTime(0, 0);
        $st = $pdo->prepare('INSERT INTO daily_summaries (station_id, variable_id, day, n, min_value, max_value, mean_value)
            SELECT station_id, variable_id, DATE(observed_at), COUNT(*), MIN(value), MAX(value), AVG(value)
              FROM observations
             WHERE observed_at >= ? AND observed_at < ?
             GROUP BY station_id, variable_id, DATE(observed_at)
            ON DUPLICATE KEY UPDATE n = VALUES(n), min_value = VALUES(min_value), max_value = VALUES(max_value), mean_value = VALUES(mean_value)');
        $st->execute([sql_date($today->modify('-35 days')), sql_date($today)]);
        return $st->rowCount();
    }

    /** Borra por lotes para no bloquear tablas; se detiene si se acaba el tiempo y sigue al día siguiente. */
    public static function prune(\PDO $pdo, \DateTimeImmutable $now, float $deadline): array
    {
        $r = self::retention();
        $jobs = [
            // Reducción a horario: el detalle de 15 min se conserva 90 días; después, solo la hora en punto.
            'observations_subhourly' => ['DELETE FROM observations WHERE observed_at < ? AND MINUTE(observed_at) <> 0 LIMIT ' . self::BATCH, $r['observations_detail_days']],
            'forecasts' => ['DELETE FROM forecasts WHERE valid_at < ? LIMIT ' . self::BATCH, $r['forecasts_days']],
            'ingestion_runs' => ['DELETE FROM ingestion_runs WHERE started_at < ? LIMIT ' . self::BATCH, $r['runs_days']],
            'quality_events' => ['DELETE FROM quality_events WHERE resolved_at IS NOT NULL AND resolved_at < ? LIMIT ' . self::BATCH, $r['resolved_events_days']],
        ];
        $deleted = [];
        foreach ($jobs as $name => [$sql, $days]) {
            $cut = sql_date($now->modify("-$days days"));
            $deleted[$name] = 0;
            $st = $pdo->prepare($sql);
            do {
                $st->execute([$cut]);
                $n = $st->rowCount();
                $deleted[$name] += $n;
            } while ($n === self::BATCH && microtime(true) < $deadline);
        }
        return $deleted;
    }

    /**
     * Verificación de pronósticos contra lo que después guardó OceanLab para la misma hora
     * (análisis del mismo proveedor), por variable y horizonte, en los últimos $days días.
     * Incluye la persistencia (el último valor conocido al emitir) como línea base: skill = 1 − MAE/MAE_persistencia.
     */
    public static function verification(\PDO $pdo, \DateTimeImmutable $now, int $days): array
    {
        $in = implode(',', self::HORIZONS);
        $st = $pdo->prepare("SELECT v.code AS variable, f.horizon_hours AS h, COUNT(*) AS n,
                AVG(ABS(f.value - o.value)) AS mae,
                SQRT(AVG(POW(f.value - o.value, 2))) AS rmse,
                AVG(f.value - o.value) AS bias,
                AVG(ABS(p.value - o.value)) AS mae_persistence,
                SUM(p.value IS NOT NULL) AS n_persistence
              FROM forecasts f
              JOIN observations o ON o.station_id = f.station_id AND o.variable_id = f.variable_id AND o.observed_at = f.valid_at
              LEFT JOIN observations p ON p.station_id = f.station_id AND p.variable_id = f.variable_id AND p.observed_at = f.issued_at
              JOIN variables v ON v.id = f.variable_id
             WHERE f.valid_at >= ? AND f.valid_at < ? AND f.horizon_hours IN ($in)
             GROUP BY v.code, f.horizon_hours
             ORDER BY v.code, f.horizon_hours");
        $st->execute([sql_date($now->modify("-$days days")), sql_date($now)]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $maeP = $r['n_persistence'] > 0 && $r['mae_persistence'] !== null ? (float) $r['mae_persistence'] : null;
            $mae = (float) $r['mae'];
            $out[] = [
                'variable' => $r['variable'], 'horizon_hours' => (int) $r['h'], 'n' => (int) $r['n'],
                'mae' => round($mae, 4), 'rmse' => round((float) $r['rmse'], 4), 'bias' => round((float) $r['bias'], 4),
                'mae_persistence' => $maeP !== null ? round($maeP, 4) : null,
                // Solo hay skill si la persistencia se pudo calcular con todos los pares y su error no es cero.
                'skill_vs_persistence' => ($maeP !== null && $maeP > 0 && (int) $r['n_persistence'] === (int) $r['n']) ? round(1 - $mae / $maeP, 3) : null,
            ];
        }
        return $out;
    }

    /** Reporte diario en JSON (fuera de la carpeta pública) y registro en scientific_reports. */
    public static function writeReport(\PDO $pdo, \DateTimeImmutable $now, array $result): ?string
    {
        $day = $now->modify('-1 day')->format('Y-m-d');
        $from = $day . ' 00:00:00';
        $to = $now->setTime(0, 0)->format('Y-m-d H:i:s');
        $q = static function (string $sql, array $p = []) use ($pdo): array {
            $st = $pdo->prepare($sql);
            $st->execute($p);
            return $st->fetchAll();
        };
        $report = [
            'report_date' => $day,
            'generated_at' => $now->format('Y-m-d\TH:i:s\Z'),
            'note' => 'Reporte automático de OceanLab MX. Datos de modelos públicos (MODEL_ANALYSIS); no es un producto oficial.',
            'runs' => $q("SELECT so.code AS source, r.job, r.status, COUNT(*) AS n, ROUND(AVG(r.duration_ms)) AS avg_ms, SUM(r.records_inserted) AS inserted, SUM(r.records_rejected) AS rejected
                            FROM ingestion_runs r JOIN data_sources so ON so.id = r.source_id
                           WHERE r.started_at >= ? AND r.started_at < ? GROUP BY so.code, r.job, r.status ORDER BY so.code, r.job, r.status", [$from, $to]),
            'events_opened' => $q("SELECT event_type, severity, description, detected_at FROM quality_events WHERE detected_at >= ? AND detected_at < ? ORDER BY detected_at", [$from, $to]),
            'summaries' => $q("SELECT s.code AS station, v.code AS variable, d.n, d.min_value, d.max_value, ROUND(d.mean_value, 3) AS mean_value
                                 FROM daily_summaries d JOIN stations s ON s.id = d.station_id JOIN variables v ON v.id = d.variable_id
                                WHERE d.day = ? ORDER BY s.code, v.code", [$day]),
            'verification_30d' => $result['verification'],
            'maintenance' => ['summaries_upserted' => $result['summaries'], 'deleted' => $result['deleted'], 'retention' => self::retention()],
        ];
        $name = "report-$day";
        if (!Cache::write($name, $report)) {
            return null;
        }
        $pdo->prepare('INSERT INTO scientific_reports (report_date, generated_at, format, path) VALUES (?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE generated_at = VALUES(generated_at), path = VALUES(path)')
            ->execute([$day, sql_date($now), 'json', "$name.json"]);
        return $day;
    }
}
