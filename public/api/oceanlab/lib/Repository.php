<?php
// OceanLab MX · Acceso a datos. Todas las consultas son preparadas (parametrizadas).
declare(strict_types=1);

namespace OceanLab;

final class Repository
{
    /** Horizontes que se conservan de corridas antiguas para evaluar pronósticos (ADR-008). */
    public const EVAL_HORIZONS = [1, 3, 6, 12, 24, 48, 72];

    public static function syncCatalog(\PDO $pdo): void
    {
        $s = $pdo->prepare('INSERT INTO data_sources (code,name,provider,base_url,docs_url,source_type,license,attribution,update_interval_minutes,stale_after_minutes)
            VALUES (?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE name=VALUES(name),provider=VALUES(provider),base_url=VALUES(base_url),docs_url=VALUES(docs_url),
              source_type=VALUES(source_type),license=VALUES(license),attribution=VALUES(attribution),
              update_interval_minutes=VALUES(update_interval_minutes),stale_after_minutes=VALUES(stale_after_minutes)');
        foreach (Catalog::sources() as $x) {
            $s->execute([$x['code'], $x['name'], $x['provider'], $x['base_url'], $x['docs_url'], $x['source_type'], $x['license'], $x['attribution'], $x['update_interval_minutes'], $x['stale_after_minutes']]);
        }
        $s = $pdo->prepare('INSERT INTO variables (code,name_es,name_en,canonical_unit,physical_min,physical_max) VALUES (?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE name_es=VALUES(name_es),name_en=VALUES(name_en),canonical_unit=VALUES(canonical_unit),
              physical_min=VALUES(physical_min),physical_max=VALUES(physical_max)');
        foreach (Catalog::variables() as $x) {
            $s->execute([$x['code'], $x['name_es'], $x['name_en'], $x['canonical_unit'], $x['physical_min'], $x['physical_max']]);
        }
        $s = $pdo->prepare('INSERT INTO stations (code,name,station_type,latitude,longitude,region,ocean_region,timezone,description) VALUES (?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE name=VALUES(name),station_type=VALUES(station_type),latitude=VALUES(latitude),longitude=VALUES(longitude),
              region=VALUES(region),ocean_region=VALUES(ocean_region),timezone=VALUES(timezone),description=VALUES(description)');
        foreach (Catalog::stations() as $x) {
            $s->execute([$x['code'], $x['name'], $x['station_type'], $x['latitude'], $x['longitude'], $x['region'], $x['ocean_region'], $x['timezone'], $x['description']]);
        }
    }

    /** @return array{station: array<string,int>, source: array<string,int>, variable: array<string,int>} */
    public static function loadIds(\PDO $pdo): array
    {
        $map = static fn (string $t) => array_column($pdo->query("SELECT id, code FROM $t")->fetchAll(), 'id', 'code');
        return ['station' => $map('stations'), 'source' => $map('data_sources'), 'variable' => $map('variables')];
    }

    /** INSERT IGNORE multi-fila en lotes; devuelve filas insertadas. */
    private static function bulkInsert(\PDO $pdo, string $head, int $cols, array $rows, int $batch = 500): int
    {
        $n = 0;
        foreach (array_chunk($rows, $batch) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '(' . implode(',', array_fill(0, $cols, '?')) . ')'));
            $st = $pdo->prepare("$head VALUES $ph");
            $st->execute(array_merge(...$chunk));
            $n += $st->rowCount();
        }
        return $n;
    }

    public static function insertObservations(\PDO $pdo, array $ids, array $recs, \DateTimeImmutable $ingestedAt): int
    {
        $rows = [];
        foreach ($recs as $r) {
            $sid = $ids['station'][$r['station']] ?? null;
            $src = $ids['source'][$r['source']] ?? null;
            $vid = $ids['variable'][$r['variable']] ?? null;
            if ($sid === null || $src === null || $vid === null) {
                continue; // nunca debería pasar: el catálogo se sincroniza antes
            }
            $rows[] = [$sid, $src, $vid, sql_date($r['time']), sql_date($ingestedAt), $r['value'], $r['original_value'], $r['original_unit'],
                $r['data_class'], $r['quality_flag'], $r['transform'], $r['source_lat'], $r['source_lon']];
        }
        if (!$rows) {
            return 0;
        }
        $pdo->beginTransaction();
        try {
            $n = self::bulkInsert($pdo, 'INSERT IGNORE INTO observations
                (station_id,source_id,variable_id,observed_at,ingested_at,value,original_value,original_unit,data_class,quality_flag,transform,source_lat,source_lon)', 13, $rows);
            $pdo->commit();
            return $n;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Inserta una corrida de pronóstico y adelgaza las corridas anteriores a los horizontes de evaluación. */
    public static function insertForecasts(\PDO $pdo, array $ids, array $recs, \DateTimeImmutable $ingestedAt): int
    {
        if (!$recs) {
            return 0;
        }
        $rows = [];
        foreach ($recs as $r) {
            $rows[] = [$ids['station'][$r['station']], $ids['source'][$r['source']], $ids['variable'][$r['variable']],
                sql_date($r['issued_at']), sql_date($r['valid_at']), $r['horizon_hours'], $r['value'], 'FORECAST', sql_date($ingestedAt)];
        }
        $pdo->beginTransaction();
        try {
            $n = self::bulkInsert($pdo, 'INSERT IGNORE INTO forecasts (station_id,source_id,variable_id,issued_at,valid_at,horizon_hours,value,forecast_type,ingested_at)', 9, $rows);
            $in = implode(',', array_fill(0, count(self::EVAL_HORIZONS), '?'));
            $del = $pdo->prepare("DELETE FROM forecasts WHERE source_id = ? AND issued_at < ? AND horizon_hours NOT IN ($in)");
            $del->execute(array_merge([$ids['source'][$recs[0]['source']], sql_date($recs[0]['issued_at'])], self::EVAL_HORIZONS));
            $pdo->commit();
            return $n;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // ---------- Registro de ejecuciones y eventos de calidad ----------

    public static function startRun(\PDO $pdo, int $sourceId, string $job): int
    {
        $pdo->prepare("INSERT INTO ingestion_runs (source_id, job, started_at, status) VALUES (?,?,?,'running')")
            ->execute([$sourceId, $job, sql_date(now(), true)]);
        return (int) $pdo->lastInsertId();
    }

    public static function finishRun(\PDO $pdo, int $runId, array $r): void
    {
        $pdo->prepare('UPDATE ingestion_runs SET finished_at=?, status=?, http_status=?, records_received=?, records_inserted=?, records_rejected=?, error_message=?, duration_ms=? WHERE id=?')
            ->execute([sql_date(now(), true), $r['status'], $r['http_status'], $r['received'], $r['inserted'], $r['rejected'],
                $r['error'] !== null ? mb_substr($r['error'], 0, 500) : null, $r['duration_ms'], $runId]);
    }

    public static function lastOkRun(\PDO $pdo, int $sourceId, string $job): ?\DateTimeImmutable
    {
        $st = $pdo->prepare("SELECT MAX(started_at) AS t FROM ingestion_runs WHERE source_id=? AND job=? AND status IN ('ok','partial')");
        $st->execute([$sourceId, $job]);
        $t = $st->fetchColumn();
        return $t ? new \DateTimeImmutable(substr((string) $t, 0, 19), new \DateTimeZone('UTC')) : null;
    }

    /** Abre un evento si no hay uno abierto con la misma clave (deduplicación). */
    public static function openEvent(\PDO $pdo, int $sourceId, string $type, string $severity, string $description, string $dedupKey): void
    {
        $st = $pdo->prepare('SELECT id FROM quality_events WHERE dedup_key=? AND resolved_at IS NULL LIMIT 1');
        $st->execute([$dedupKey]);
        if ($st->fetchColumn()) {
            return;
        }
        $pdo->prepare('INSERT INTO quality_events (source_id, event_type, severity, detected_at, description, dedup_key) VALUES (?,?,?,?,?,?)')
            ->execute([$sourceId, $type, $severity, sql_date(now()), mb_substr($description, 0, 500), $dedupKey]);
    }

    public static function resolveEvents(\PDO $pdo, string $dedupPrefix): void
    {
        $pdo->prepare('UPDATE quality_events SET resolved_at=? WHERE resolved_at IS NULL AND dedup_key LIKE ?')
            ->execute([sql_date(now()), addcslashes($dedupPrefix, '%_') . '%']);
    }

    // ---------- Lecturas para la API ----------

    public static function queryLatest(\PDO $pdo, ?string $stationCode = null): array
    {
        $sql = 'SELECT s.code AS station, v.code AS variable, so.code AS source, so.stale_after_minutes,
                   o.observed_at, o.ingested_at, o.value, o.original_value, o.original_unit, o.data_class, o.quality_flag, o.transform,
                   o.source_lat, o.source_lon
              FROM observations o
              JOIN (SELECT o2.station_id, o2.variable_id, MAX(o2.observed_at) AS m
                      FROM observations o2 WHERE o2.observed_at > (UTC_TIMESTAMP() - INTERVAL 3 DAY)
                     GROUP BY o2.station_id, o2.variable_id) x
                ON x.station_id = o.station_id AND x.variable_id = o.variable_id AND x.m = o.observed_at
              JOIN stations s ON s.id = o.station_id
              JOIN variables v ON v.id = o.variable_id
              JOIN data_sources so ON so.id = o.source_id
             WHERE o.observed_at > (UTC_TIMESTAMP() - INTERVAL 3 DAY)';
        $params = [];
        if ($stationCode !== null) {
            $sql .= ' AND s.code = ?';
            $params[] = $stationCode;
        }
        $st = $pdo->prepare($sql . ' ORDER BY s.code, v.code');
        $st->execute($params);
        return $st->fetchAll();
    }

    public static function queryHistory(\PDO $pdo, string $station, string $variable, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit, int $offset): array
    {
        $st = $pdo->prepare('SELECT o.observed_at, o.value, o.data_class, o.quality_flag, so.code AS source
              FROM observations o
              JOIN stations s ON s.id = o.station_id
              JOIN variables v ON v.id = o.variable_id
              JOIN data_sources so ON so.id = o.source_id
             WHERE s.code = ? AND v.code = ? AND o.observed_at BETWEEN ? AND ?
             ORDER BY o.observed_at
             LIMIT ? OFFSET ?');
        $st->bindValue(1, $station);
        $st->bindValue(2, $variable);
        $st->bindValue(3, sql_date($from));
        $st->bindValue(4, sql_date($to));
        $st->bindValue(5, $limit, \PDO::PARAM_INT);
        $st->bindValue(6, $offset, \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    }

    /** Serie reciente de todas las variables de una estación (para mini gráficas y tendencias). */
    public static function querySeries(\PDO $pdo, string $station, \DateTimeImmutable $from): array
    {
        $st = $pdo->prepare('SELECT v.code AS variable, o.observed_at, o.value
              FROM observations o
              JOIN stations s ON s.id = o.station_id
              JOIN variables v ON v.id = o.variable_id
             WHERE s.code = ? AND o.observed_at >= ?
             ORDER BY v.code, o.observed_at');
        $st->execute([$station, sql_date($from)]);
        return $st->fetchAll();
    }

    public static function queryForecast(\PDO $pdo, string $station, string $variable): array
    {
        $st = $pdo->prepare('SELECT f.issued_at, f.valid_at, f.horizon_hours, f.value, f.forecast_type, so.code AS source
              FROM forecasts f
              JOIN stations s ON s.id = f.station_id
              JOIN variables v ON v.id = f.variable_id
              JOIN data_sources so ON so.id = f.source_id
             WHERE s.code = ? AND v.code = ?
               AND f.issued_at = (SELECT MAX(f2.issued_at) FROM forecasts f2 WHERE f2.station_id = f.station_id AND f2.variable_id = f.variable_id)
               AND f.valid_at >= UTC_TIMESTAMP()
             ORDER BY f.valid_at');
        $st->execute([$station, $variable]);
        return $st->fetchAll();
    }

    public static function querySourceStatus(\PDO $pdo): array
    {
        return $pdo->query("SELECT so.code, so.name, so.license, so.attribution, so.docs_url, so.update_interval_minutes, so.stale_after_minutes, so.enabled,
                (SELECT MAX(r.started_at) FROM ingestion_runs r WHERE r.source_id = so.id) AS last_run,
                (SELECT MAX(r.started_at) FROM ingestion_runs r WHERE r.source_id = so.id AND r.status IN ('ok','partial')) AS last_success,
                (SELECT r.status FROM ingestion_runs r WHERE r.source_id = so.id ORDER BY r.started_at DESC LIMIT 1) AS last_status,
                (SELECT r.duration_ms FROM ingestion_runs r WHERE r.source_id = so.id ORDER BY r.started_at DESC LIMIT 1) AS last_duration_ms,
                (SELECT MAX(o.observed_at) FROM observations o WHERE o.source_id = so.id) AS latest_data
              FROM data_sources so ORDER BY so.id")->fetchAll();
    }

    public static function queryCounts(\PDO $pdo): array
    {
        return [
            'observations' => (int) $pdo->query('SELECT COUNT(*) FROM observations')->fetchColumn(),
            'forecasts' => (int) $pdo->query('SELECT COUNT(*) FROM forecasts')->fetchColumn(),
            'open_quality_events' => (int) $pdo->query('SELECT COUNT(*) FROM quality_events WHERE resolved_at IS NULL')->fetchColumn(),
        ];
    }

    public static function queryOpenEvents(\PDO $pdo): array
    {
        return $pdo->query('SELECT q.event_type, q.severity, q.detected_at, q.description, so.code AS source
              FROM quality_events q LEFT JOIN data_sources so ON so.id = q.source_id
             WHERE q.resolved_at IS NULL ORDER BY q.detected_at DESC LIMIT 50')->fetchAll();
    }
}
