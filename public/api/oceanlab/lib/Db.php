<?php
// OceanLab MX · Conexión PDO a MySQL/MariaDB. Credenciales solo desde la configuración privada.
declare(strict_types=1);

namespace OceanLab;

final class Db
{
    private static ?\PDO $pdo = null;

    /** Devuelve null si la base de datos no está configurada. Lanza \PDOException si no responde. */
    public static function pdo(): ?\PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $c = config();
        if (empty($c['db_host']) || empty($c['db_user']) || empty($c['db_name'])) {
            return null;
        }
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['db_host'], $c['db_port'], $c['db_name']);
        $pdo = new \PDO($dsn, (string) $c['db_user'], (string) $c['db_password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::ATTR_TIMEOUT => 5,
        ]);
        $pdo->exec("SET time_zone = '+00:00'"); // todo en UTC
        return self::$pdo = $pdo;
    }

    public static function reset(): void
    {
        self::$pdo = null;
    }
}
