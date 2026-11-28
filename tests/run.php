<?php
// OceanLab MX · Pruebas sin dependencias externas. Ejecutar: php tests/run.php
// Las de integración usan MySQL/MariaDB real y solo corren con OCEANLAB_TEST_DB_NAME
// (la base indicada se BORRA y se recrea). No hacen solicitudes de red: usan fixtures reales.
declare(strict_types=1);

namespace OceanLab;

require_once __DIR__ . '/../public/api/oceanlab/lib/bootstrap.php';

$tests = [];
$skipped = [];
function test(string $name, callable $fn, bool $skip = false): void
{
    global $tests, $skipped;
    $skip ? $skipped[] = $name : $tests[$name] = $fn;
}
function ok(bool $cond, string $msg = ''): void
{
    if (!$cond) {
        throw new \AssertionError($msg ?: 'aserción fallida');
    }
}
function eq(mixed $a, mixed $b, string $msg = ''): void
{
    if ($a !== $b) {
        throw new \AssertionError(($msg ? "$msg: " : '') . 'esperado ' . var_export($b, true) . ', obtenido ' . var_export($a, true));
    }
}
function fx(string $n): string
{
    return (string) file_get_contents(__DIR__ . "/fixtures/$n");
}
function utc(string $s): \DateTimeImmutable
{
    return new \DateTimeImmutable($s, new \DateTimeZone('UTC'));
}

$FIXTURE_NOW = utc('2026-11-28T06:50:00');
// Las respuestas reales guardadas en fixtures/ se pidieron para estas 5 estaciones, en este orden.
const FIXTURE_CODES = ['ensenada', 'los-cabos', 'manzanillo', 'acapulco', 'golfo-tehuantepec'];
$STATIONS = array_values(array_map(static fn ($c) => Catalog::station($c), FIXTURE_CODES));

// ======================= Unitarias =======================

test('conversión de unidades', function () {
    eq(Normalize::toCanonical(3.6, 'km/h', 'm/s'), ['value' => 1.0, 'transform' => 'km/h ÷ 3.6 → m/s']);
    eq(Normalize::toCanonical(10, 'kn', 'm/s')['value'], 5.1444);
    eq(Normalize::toCanonical(28.4, '°C', '°C')['value'], 28.4);
    eq(Normalize::toCanonical(1, 'mph', 'm/s'), null, 'unidad desconocida');
    eq(Normalize::toCanonical(1, '°F', '°C'), null);
    eq(Normalize::toCanonical(1, null, '°C'), null);
});

test('plausibilidad física', function () {
    $sst = Catalog::variable('sst');
    eq(Normalize::quality(28, $sst), 'GOOD');
    eq(Normalize::quality(55, $sst), 'BAD');
    eq(Normalize::quality(-3, $sst), 'BAD');
});

test('fechas UTC y ventana de validez', function () {
    $now = utc('2026-11-28T06:50:00');
    eq(Normalize::parseUtcTime('2026-11-28T06:45', $now)?->format('c'), '2026-11-28T06:45:00+00:00');
    eq(Normalize::parseUtcTime('2026-11-28 06:45', $now), null);
    eq(Normalize::parseUtcTime('2026-13-40T06:45', $now), null, 'fecha imposible');
    eq(Normalize::parseUtcTime('2030-01-01T00:00', $now), null, 'demasiado en el futuro');
    eq(Normalize::parseUtcTime('2026-11-20T00:00', $now, 1, 1), null, 'demasiado viejo para current');
    eq(Normalize::parseUtcTime(12345, $now), null);
});

test('coordenadas de la celda del modelo', function () {
    ok(Normalize::coordinatesMatch(31.8, -116.75, 31.79, -116.79));
    ok(!Normalize::coordinatesMatch(31.8, -116.75, 32.5, -116.79));
    ok(!Normalize::coordinatesMatch(31.8, -116.75, null, -116.79));
});

test('catálogo: 10 estaciones virtuales únicas en el Pacífico mexicano, variables con límites', function () {
    $all = Catalog::stations();
    eq(count($all), 10);
    eq(count(array_unique(array_column($all, 'code'))), 10);
    foreach ($all as $s) {
        ok($s['latitude'] > 14 && $s['latitude'] < 33 && $s['longitude'] > -118 && $s['longitude'] < -92, $s['code']);
        eq($s['station_type'], 'virtual');
    }
    foreach (Catalog::variables() as $v) {
        ok($v['physical_min'] < $v['physical_max'], $v['code']);
        ok(Catalog::source($v['source']) !== null, $v['code']);
    }
});

test('URL multi-punto con los nombres exactos de las variables', function () use ($STATIONS) {
    $u = parse_url(OpenMeteo::buildUrl('open-meteo-weather', $STATIONS, 'current'));
    parse_str($u['query'], $q);
    eq($u['host'], 'api.open-meteo.com');
    eq(count(explode(',', $q['latitude'])), 5);
    eq($q['wind_speed_unit'], 'ms');
    ok(str_contains($q['current'], 'pressure_msl'));
    $m = parse_url(OpenMeteo::buildUrl('open-meteo-marine', $STATIONS, 'forecast'));
    parse_str($m['query'], $qm);
    eq($qm['forecast_days'], '7');
    ok(str_contains($qm['hourly'], 'ocean_current_velocity'));
});

test('parseCurrent con la respuesta real de Marine', function () use ($STATIONS, $FIXTURE_NOW) {
    $p = OpenMeteo::parseCurrent('open-meteo-marine', json_decode(fx('open-meteo-marine-current.json'), true), $STATIONS, $FIXTURE_NOW);
    eq($p['structural'], []);
    eq($p['received'], 45);
    eq(count($p['records']) + count($p['rejected']), 45);
    $cur = array_values(array_filter($p['records'], fn ($r) => $r['variable'] === 'current_speed'))[0];
    eq($cur['original_unit'], 'km/h');
    ok(abs($cur['value'] - $cur['original_value'] / 3.6) < 1e-3, 'corriente en m/s');
    ok(count(array_filter($p['records'], fn ($r) => $r['data_class'] !== 'MODEL_ANALYSIS')) === 0, 'un modelo nunca es OBSERVED');
});

test('parseCurrent con la respuesta real de Weather', function () use ($STATIONS, $FIXTURE_NOW) {
    $p = OpenMeteo::parseCurrent('open-meteo-weather', json_decode(fx('open-meteo-weather-current.json'), true), $STATIONS, $FIXTURE_NOW);
    eq($p['structural'], []);
    eq($p['received'], 45);
    ok(count(array_filter($p['records'], fn ($r) => $r['quality_flag'] !== 'GOOD')) === 0);
});

test('parseCurrent detecta cambios de formato y valores faltantes', function () use ($STATIONS, $FIXTURE_NOW) {
    $j = json_decode(fx('open-meteo-marine-current.json'), true);
    $j[0]['current_units']['sea_surface_temperature'] = '°F';
    $j[1]['current']['wave_height'] = null;
    $j[2]['latitude'] = 40;
    $j[3]['current']['wave_period'] = '7';
    $p = OpenMeteo::parseCurrent('open-meteo-marine', $j, $STATIONS, $FIXTURE_NOW);
    $why = fn ($st) => implode('|', array_column(array_filter($p['rejected'], fn ($r) => $r['station'] === $st), 'reason'));
    ok(str_contains($why('ensenada'), 'unidad inesperada'));
    ok(str_contains($why('los-cabos'), 'null'));
    ok(str_contains($why('acapulco'), 'no numérico'));
    ok(str_starts_with($p['structural'][0] ?? '', 'manzanillo'));
    eq(count(OpenMeteo::parseCurrent('open-meteo-marine', ['error' => true], $STATIONS, $FIXTURE_NOW)['structural']), 1);
    eq(OpenMeteo::parseCurrent('open-meteo-marine', [], $STATIONS, $FIXTURE_NOW)['records'], []);
});

test('parseForecast guarda solo horas futuras con su horizonte', function () use ($STATIONS) {
    $issued = utc('2026-11-28T06:00:00');
    $p = OpenMeteo::parseForecast('open-meteo-marine', json_decode(fx('open-meteo-marine-forecast-1st.json'), true), [$STATIONS[0]], $issued);
    eq($p['structural'], []);
    ok(count($p['records']) > 0);
    foreach ($p['records'] as $r) {
        ok($r['valid_at'] > $issued && $r['horizon_hours'] >= 1);
    }
    eq(min(array_column($p['records'], 'horizon_hours')), 1);
});

// ---------- Cliente HTTP ----------
$noSleep = static function (int $ms): void {};

test('http: rechaza hosts fuera de la lista y no-HTTPS (anti-SSRF)', function () {
    $r = Http::fetchJson('https://evil.example.com/x');
    ok(!$r['ok'] && str_contains($r['error'], 'Host no permitido'));
    ok(!Http::fetchJson('http://api.open-meteo.com/v1/forecast')['ok']);
    ok(!Http::fetchJson('https://api.open-meteo.com@evil.example.com/')['ok']);
});

test('http: reintenta 5xx con backoff y luego tiene éxito', function () {
    $n = 0;
    $delays = [];
    $r = Http::fetchJson('https://api.open-meteo.com/v1/forecast', [
        'transport' => function () use (&$n) { return ++$n < 3 ? [503, 'x'] : [200, '{"a":1}']; },
        'sleep' => function (int $ms) use (&$delays) { $delays[] = $ms; },
    ]);
    ok($r['ok']);
    eq($r['attempts'], 3);
    eq($delays, [1000, 2000]);
});

test('http: no reintenta 400 y conserva el motivo del proveedor', function () use ($noSleep) {
    $n = 0;
    $r = Http::fetchJson('https://api.open-meteo.com/v1/forecast', [
        'transport' => function () use (&$n) { $n++; return [400, '{"error":true,"reason":"Cannot initialize WeatherVariable"}']; },
        'sleep' => $noSleep,
    ]);
    eq($n, 1);
    ok(str_contains($r['error'], 'Cannot initialize'));
});

test('http: timeout, JSON inválido y respuesta demasiado grande', function () use ($noSleep) {
    $t = Http::fetchJson('https://api.open-meteo.com/v1/forecast', [
        'transport' => function () { throw new \RuntimeException('Timeout de 15 s'); }, 'retries' => 1, 'sleep' => $noSleep,
    ]);
    ok(str_contains($t['error'], 'Timeout'));
    eq($t['attempts'], 2);
    eq(Http::fetchJson('https://api.open-meteo.com/v1/forecast', ['transport' => fn () => [200, '<html>']])['error'], 'JSON inválido');
    ok(str_contains(Http::fetchJson('https://api.open-meteo.com/v1/forecast', ['transport' => fn () => [200, str_repeat('x', 50)], 'max_bytes' => 10])['error'], 'demasiado grande'));
});

// ---------- API ----------

test('frescura: AVAILABLE, STALE y UNAVAILABLE', function () {
    $now = utc('2026-11-28T12:00:00');
    eq(Api::freshness('2026-11-28 11:30:00', 90, $now), 'AVAILABLE');
    eq(Api::freshness('2026-11-28 09:00:00', 90, $now), 'STALE');
    eq(Api::freshness(null, 90, $now), 'UNAVAILABLE');
});

test('buildCurrent: vencido ⇒ HISTORICAL; faltante ⇒ UNAVAILABLE con value null', function () {
    $now = utc('2026-11-28T12:00:00');
    $rows = [['station' => 'acapulco', 'variable' => 'sst', 'source' => 'open-meteo-marine', 'stale_after_minutes' => 90,
        'observed_at' => '2026-11-28 06:00:00', 'ingested_at' => '2026-11-28 06:01:00', 'value' => 30.1, 'original_value' => 30.1,
        'original_unit' => '°C', 'data_class' => 'MODEL_ANALYSIS', 'quality_flag' => 'GOOD', 'transform' => 'identidad', 'source_lat' => 16.79, 'source_lon' => -99.95]];
    $c = Api::buildCurrent('acapulco', $rows, $now);
    $by = array_column($c['values'], null, 'variable');
    eq($by['sst']['availability'], 'STALE');
    eq($by['sst']['data_class'], 'HISTORICAL');
    eq($by['sst']['valid_at'], '2026-11-28T06:00:00Z');
    eq($by['wind_speed']['value'], null);
    eq($by['wind_speed']['data_class'], 'UNAVAILABLE');
    eq(count($c['values']), count(Catalog::variables()));
    eq($c['availability'], 'STALE');
});

test('token del cron: longitud mínima y comparación exacta', function () {
    ok(!Api::tokenOk('abc', 'abc'), 'token corto');
    $t = str_repeat('x', 32);
    ok(Api::tokenOk($t, $t));
    ok(!Api::tokenOk(str_repeat('y', 32), $t));
    ok(!Api::tokenOk(null, $t));
    ok(!Api::tokenOk($t, null));
});

test('validación de parámetros', function () {
    $fb = utc('2000-01-01');
    eq(Api::dateParam(null, $fb), $fb);
    eq(Api::dateParam('2026-11-27', $fb)?->format('c'), '2026-11-27T00:00:00+00:00');
    eq(Api::dateParam('2026-11-27T10:30Z', $fb)?->format('c'), '2026-11-27T10:30:00+00:00');
    eq(Api::dateParam("2026-11-27' OR 1=1", $fb), null);
    eq(Api::dateParam('2026-02-31', $fb), null);
    eq(Api::intParam('50', 500, 1, 2000), 50);
    eq(Api::intParam('-1', 500, 1, 2000), null);
    eq(Api::intParam('99999', 500, 1, 2000), null);
});

test('caché: escritura atómica y nombres seguros', function () {
    $dir = sys_get_temp_dir() . '/olc-' . bin2hex(random_bytes(3));
    set_config(['cache_dir' => $dir] + config());
    ok(Cache::write('latest', ['a' => 1]));
    eq(Cache::read('latest'), ['a' => 1]);
    eq(glob("$dir/*.tmp"), [], 'sin temporales');
    $threw = false;
    try { Cache::write('../x', 1); } catch (\InvalidArgumentException) { $threw = true; }
    ok($threw);
});

// ======================= Integración (MySQL/MariaDB) =======================

$DB = getenv('OCEANLAB_TEST_DB_NAME') ?: null;
$skipDb = $DB === null || !getenv('OCEANLAB_DB_HOST');
$pdo = null;

$fake = static function (array $fail = []) {
    return static function (string $url) use ($fail): array {
        $host = parse_url($url, PHP_URL_HOST);
        if (in_array($host, $fail, true)) {
            return [503, '{"error":true,"reason":"down"}'];
        }
        $marine = str_starts_with($host, 'marine');
        if (str_contains($url, 'hourly=')) {
            if (!$marine) {
                return [200, '[]'];
            }
            // Corrida sintética de 5 puntos con el formato real: la respuesta real de Ensenada,
            // con las coordenadas de cada estación (solo para probar persistencia, nunca para publicar).
            $one = json_decode(fx('open-meteo-marine-forecast-1st.json'), true);
            $locs = [];
            foreach (Catalog::stations() as $s) {
                $locs[] = ['latitude' => $s['latitude'], 'longitude' => $s['longitude']] + $one;
            }
            return [200, json_encode($locs)];
        }
        // Respuesta multi-punto con el formato real: se reutilizan las 5 ubicaciones reales guardadas,
        // con las coordenadas de cada estación pedida (solo para probar persistencia).
        $real = json_decode(fx($marine ? 'open-meteo-marine-current.json' : 'open-meteo-weather-current.json'), true);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $lats = explode(',', $q['latitude']);
        $lons = explode(',', $q['longitude']);
        $locs = [];
        foreach ($lats as $i => $lat) {
            $locs[] = ['latitude' => (float) $lat, 'longitude' => (float) $lons[$i]] + $real[$i % count($real)];
        }
        return [200, json_encode($locs)];
    };
};
$count = static function (string $sql) use (&$pdo): int { return (int) $pdo->query($sql)->fetchColumn(); };

if (!$skipDb) {
    $admin = new \PDO('mysql:host=' . getenv('OCEANLAB_DB_HOST') . ';charset=utf8mb4', (string) getenv('OCEANLAB_DB_USER'), (string) getenv('OCEANLAB_DB_PASSWORD'),
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $admin->exec("DROP DATABASE IF EXISTS `$DB`; CREATE DATABASE `$DB` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; USE `$DB`;");
    foreach (glob(__DIR__ . '/../database/migrations/*.sql') as $f) {
        $admin->exec((string) file_get_contents($f));
    }
    set_config(['db_host' => getenv('OCEANLAB_DB_HOST'), 'db_port' => 3306, 'db_user' => getenv('OCEANLAB_DB_USER'),
        'db_password' => (string) getenv('OCEANLAB_DB_PASSWORD'), 'db_name' => $DB, 'cron_token' => null,
        'cache_dir' => sys_get_temp_dir() . '/olc-int-' . bin2hex(random_bytes(3))]);
    Db::reset();
    $pdo = Db::pdo();
}

test('integración: current persiste, deduplica y escribe caché', function () use (&$pdo, $fake, $count) {
    $o = Ingest::runJob($pdo, 'current', ['force' => true, 'http' => ['transport' => $fake()]]);
    eq(array_column($o['sources'], 'status'), ['ok', 'ok']);
    eq($count('SELECT COUNT(*) FROM observations'), 18 * count(Catalog::stations()));
    $o2 = Ingest::runJob($pdo, 'current', ['force' => true, 'http' => ['transport' => $fake()]]);
    eq(array_column($o2['sources'], 'inserted'), [0, 0], 'mismos datos ⇒ sin duplicados');
    eq(count(Cache::read('latest')['rows']), 18 * count(Catalog::stations()));
}, $skipDb);

test('integración: sin descargas redundantes dentro del intervalo', function () use (&$pdo, $fake) {
    $o = Ingest::runJob($pdo, 'current', ['http' => ['transport' => $fake()]]);
    eq(array_column($o['sources'], 'status'), ['skipped', 'skipped']);
}, $skipDb);

test('integración: una fuente caída no detiene la otra; evento único que se resuelve', function () use (&$pdo, $fake, $count) {
    $opts = ['force' => true, 'http' => ['transport' => $fake(['marine-api.open-meteo.com']), 'retries' => 1, 'sleep' => fn () => null]];
    $o = Ingest::runJob($pdo, 'current', $opts);
    eq($o['sources'][0]['status'], 'failed');
    eq($o['sources'][1]['status'], 'ok');
    Ingest::runJob($pdo, 'current', $opts);
    eq($count("SELECT COUNT(*) FROM quality_events WHERE event_type='source_unavailable' AND resolved_at IS NULL"), 1, 'deduplicado');
    Ingest::runJob($pdo, 'current', ['force' => true, 'http' => ['transport' => $fake()]]);
    eq($count("SELECT COUNT(*) FROM quality_events WHERE event_type='source_unavailable' AND resolved_at IS NULL"), 0, 'resuelto');
    ok($count("SELECT COUNT(*) FROM ingestion_runs WHERE status='failed'") >= 2);
    ok($count('SELECT COUNT(*) FROM ingestion_runs WHERE duration_ms IS NULL') === 0, 'toda ejecución registra su duración');
}, $skipDb);

test('integración: bloqueo contra ejecuciones simultáneas', function () use (&$pdo, $fake) {
    $other = new \PDO('mysql:host=' . getenv('OCEANLAB_DB_HOST') . ';dbname=' . getenv('OCEANLAB_TEST_DB_NAME'), (string) getenv('OCEANLAB_DB_USER'), (string) getenv('OCEANLAB_DB_PASSWORD'));
    $other->query("SELECT GET_LOCK('oceanlab:current', 0)");
    $o = Ingest::runJob($pdo, 'current', ['force' => true, 'http' => ['transport' => $fake()]]);
    ok($o['locked']);
    eq($o['sources'], []);
    $other->query("SELECT RELEASE_LOCK('oceanlab:current')");
}, $skipDb);

test('integración: pronóstico se guarda, se consulta y respuestas vacías no inventan datos', function () use (&$pdo, $fake, $count) {
    $o = Ingest::runJob($pdo, 'forecast', ['force' => true, 'http' => ['transport' => $fake()]]);
    ok($o['sources'][0]['inserted'] > 0);
    eq($o['sources'][1]['inserted'], 0);
    eq($o['sources'][1]['status'], 'failed');
    $rows = Repository::queryForecast($pdo, 'ensenada', 'wave_height');
    ok(count($rows) > 0);
    foreach ($rows as $r) {
        ok(strtotime($r['valid_at'] . ' UTC') >= time() - 3600);
    }
}, $skipDb);

test('integración: consultas parametrizadas y límites', function () use (&$pdo) {
    eq(count(Repository::queryLatest($pdo, 'acapulco')), 18);
    ok(count(Repository::queryHistory($pdo, 'acapulco', 'sst', utc('2026-11-27'), utc('2026-11-29'), 5, 0)) <= 5);
    eq(Repository::queryLatest($pdo, "acapulco' OR '1'='1"), []);
}, $skipDb);

test('integración: EXPLAIN del historial usa el índice compuesto', function () use (&$pdo) {
    // Con 90 filas el optimizador elige cualquier índice: se llena la base DESECHABLE con ~86 000 filas de relleno.
    $rows = [];
    $t0 = utc('2026-10-01');
    for ($st = 1; $st <= 5; $st++) {
        for ($v = 1; $v <= 18; $v++) {
            for ($k = 0; $k < 960; $k++) {
                $rows[] = [$st, 1, $v, sql_date($t0->modify('+' . ($k * 15) . ' minutes')), '2026-11-28 00:00:00', 0, 0, 'm', 'MODEL_ANALYSIS', 'GOOD', 'prueba'];
            }
        }
    }
    foreach (array_chunk($rows, 2000) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?,?,?)'));
        $pdo->prepare("INSERT IGNORE INTO observations (station_id,source_id,variable_id,observed_at,ingested_at,value,original_value,original_unit,data_class,quality_flag,transform) VALUES $ph")
            ->execute(array_merge(...$chunk));
    }
    $pdo->query('ANALYZE TABLE observations')->fetchAll();
    $e = $pdo->query("EXPLAIN SELECT observed_at, value FROM observations WHERE station_id = 1 AND variable_id = 1 AND observed_at BETWEEN '2026-10-01' AND '2026-10-05' ORDER BY observed_at")->fetch();
    ok(in_array($e['key'], ['ix_obs_station_var_time', 'uq_obs'], true), 'índice usado: ' . $e['key']);
}, $skipDb);

test('integración: mantenimiento resume, verifica contra persistencia y respeta la retención', function () use (&$pdo, $count) {
    $now = utc('2026-11-28T03:00:00');
    $ids = Repository::loadIds($pdo);
    $st = (int) $ids['station']['manzanillo'];
    $src = (int) $ids['source']['open-meteo-marine'];
    $var = (int) $ids['variable']['sst'];
    $pdo->exec("DELETE FROM observations WHERE station_id = $st AND variable_id = $var");
    $pdo->exec("DELETE FROM forecasts WHERE station_id = $st AND variable_id = $var");
    $ins = $pdo->prepare("INSERT INTO observations (station_id,source_id,variable_id,observed_at,ingested_at,value,original_value,original_unit,data_class,quality_flag,transform)
                          VALUES (?,?,?,?,?,?,?,'°C','MODEL_ANALYSIS','GOOD','prueba')");
    // Día 27: 00:00 → 20 °C, 06:00 → 22 °C, 06:15 → 22.5 °C (tres valores conocidos).
    foreach ([['2026-11-27 00:00:00', 20.0], ['2026-11-27 06:00:00', 22.0], ['2026-11-27 06:15:00', 22.5]] as [$t, $v]) {
        $ins->execute([$st, $src, $var, $t, '2026-11-27 07:00:00', $v, $v]);
    }
    // Un dato viejo de 15 min (fuera del detalle de 90 días) y uno en hora en punto: solo debe borrarse el primero.
    $ins->execute([$st, $src, $var, '2026-07-01 10:15:00', '2026-07-01 11:00:00', 25.0, 25.0]);
    $ins->execute([$st, $src, $var, '2026-07-01 10:00:00', '2026-07-01 11:00:00', 25.0, 25.0]);
    // Pronóstico emitido a las 00:00 para las 06:00 (h = 6) con valor 23: error 1; persistencia (20) error 2 ⇒ skill 0.5.
    $pdo->prepare("INSERT INTO forecasts (station_id,source_id,variable_id,issued_at,valid_at,horizon_hours,value,forecast_type,ingested_at)
                   VALUES (?,?,?,'2026-11-27 00:00:00','2026-11-27 06:00:00',6,23.0,'FORECAST','2026-11-27 00:05:00')")->execute([$st, $src, $var]);
    $r = Maintenance::run($pdo, $now);
    ok(!$r['locked']);
    $d = $pdo->query("SELECT n, min_value, max_value, mean_value FROM daily_summaries WHERE station_id = $st AND variable_id = $var AND day = '2026-11-27'")->fetch();
    eq((int) $d['n'], 3);
    eq((float) $d['min_value'], 20.0);
    eq((float) $d['max_value'], 22.5);
    eq(round((float) $d['mean_value'], 4), 21.5);
    $v = array_values(array_filter($r['verification'], fn ($x) => $x['variable'] === 'sst' && $x['horizon_hours'] === 6));
    eq(count($v), 1);
    eq($v[0]['mae'], 1.0);
    eq($v[0]['bias'], 1.0);
    eq($v[0]['mae_persistence'], 2.0);
    eq($v[0]['skill_vs_persistence'], 0.5);
    eq($count("SELECT COUNT(*) FROM observations WHERE station_id = $st AND observed_at = '2026-07-01 10:15:00'"), 0, 'detalle viejo reducido a horario');
    eq($count("SELECT COUNT(*) FROM observations WHERE station_id = $st AND observed_at = '2026-07-01 10:00:00'"), 1, 'hora en punto conservada');
    eq($r['report'], '2026-11-27');
    $rep = Cache::read('report-2026-11-27');
    ok(is_array($rep) && $rep['report_date'] === '2026-11-27');
    eq($count("SELECT COUNT(*) FROM scientific_reports WHERE report_date = '2026-11-27'"), 1);
    Maintenance::run($pdo, $now);
    eq($count("SELECT COUNT(*) FROM scientific_reports WHERE report_date = '2026-11-27'"), 1, 'idempotente');
}, $skipDb);

// ======================= Ejecución =======================

$pass = $fail = 0;
foreach ($tests as $name => $fn) {
    try {
        $fn();
        $pass++;
        echo "ok   - $name\n";
    } catch (\Throwable $e) {
        $fail++;
        echo "FAIL - $name\n       " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}
foreach ($skipped as $name) {
    echo "skip - $name (sin OCEANLAB_TEST_DB_NAME)\n";
}
printf("\n%d pruebas · %d aprobadas · %d fallidas · %d omitidas\n", $pass + $fail + count($skipped), $pass, $fail, count($skipped));
exit($fail > 0 ? 1 : 0);
