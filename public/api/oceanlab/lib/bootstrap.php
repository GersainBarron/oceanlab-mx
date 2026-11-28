<?php
// OceanLab MX · Arranque del backend PHP (PHP ≥ 8.1, probado con 8.3).
// Este directorio está bloqueado para la web por .htaccess; además cada archivo
// solo define funciones y clases, así que pedirlo directamente no ejecuta nada.
declare(strict_types=1);

namespace OceanLab;

const LIB = __DIR__;
date_default_timezone_set('UTC');

require_once LIB . '/Catalog.php';
require_once LIB . '/Normalize.php';
require_once LIB . '/Http.php';
require_once LIB . '/OpenMeteo.php';
require_once LIB . '/Db.php';
require_once LIB . '/Repository.php';
require_once LIB . '/Cache.php';
require_once LIB . '/Ingest.php';
require_once LIB . '/Maintenance.php';
require_once LIB . '/Api.php';

/**
 * Configuración privada. Se busca, en orden:
 *  1. El archivo indicado en la variable de entorno OCEANLAB_CONFIG.
 *  2. oceanlab-config.php en la carpeta PADRE de la raíz pública (fuera de la web y del despliegue).
 *  3. oceanlab-config.php en la carpeta personal ($HOME).
 *  4. Variables de entorno OCEANLAB_DB_* y OCEANLAB_CRON_TOKEN.
 * Nunca se guarda en el repositorio. Plantilla: config/oceanlab-config.example.php
 */
final class Config
{
    public static ?array $cfg = null;
}

function config(): array
{
    if (Config::$cfg !== null) {
        return Config::$cfg;
    }
    $candidates = array_filter([
        getenv('OCEANLAB_CONFIG') ?: null,
        !empty($_SERVER['DOCUMENT_ROOT']) ? dirname((string) $_SERVER['DOCUMENT_ROOT']) . '/oceanlab-config.php' : null,
        // En CLI (cron) no hay DOCUMENT_ROOT: lib/ está en public_html/api/oceanlab/lib, así que
        // la carpeta que contiene public_html está cuatro niveles arriba.
        dirname(__DIR__, 4) . '/oceanlab-config.php',
        getenv('HOME') ? rtrim((string) getenv('HOME'), '/') . '/oceanlab-config.php' : null,
    ]);
    $file = [];
    foreach ($candidates as $path) {
        if (is_file($path) && is_readable($path)) {
            $loaded = require $path;
            if (is_array($loaded)) {
                $file = $loaded;
                break;
            }
        }
    }
    $env = static fn (string $k) => (getenv($k) !== false && getenv($k) !== '') ? (string) getenv($k) : null;
    return Config::$cfg = [
        'db_host' => $file['db_host'] ?? $env('OCEANLAB_DB_HOST'),
        'db_port' => (int) ($file['db_port'] ?? $env('OCEANLAB_DB_PORT') ?? 3306),
        'db_user' => $file['db_user'] ?? $env('OCEANLAB_DB_USER'),
        'db_password' => $file['db_password'] ?? $env('OCEANLAB_DB_PASSWORD') ?? '',
        'db_name' => $file['db_name'] ?? $env('OCEANLAB_DB_NAME'),
        'cron_token' => $file['cron_token'] ?? $env('OCEANLAB_CRON_TOKEN'),
        'cache_dir' => $file['cache_dir'] ?? $env('OCEANLAB_CACHE_DIR') ?? default_cache_dir(),
        // Origen permitido para CORS (p. ej. 'https://tu-dominio.com'). null = solo mismo origen.
        'cors_origin' => $file['cors_origin'] ?? $env('OCEANLAB_CORS_ORIGIN'),
        // User-Agent que se envía a las fuentes de datos; identifica tu instalación.
        'user_agent' => $file['user_agent'] ?? $env('OCEANLAB_USER_AGENT') ?? 'OceanLabMX/1.0 (+https://github.com/GersainBarron/oceanlab-mx)',
    ];
}

/** Solo para pruebas: reemplaza la configuración. */
function set_config(array $cfg): void
{
    Config::$cfg = $cfg;
}

function default_cache_dir(): string
{
    // La web y el cron (CLI, sin DOCUMENT_ROOT) deben usar la MISMA carpeta: la que contiene public_html.
    $parents = array_filter([
        !empty($_SERVER['DOCUMENT_ROOT']) ? dirname((string) $_SERVER['DOCUMENT_ROOT']) : null,
        dirname(__DIR__, 4), // lib/ está en public_html/api/oceanlab/lib
    ]);
    foreach ($parents as $parent) {
        $outside = $parent . '/oceanlab-cache';
        if ((is_dir($outside) && is_writable($outside)) || (!is_dir($outside) && is_writable($parent))) {
            return $outside;
        }
    }
    return rtrim(sys_get_temp_dir(), '/') . '/oceanlab-cache';
}

function now(): \DateTimeImmutable
{
    return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
}

function sql_date(\DateTimeImmutable $d, bool $ms = false): string
{
    return $d->setTimezone(new \DateTimeZone('UTC'))->format($ms ? 'Y-m-d H:i:s.v' : 'Y-m-d H:i:s');
}

function iso(?string $sqlUtc): ?string
{
    if ($sqlUtc === null || $sqlUtc === '') {
        return null;
    }
    $d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr($sqlUtc, 0, 19), new \DateTimeZone('UTC'));
    return $d ? $d->format('Y-m-d\TH:i:s\Z') : null;
}
