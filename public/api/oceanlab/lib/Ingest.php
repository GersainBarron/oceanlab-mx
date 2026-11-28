<?php
// OceanLab MX · Orquestador de ingestión. Lo invoca el cron de Hostinger (CLI o HTTP).
// Cada fuente se procesa por separado: una caída no detiene a las demás.
declare(strict_types=1);

namespace OceanLab;

final class Ingest
{
    public const JOBS = [
        'current' => ['sources' => OpenMeteo::SOURCES, 'min_interval_min' => 14],
        'forecast' => ['sources' => OpenMeteo::SOURCES, 'min_interval_min' => 350],
    ];

    /**
     * @param array{force?: bool, http?: array} $opts
     * @return array{job: string, started_at: string, locked: bool, sources: array}
     */
    public static function runJob(\PDO $pdo, string $job, array $opts = []): array
    {
        if (!isset(self::JOBS[$job])) {
            throw new \InvalidArgumentException('job inválido');
        }
        $out = ['job' => $job, 'started_at' => now()->format('Y-m-d\TH:i:s\Z'), 'locked' => false, 'sources' => []];
        // GET_LOCK impide ejecuciones simultáneas aunque el cron se encime.
        $lock = "oceanlab:$job";
        $st = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $st->execute([$lock]);
        if ((int) $st->fetchColumn() !== 1) {
            $out['locked'] = true;
            return $out;
        }
        try {
            Repository::syncCatalog($pdo);
            $ids = Repository::loadIds($pdo);
            foreach (self::JOBS[$job]['sources'] as $code) {
                $out['sources'][] = self::runSource($pdo, $ids, $job, $code, $opts);
            }
            if ($job === 'current') {
                Cache::write('latest', ['written_at' => now()->format('Y-m-d\TH:i:s\Z'), 'rows' => Repository::queryLatest($pdo)]);
            }
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
        return $out;
    }

    private static function runSource(\PDO $pdo, array $ids, string $job, string $code, array $opts): array
    {
        $sourceId = (int) $ids['source'][$code];
        $t0 = hrtime(true);
        $res = ['source' => $code, 'status' => 'skipped', 'http_status' => null, 'received' => 0, 'inserted' => 0, 'rejected' => 0, 'error' => null, 'duration_ms' => 0];

        // Sin descargas redundantes: Open-Meteo no envía ETag, así que se respeta un intervalo mínimo.
        $last = Repository::lastOkRun($pdo, $sourceId, $job);
        if (empty($opts['force']) && $last !== null && (now()->getTimestamp() - $last->getTimestamp()) < self::JOBS[$job]['min_interval_min'] * 60) {
            $res['error'] = 'Última ejecución correcta hace ' . intdiv(now()->getTimestamp() - $last->getTimestamp(), 60) . ' min';
            return $res;
        }

        $runId = Repository::startRun($pdo, $sourceId, $job);
        $res['status'] = 'failed';
        $res = self::execute($pdo, $ids, $job, $code, $sourceId, $opts, $res);
        $res['duration_ms'] = (int) ((hrtime(true) - $t0) / 1e6);
        try {
            Repository::finishRun($pdo, $runId, $res);
        } catch (\Throwable) {
            // no ocultar el resultado principal si el registro falla
        }
        return $res;
    }

    private static function execute(\PDO $pdo, array $ids, string $job, string $code, int $sourceId, array $opts, array $res): array
    {
        try {
            $stations = Catalog::stations();
            $r = Http::fetchJson(OpenMeteo::buildUrl($code, $stations, $job), $opts['http'] ?? []);
            $res['http_status'] = $r['status'];
            if (!$r['ok']) {
                $res['error'] = $r['error'];
                Repository::openEvent($pdo, $sourceId, 'source_unavailable', 'INTEGRATION_ERROR', "$code ($job): {$r['error']}", "src:$code:$job:unavailable");
                return $res;
            }
            Repository::resolveEvents($pdo, "src:$code:$job:unavailable");
            $now = now();
            if ($job === 'current') {
                $p = OpenMeteo::parseCurrent($code, $r['json'], $stations, $now);
                $res['inserted'] = Repository::insertObservations($pdo, $ids, $p['records'], $now);
                foreach ($p['records'] as $rec) {
                    if ($rec['quality_flag'] === 'BAD') {
                        Repository::openEvent($pdo, $sourceId, 'physically_inconsistent', 'QUALITY_WARNING',
                            "{$rec['station']}/{$rec['variable']} = {$rec['value']} fuera de límites físicos", "qc:$code:{$rec['station']}:{$rec['variable']}");
                    }
                }
            } else {
                $issued = $now->setTime((int) $now->format('H'), 0, 0);
                $p = OpenMeteo::parseForecast($code, $r['json'], $stations, $issued);
                $res['inserted'] = Repository::insertForecasts($pdo, $ids, $p['records'], $now);
            }
            $res['received'] = $p['received'];
            $res['rejected'] = count($p['rejected']);
            if ($p['structural']) {
                $res['error'] = implode('; ', $p['structural']);
                Repository::openEvent($pdo, $sourceId, 'format_change', 'INTEGRATION_ERROR', "$code: {$res['error']}", "src:$code:$job:format");
            } else {
                Repository::resolveEvents($pdo, "src:$code:$job:format");
            }
            // Rechazos aislados (p. ej. radiación de −1 W/m² de noche en el modelo) se cuentan y se descartan,
            // pero solo degradan la fuente si superan el 1 % de lo recibido.
            $res['status'] = ($res['error'] !== null || $res['rejected'] > 0.01 * $res['received']) ? 'partial' : 'ok';
            if ($res['received'] === 0 || $res['rejected'] === $res['received']) {
                $res['status'] = 'failed';
            }
            return $res;
        } catch (\Throwable $e) {
            $res['error'] = 'Error interno: ' . $e->getMessage();
            return $res;
        }
    }
}
