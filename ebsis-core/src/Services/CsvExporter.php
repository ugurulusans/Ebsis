<?php

declare(strict_types=1);

namespace Ebsis\Core\Services;

use Ebsis\Core\Schema\TemplateDefinition;
use Ebsis\Core\Support\CsvSanitizer;
use Ebsis\Core\Support\MoneyHelper;

/**
 * ETBIS kurallarina uygun CSV uretici:
 * - Ondalik ayraci nokta (.)
 * - Bos donemde yalnizca baslik satirini iceren tek satirlik CSV
 * - UTF-8 / istege bagli BOM
 * - RFC 4180 kacis ve baslik + veri satirlarinda CSV formul enjeksiyonu korumasi
 */
final class CsvExporter
{
    public const UTF8_BOM = "\xEF\xBB\xBF";

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public function export(
        TemplateDefinition $template,
        array $rows,
        ?string $delimiterOverride = null,
        ?bool $includeBomOverride = null,
        string $lineEnding = "\n",
        bool $protectHeaderFormulas = true,
    ): string {
        $delimiter = $delimiterOverride ?? $template->delimiter;
        $includeBom = $includeBomOverride ?? $template->includeBom;
        $headers = $template->getHeaders();
        $numericFlags = $template->getNumericColumnFlags();

        $lines = [];
        $lines[] = CsvSanitizer::encodeHeaderRow($headers, $delimiter, $protectHeaderFormulas);

        foreach ($rows as $row) {
            $fields = [];
            foreach ($template->columns as $col) {
                $key = (string) ($col['key'] ?? '');
                $header = (string) ($col['header'] ?? $key);
                $type = (string) ($col['type'] ?? 'string');

                $rawValue = $row[$key] ?? ($row[$header] ?? '');
                $fields[] = $this->formatCellValue($rawValue, $type);
            }

            $lines[] = CsvSanitizer::encodeRow($fields, $delimiter, $numericFlags, true);
        }

        $csv = implode($lineEnding, $lines);

        return $includeBom ? (self::UTF8_BOM . $csv) : $csv;
    }

    /**
     * @param string[]                          $headers
     * @param array<int, array<int, mixed>>     $rows
     * @param array<int, bool>                  $numericFlags
     */
    public function exportRaw(
        array $headers,
        array $rows,
        string $delimiter = ',',
        bool $includeBom = false,
        array $numericFlags = [],
        string $lineEnding = "\n",
        bool $protectHeaderFormulas = true,
    ): string {
        $lines = [CsvSanitizer::encodeHeaderRow($headers, $delimiter, $protectHeaderFormulas)];

        foreach ($rows as $row) {
            $stringRow = array_map(static fn (mixed $v): string => (string) $v, array_values($row));
            $lines[] = CsvSanitizer::encodeRow($stringRow, $delimiter, $numericFlags, true);
        }

        $csv = implode($lineEnding, $lines);

        return $includeBom ? (self::UTF8_BOM . $csv) : $csv;
    }

    private function formatCellValue(mixed $value, string $type): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if ($type === 'decimal') {
            if (is_int($value) || is_float($value) || is_string($value)) {
                return MoneyHelper::formatDecimal($value, 2);
            }
            throw new \InvalidArgumentException('Ondalik alan icin gecersiz veri tipi.');
        }

        if ($type === 'integer') {
            if (is_int($value)) {
                return (string) $value;
            }
            if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
                return trim($value);
            }
            throw new \InvalidArgumentException(
                sprintf('Tam sayi alani icin gecersiz deger: "%s"', (string) $value)
            );
        }

        if ($type === 'country_code' || $type === 'payment_method') {
            return strtoupper(trim((string) $value));
        }

        if ($type === 'tr_province_code') {
            return str_pad(trim((string) $value), 2, '0', STR_PAD_LEFT);
        }

        if ($type === 'date' && $value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return trim((string) $value);
    }
}
