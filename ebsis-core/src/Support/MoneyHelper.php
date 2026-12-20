<?php

declare(strict_types=1);

namespace Ebsis\Core\Support;

/**
 * ETBIS ondalik ve para tutari yardimcilari.
 * ETBIS kurali: ondalik ayraci nokta (.) olmalidir, binlik ayraci/virgul kullanilmaz.
 */
final class MoneyHelper
{
    public static function formatDecimal(float|int|string $value, int $decimals = 2): string
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if (self::hasCommaDecimal($trimmed)) {
                throw new \InvalidArgumentException(
                    sprintf('ETBIS tutarinda virgul kullanilamaz: "%s"', $trimmed)
                );
            }
            if (!is_numeric($trimmed)) {
                throw new \InvalidArgumentException(
                    sprintf('Gecersiz sayisal tutar: "%s"', $trimmed)
                );
            }
            $numeric = (float) $trimmed;
        } else {
            $numeric = (float) $value;
        }

        return number_format(self::roundCurrency($numeric, $decimals), $decimals, '.', '');
    }

    public static function roundCurrency(float $value, int $decimals = 2): float
    {
        return round($value, $decimals);
    }

    public static function hasCommaDecimal(string $raw): bool
    {
        return str_contains(trim($raw), ',');
    }

    public static function isValidStrictDecimal(string $raw): bool
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || self::hasCommaDecimal($trimmed)) {
            return false;
        }

        return preg_match('/^-?\d+(\.\d+)?$/', $trimmed) === 1;
    }

    public static function parseStrictDecimal(string $raw): float
    {
        if (!self::isValidStrictDecimal($raw)) {
            throw new \InvalidArgumentException(
                sprintf('Gecersiz ETBIS ondalik bicimi (nokta ayraci beklenir): "%s"', $raw)
            );
        }

        return (float) trim($raw);
    }
}
