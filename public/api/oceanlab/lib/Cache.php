<?php
// OceanLab MX · Caché JSON con escritura atómica (temporal + rename). Sirve el último estado
// conocido si MySQL no responde. Vive fuera de la carpeta pública cuando es posible.
declare(strict_types=1);

namespace OceanLab;

final class Cache
{
    private static function path(string $name): string
    {
        if (!preg_match('/^[a-z0-9-]+$/', $name)) {
            throw new \InvalidArgumentException('Nombre de caché inválido');
        }
        return rtrim((string) config()['cache_dir'], '/') . "/$name.json";
    }

    public static function write(string $name, mixed $data): bool
    {
        $target = self::path($name);
        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = $target . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
            return false;
        }
        return @rename($tmp, $target); // atómico dentro del mismo sistema de archivos
    }

    public static function read(string $name): mixed
    {
        $p = self::path($name);
        if (!is_file($p)) {
            return null;
        }
        $d = json_decode((string) @file_get_contents($p), true);
        return is_array($d) ? $d : null;
    }
}
