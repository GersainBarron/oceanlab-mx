<?php
// OceanLab MX · Catálogo de fuentes, variables y estaciones.
// La única fuente de verdad es catalog.json (también lo usa la página Astro).
declare(strict_types=1);

namespace OceanLab;

final class Catalog
{
    private static ?array $data = null;

    public static function data(): array
    {
        if (self::$data === null) {
            $raw = file_get_contents(LIB . '/catalog.json');
            self::$data = json_decode((string) $raw, true, 32, JSON_THROW_ON_ERROR);
        }
        return self::$data;
    }

    public static function contractVersion(): string
    {
        return self::data()['contract_version'];
    }

    /** @return array<int, array<string, mixed>> */
    public static function sources(): array
    {
        return self::data()['sources'];
    }

    /** @return array<int, array<string, mixed>> */
    public static function variables(): array
    {
        return self::data()['variables'];
    }

    /** @return array<int, array<string, mixed>> */
    public static function stations(): array
    {
        return self::data()['stations'];
    }

    public static function source(string $code): ?array
    {
        foreach (self::sources() as $s) {
            if ($s['code'] === $code) {
                return $s;
            }
        }
        return null;
    }

    public static function station(string $code): ?array
    {
        foreach (self::stations() as $s) {
            if ($s['code'] === $code) {
                return $s;
            }
        }
        return null;
    }

    public static function variable(string $code): ?array
    {
        foreach (self::variables() as $v) {
            if ($v['code'] === $code) {
                return $v;
            }
        }
        return null;
    }

    public static function variableByParam(string $source, string $param): ?array
    {
        foreach (self::variables() as $v) {
            if ($v['source'] === $source && $v['api_param'] === $param) {
                return $v;
            }
        }
        return null;
    }

    /** @return string[] */
    public static function paramsFor(string $source): array
    {
        $out = [];
        foreach (self::variables() as $v) {
            if ($v['source'] === $source) {
                $out[] = $v['api_param'];
            }
        }
        return $out;
    }
}
