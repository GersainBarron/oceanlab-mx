<?php
// OceanLab MX · Router de la API pública v1 (solo lectura, solo GET).
// .htaccess dirige /api/oceanlab/v1/<ruta> aquí con ?route=<ruta>.
declare(strict_types=1);

namespace OceanLab;

require_once __DIR__ . '/../lib/bootstrap.php';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    Api::error(405, 'METHOD_NOT_ALLOWED', 'Solo GET.');
    exit;
}

$route = trim((string) ($_GET['route'] ?? ''), '/');
if (!preg_match('#^[a-z0-9/-]{0,80}$#', $route)) {
    Api::error(404, 'NOT_FOUND', 'Ruta desconocida.');
    exit;
}
$parts = $route === '' ? [] : explode('/', $route);

try {
    route($parts);
} catch (\Throwable $e) {
    error_log('[oceanlab] ' . $e->getMessage()); // detalle solo en el log del servidor
    Api::error(503, 'UNAVAILABLE', 'El servicio no está disponible en este momento.');
}

function route(array $p): void
{
    $n = count($p);
    if ($n === 0) {
        Api::send(['meta' => Api::meta(), 'data' => ['endpoints' => [
            'status', 'sources', 'current', 'stations', 'stations/{id}', 'stations/{id}/current',
            'stations/{id}/historical?variable=&from=&to=&limit=&page=', 'stations/{id}/forecast?variable=', 'stations/{id}/series?hours=',
            'stations/{id}/daily?variable=&days=', 'verification?days=', 'reports', 'reports/{fecha|latest}',
        ]]], 200, 3600);
        return;
    }
    switch (true) {
        case $p === ['status']:
            status();
            return;
        case $p === ['sources']:
            Api::send(['meta' => Api::meta(), 'data' => array_map(static fn ($s) => array_intersect_key($s, array_flip(
                ['code', 'name', 'provider', 'base_url', 'docs_url', 'source_type', 'license', 'attribution', 'update_interval_minutes'])), Catalog::sources())], 200, 3600);
            return;
        case $p === ['current']:
            [$rows, $from] = Api::latestRows();
            if ($rows === null) {
                Api::error(503, 'UNAVAILABLE', 'No hay datos disponibles en este momento.');
                return;
            }
            $data = array_map(static fn ($s) => ['station' => array_intersect_key($s, array_flip(['code', 'name', 'station_type', 'latitude', 'longitude', 'timezone']))]
                + Api::buildCurrent($s['code'], $rows), Catalog::stations());
            Api::send(['meta' => Api::meta(['served_from' => $from]), 'data' => $data], 200, 120);
            return;
        case $p === ['stations']:
            $vars = array_column(Catalog::variables(), 'code');
            $srcs = array_values(array_unique(array_column(Catalog::variables(), 'source')));
            Api::send(['meta' => Api::meta(), 'data' => array_map(static fn ($s) => $s + [
                'sources' => $srcs, 'variables' => $vars,
                'note' => 'Estación virtual: punto de consulta de modelos numéricos, no una boya física.',
            ], Catalog::stations())], 200, 3600);
            return;
        case $p === ['verification']:
            $days = Api::intParam($_GET['days'] ?? null, 30, 1, 90);
            $pdo = Db::pdo();
            if ($days === null || $pdo === null) {
                Api::error($days === null ? 400 : 503, $days === null ? 'BAD_PARAMETER' : 'UNAVAILABLE', $days === null ? 'days debe estar entre 1 y 90.' : 'Base de datos no configurada.');
                return;
            }
            Api::send(['meta' => Api::meta(['days' => $days,
                'method' => 'Pronóstico guardado frente al valor que OceanLab guardó después para la misma hora y estación (análisis del mismo proveedor, no una medición independiente). Línea base: persistencia del último valor conocido al emitir. skill = 1 − MAE/MAE_persistencia.']),
                'data' => Maintenance::verification($pdo, now(), $days)], 200, 3600);
            return;
        case $p === ['reports']:
            $pdo = Db::pdo();
            if ($pdo === null) {
                Api::error(503, 'UNAVAILABLE', 'Base de datos no configurada.');
                return;
            }
            $rows = $pdo->query('SELECT report_date, generated_at FROM scientific_reports WHERE format = \'json\' ORDER BY report_date DESC LIMIT 60')->fetchAll();
            Api::send(['meta' => Api::meta(), 'data' => array_map(static fn ($r) => ['report_date' => $r['report_date'], 'generated_at' => iso($r['generated_at'])], $rows)], 200, 600);
            return;
        case $n === 2 && $p[0] === 'reports':
            $date = $p[1];
            if ($date === 'latest') {
                $pdo = Db::pdo();
                $date = $pdo ? (string) ($pdo->query('SELECT MAX(report_date) FROM scientific_reports')->fetchColumn() ?: '') : '';
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ($rep = Cache::read("report-$date")) === null) {
                Api::error(404, 'NOT_FOUND', 'Reporte no disponible.');
                return;
            }
            Api::send(['meta' => Api::meta(), 'data' => $rep], 200, 3600);
            return;
        case $n >= 2 && $p[0] === 'stations':
            $st = Catalog::station($p[1]);
            if ($st === null) {
                Api::error(404, 'NOT_FOUND', 'Estación desconocida.');
                return;
            }
            station($st, $p[2] ?? '', $n);
            return;
    }
    Api::error(404, 'NOT_FOUND', 'Ruta desconocida.');
}

function station(array $st, string $sub, int $n): void
{
    if ($n > 3) {
        Api::error(404, 'NOT_FOUND', 'Ruta desconocida.');
        return;
    }
    if ($sub === '') {
        $vars = array_map(static fn ($v) => ['code' => $v['code'], 'name_es' => $v['name_es'], 'name_en' => $v['name_en'], 'unit' => $v['canonical_unit'], 'source' => $v['source']], Catalog::variables());
        Api::send(['meta' => Api::meta(), 'data' => $st + ['variables' => $vars]], 200, 3600);
        return;
    }
    if ($sub === 'current') {
        [$rows, $from] = Api::latestRows($st['code']);
        if ($rows === null) {
            Api::error(503, 'UNAVAILABLE', 'No hay datos disponibles en este momento.');
            return;
        }
        Api::send(['meta' => Api::meta(['served_from' => $from, 'station' => $st['code']]), 'data' => Api::buildCurrent($st['code'], $rows)], 200, 120);
        return;
    }
    if ($sub === 'series') {
        $hours = Api::intParam($_GET['hours'] ?? null, 24, 1, 72);
        if ($hours === null) {
            Api::error(400, 'BAD_PARAMETER', 'hours debe estar entre 1 y 72.');
            return;
        }
        $pdo = Db::pdo();
        if ($pdo === null) {
            Api::error(503, 'UNAVAILABLE', 'Base de datos no configurada.');
            return;
        }
        $from = now()->modify("-{$hours} hours");
        $series = [];
        foreach (Repository::querySeries($pdo, $st['code'], $from) as $r) {
            $series[$r['variable']][] = [iso($r['observed_at']), (float) $r['value']];
        }
        Api::send(['meta' => Api::meta(['station' => $st['code'], 'hours' => $hours, 'from' => $from->format('Y-m-d\TH:i:s\Z'),
            'format' => '[valid_at, value] en la unidad canónica de cada variable']), 'data' => $series ?: new \stdClass()], 200, 300);
        return;
    }
    if ($sub === 'daily') {
        $v = Catalog::variable((string) ($_GET['variable'] ?? ''));
        $days = Api::intParam($_GET['days'] ?? null, 365, 1, 3660);
        $pdo = Db::pdo();
        if ($v === null || $days === null) {
            Api::error(400, 'BAD_PARAMETER', 'Parámetros variable o days inválidos.');
            return;
        }
        if ($pdo === null) {
            Api::error(503, 'UNAVAILABLE', 'Base de datos no configurada.');
            return;
        }
        $q = $pdo->prepare('SELECT d.day, d.n, d.min_value, d.max_value, d.mean_value FROM daily_summaries d
              JOIN stations s ON s.id = d.station_id JOIN variables v ON v.id = d.variable_id
             WHERE s.code = ? AND v.code = ? AND d.day >= ? ORDER BY d.day');
        $q->execute([$st['code'], $v['code'], now()->modify("-$days days")->format('Y-m-d')]);
        Api::send(['meta' => Api::meta(['station' => $st['code'], 'variable' => $v['code'], 'unit' => $v['canonical_unit'], 'days' => $days,
            'note' => 'Resumen diario UTC (mínimo, máximo y media) de los valores guardados.']),
            'data' => array_map(static fn ($r) => ['day' => $r['day'], 'n' => (int) $r['n'], 'min' => (float) $r['min_value'], 'max' => (float) $r['max_value'], 'mean' => round((float) $r['mean_value'], 4)], $q->fetchAll())], 200, 3600);
        return;
    }
    if ($sub !== 'historical' && $sub !== 'forecast') {
        Api::error(404, 'NOT_FOUND', 'Ruta desconocida.');
        return;
    }
    $variable = (string) ($_GET['variable'] ?? '');
    $v = Catalog::variable($variable);
    if ($v === null) {
        Api::error(400, 'BAD_PARAMETER', 'Parámetro variable inválido.');
        return;
    }
    $pdo = Db::pdo();
    if ($pdo === null) {
        Api::error(503, 'UNAVAILABLE', 'Base de datos no configurada.');
        return;
    }
    if ($sub === 'forecast') {
        $rows = Repository::queryForecast($pdo, $st['code'], $variable);
        Api::send([
            'meta' => Api::meta(['station' => $st['code'], 'variable' => $variable, 'unit' => $v['canonical_unit'], 'data_class' => 'FORECAST',
                'issued_at' => iso($rows[0]['issued_at'] ?? null), 'note' => 'Pronóstico de un modelo externo. No sustituye avisos oficiales.']),
            'data' => array_map(static fn ($r) => ['valid_at' => iso($r['valid_at']), 'horizon_hours' => (int) $r['horizon_hours'], 'value' => (float) $r['value'], 'source' => $r['source']], $rows),
        ], 200, 900);
        return;
    }
    $now = now();
    $to = Api::dateParam($_GET['to'] ?? null, $now);
    $from = Api::dateParam($_GET['from'] ?? null, $now->modify('-1 day'));
    $limit = Api::intParam($_GET['limit'] ?? null, 500, 1, 2000);
    $page = Api::intParam($_GET['page'] ?? null, 1, 1, 10000);
    if ($to === null || $from === null || $limit === null || $page === null) {
        Api::error(400, 'BAD_PARAMETER', 'Parámetros de fecha o paginación inválidos.');
        return;
    }
    if ($from > $to || ($to->getTimestamp() - $from->getTimestamp()) > 31 * 86400) {
        Api::error(400, 'BAD_RANGE', 'El intervalo debe ser positivo y de hasta 31 días.');
        return;
    }
    $rows = Repository::queryHistory($pdo, $st['code'], $variable, $from, $to, $limit + 1, ($page - 1) * $limit);
    Api::send([
        'meta' => Api::meta(['station' => $st['code'], 'variable' => $variable, 'unit' => $v['canonical_unit'],
            'from' => $from->format('Y-m-d\TH:i:s\Z'), 'to' => $to->format('Y-m-d\TH:i:s\Z'), 'page' => $page, 'limit' => $limit, 'has_more' => count($rows) > $limit]),
        'data' => array_map(static fn ($r) => ['valid_at' => iso($r['observed_at']), 'value' => (float) $r['value'], 'data_class' => $r['data_class'],
            'quality_flag' => $r['quality_flag'], 'source' => $r['source']], array_slice($rows, 0, $limit)),
    ], 200, 300);
}

/** Salud real del observatorio, no solo «el servidor responde». */
function status(): void
{
    $base = ['api' => 'AVAILABLE', 'stations' => count(Catalog::stations())];
    try {
        $pdo = Db::pdo();
    } catch (\Throwable) {
        $pdo = false;
    }
    if ($pdo === null) {
        Api::send(['meta' => Api::meta(), 'data' => $base + ['database' => 'NOT_CONFIGURED', 'overall' => 'UNAVAILABLE', 'sources' => []]], 200, 30);
        return;
    }
    try {
        if ($pdo === false) {
            throw new \RuntimeException('db');
        }
        $src = array_map(static function ($s) {
            $fresh = Api::freshness($s['latest_data'], (int) $s['stale_after_minutes']);
            $degraded = in_array($s['last_status'], ['failed', 'partial'], true);
            return [
                'code' => $s['code'], 'name' => $s['name'], 'license' => $s['license'], 'attribution' => $s['attribution'], 'docs_url' => $s['docs_url'],
                'enabled' => (bool) $s['enabled'], 'update_interval_minutes' => (int) $s['update_interval_minutes'],
                'last_run' => iso($s['last_run']), 'last_success' => iso($s['last_success']), 'last_status' => $s['last_status'],
                'last_duration_ms' => $s['last_duration_ms'] !== null ? (int) $s['last_duration_ms'] : null, 'latest_data' => iso($s['latest_data']),
                'state' => $fresh === 'AVAILABLE' ? ($degraded ? 'DEGRADED' : 'UPDATED') : $fresh,
            ];
        }, Repository::querySourceStatus($pdo));
        $updated = count(array_filter($src, static fn ($s) => in_array($s['state'], ['UPDATED', 'DEGRADED'], true)));
        $hasData = count(array_filter($src, static fn ($s) => $s['latest_data'] !== null)) > 0;
        $overall = ($src && $updated === count($src)) ? 'AVAILABLE' : ($updated > 0 ? 'PARTIAL' : ($hasData ? 'STALE' : 'UNAVAILABLE'));
        $latest = array_filter(array_column($src, 'latest_data'));
        sort($latest);
        Api::send(['meta' => Api::meta(), 'data' => $base + [
            'database' => 'AVAILABLE', 'overall' => $overall, 'active_sources' => $updated, 'last_update' => end($latest) ?: null,
            'records' => Repository::queryCounts($pdo), 'sources' => $src,
            'open_events' => array_map(static fn ($e) => ['type' => $e['event_type'], 'severity' => $e['severity'], 'detected_at' => iso($e['detected_at']),
                'description' => $e['description'], 'source' => $e['source']], Repository::queryOpenEvents($pdo)),
        ]], 200, 30);
    } catch (\Throwable) {
        $c = Cache::read('latest');
        Api::send(['meta' => Api::meta(), 'data' => $base + ['database' => 'UNAVAILABLE', 'overall' => $c ? 'STALE' : 'UNAVAILABLE',
            'cache_written_at' => $c['written_at'] ?? null, 'sources' => []]], 200, 30);
    }
}
