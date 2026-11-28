<?php
// OceanLab MX · Punto de entrada del cron.
//  CLI (preferido):  php /ruta/a/public_html/api/oceanlab/cron.php current|forecast|maintenance [--force]
//  HTTP (alternativa): POST /api/oceanlab/cron.php?job=current con «Authorization: Bearer <cron_token>»
// Sin token válido responde 404 para no revelar la ruta.
declare(strict_types=1);

namespace OceanLab;

require_once __DIR__ . '/lib/bootstrap.php';

if (PHP_SAPI === 'cli') {
    $job = $argv[1] ?? '';
    if (!isset(Ingest::JOBS[$job]) && $job !== 'maintenance') {
        fwrite(STDERR, "Uso: php cron.php current|forecast|maintenance [--force]\n");
        exit(2);
    }
    $pdo = Db::pdo();
    if ($pdo === null) {
        fwrite(STDERR, "Falta la configuración de base de datos (oceanlab-config.php)\n");
        exit(1);
    }
    if ($job === 'maintenance') {
        echo json_encode(Maintenance::run($pdo), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    $out = Ingest::runJob($pdo, $job, ['force' => in_array('--force', $argv, true)]);
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit(in_array('failed', array_column($out['sources'], 'status'), true) ? 1 : 0);
}

// ---- HTTP ----
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$given = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : null;
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !Api::tokenOk($given, config()['cron_token'] ?? null)) {
    Api::error(404, 'NOT_FOUND', 'No encontrado.');
    exit;
}
$job = (string) ($_GET['job'] ?? '');
if (!isset(Ingest::JOBS[$job]) && $job !== 'maintenance') {
    Api::error(400, 'BAD_PARAMETER', 'job debe ser current, forecast o maintenance.');
    exit;
}
ignore_user_abort(true);
set_time_limit(300);
try {
    $pdo = Db::pdo();
    if ($pdo === null) {
        Api::error(503, 'UNAVAILABLE', 'Base de datos no configurada.');
        exit;
    }
    Api::send(['meta' => Api::meta(), 'data' => $job === 'maintenance' ? Maintenance::run($pdo) : Ingest::runJob($pdo, $job)], 200, 0);
} catch (\Throwable $e) {
    error_log('[oceanlab] cron: ' . $e->getMessage());
    Api::error(500, 'INGEST_FAILED', 'La ingestión falló; revisa ingestion_runs.');
}
