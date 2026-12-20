<?php

declare(strict_types=1);

namespace Ebsis\Core\Support;

/**
 * RFC 4180 uyumlu CSV kacis ve CSV/Excel formul enjeksiyonu (DDE) korumasi.
 */
final class CsvSanitizer
{
    /** @var string[] */
    private const FORMULA_TRIGGERS = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * Sayisal olmayan metin hucrelerinde formul tetikleyici karakterleri etkisizlestirir.
     */
    public static function neutralizeFormula(string $value, bool $isNumericColumn = false): string
    {
        if ($value === '' || $isNumericColumn) {
            return $value;
        }

        $firstChar = $value[0];
        if (in_array($firstChar, self::FORMULA_TRIGGERS, true)) {
            return "'" . $value;
        }

        return $value;
    }

    public static function escapeField(string $value, string $delimiter = ','): string
    {
        $needsQuotes = str_contains($value, $delimiter)
            || str_contains($value, '"')
            || str_contains($value, "\n")
            || str_contains($value, "\r");

        if (!$needsQuotes) {
            return $value;
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }

    /**
     * Baslik satirini istege bagli formul enjeksiyonu korumasiyla kodlar.
     *
     * @param array<int, string> $headers
     */
    public static function encodeHeaderRow(
        array $headers,
        string $delimiter = ',',
        bool $protectFormulas = true,
    ): string {
        return self::encodeRow($headers, $delimiter, [], $protectFormulas);
    }

    /**
     * @param array<int, string> $fields
     * @param array<int, bool>   $numericFlags
     */
    public static function encodeRow(
        array $fields,
        string $delimiter = ',',
        array $numericFlags = [],
        bool $protectFormulas = true,
    ): string {
        $encoded = [];
        foreach ($fields as $index => $field) {
            $value = str_replace(["\r\n", "\r", "\n"], ' ', $field);
            if ($protectFormulas) {
                $isNumeric = $numericFlags[$index] ?? false;
                $value = self::neutralizeFormula($value, $isNumeric);
            }
            $encoded[] = self::escapeField($value, $delimiter);
        }

        return implode($delimiter, $encoded);
    }
}
