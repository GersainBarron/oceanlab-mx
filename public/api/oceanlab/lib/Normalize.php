<?php
// OceanLab MX · Normalización de unidades y validación de registros.
declare(strict_types=1);

namespace OceanLab;

final class Normalize
{
    /** Conversión de la unidad original a la canónica: [factor, método]. */
    private const UNIT_RULES = [
        'm/s' => ['m/s' => [1.0, 'identidad'], 'km/h' => [1 / 3.6, 'km/h ÷ 3.6 → m/s'], 'kn' => [0.514444, 'kn × 0.514444 → m/s']],
        '°C' => ['°C' => [1.0, 'identidad']],
        'm' => ['m' => [1.0, 'identidad']],
        's' => ['s' => [1.0, 'identidad']],
        '°' => ['°' => [1.0, 'identidad']],
        '%' => ['%' => [1.0, 'identidad']],
        'hPa' => ['hPa' => [1.0, 'identidad']],
        'mm' => ['mm' => [1.0, 'identidad']],
        'W/m²' => ['W/m²' => [1.0, 'identidad']],
    ];

    /** @return array{value: float, transform: string}|null  null si la unidad es desconocida (posible cambio de formato). */
    public static function toCanonical(float $value, ?string $originalUnit, string $canonicalUnit): ?array
    {
        $rule = self::UNIT_RULES[$canonicalUnit][$originalUnit ?? ''] ?? null;
        if ($rule === null) {
            return null;
        }
        // Redondeo a 4 decimales para no inventar precisión por la conversión.
        return ['value' => round($value * $rule[0], 4), 'transform' => $rule[1]];
    }

    /** Plausibilidad física. Fuera de rango ⇒ BAD (se guarda marcado y se informa). No son umbrales de peligro. */
    public static function quality(float $value, array $variable): string
    {
        return ($value < $variable['physical_min'] || $value > $variable['physical_max']) ? 'BAD' : 'GOOD';
    }

    /** Hora ISO 8601 sin zona (Open-Meteo con utc_offset_seconds = 0) dentro de una ventana razonable. */
    public static function parseUtcTime(mixed $iso, \DateTimeImmutable $now, int $maxPastDays = 400, int $maxFutureDays = 20): ?\DateTimeImmutable
    {
        if (!is_string($iso) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $iso)) {
            return null;
        }
        $fmt = strlen($iso) === 16 ? '!Y-m-d\TH:i' : '!Y-m-d\TH:i:s';
        $d = \DateTimeImmutable::createFromFormat($fmt, $iso, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if ($d === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }
        $diffDays = ($d->getTimestamp() - $now->getTimestamp()) / 86400;
        if ($diffDays < -$maxPastDays || $diffDays > $maxFutureDays) {
            return null;
        }
        return $d;
    }

    /** La celda que devuelve el modelo debe estar cerca de la estación pedida. */
    public static function coordinatesMatch(float $reqLat, float $reqLon, mixed $gotLat, mixed $gotLon, float $tolDeg = 0.3): bool
    {
        if (!is_numeric($gotLat) || !is_numeric($gotLon)) {
            return false;
        }
        return abs($reqLat - (float) $gotLat) <= $tolDeg && abs($reqLon - (float) $gotLon) <= $tolDeg;
    }
}
