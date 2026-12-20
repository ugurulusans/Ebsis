<?php

declare(strict_types=1);

namespace Ebsis\Core\Support;

final class SemVer
{
    public static function isValid(string $version): bool
    {
        $normalized = ltrim(trim($version), 'vV');

        return preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?(\+[0-9A-Za-z.-]+)?$/', $normalized) === 1;
    }

    public static function normalize(string $version): string
    {
        $normalized = ltrim(trim($version), 'vV');
        $plusPos = strpos($normalized, '+');
        if ($plusPos !== false) {
            $normalized = substr($normalized, 0, $plusPos);
        }

        return $normalized;
    }

    public static function compare(string $a, string $b): int
    {
        return version_compare(self::normalize($a), self::normalize($b));
    }

    public static function isGreaterThan(string $candidate, string $current): bool
    {
        return self::compare($candidate, $current) > 0;
    }

    public static function satisfiesMin(string $current, string $minimum): bool
    {
        return self::compare($current, $minimum) >= 0;
    }
}
