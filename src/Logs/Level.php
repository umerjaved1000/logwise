<?php

namespace Logwise\Logs;

final class Level
{
    public const MAP = [
        'debug' => 100,
        'info' => 200,
        'notice' => 250,
        'warning' => 300,
        'error' => 400,
        'critical' => 500,
        'alert' => 550,
        'emergency' => 600,
    ];

    public static function names(): array
    {
        return array_keys(self::MAP);
    }

    public static function value(?string $name): int
    {
        return self::MAP[strtolower((string) $name)] ?? 0;
    }

    public static function normalize(?string $name): string
    {
        $name = strtolower(trim((string) $name));

        return match ($name) {
            'warn' => 'warning',
            'err' => 'error',
            'crit' => 'critical',
            'fatal' => 'critical',
            default => array_key_exists($name, self::MAP) ? $name : 'info',
        };
    }

    public static function atLeast(string $level, ?string $min): bool
    {
        return $min === null || self::value($level) >= self::value($min);
    }
}
