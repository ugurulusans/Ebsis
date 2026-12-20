<?php

declare(strict_types=1);

namespace Ebsis\Core\Services;

use Ebsis\Core\Schema\CodeListLoader;
use Ebsis\Core\Schema\TemplateDefinition;
use Ebsis\Core\Support\MoneyHelper;

/**
 * ETBIS yukleme oncesi tarayici/PHP ici CSV on dogrulayici.
 * Windows'a bagimli resmi "ETBIS Csv Kontrol Uygulamasi" oncesi hizli hata yakalama saglar.
 */
final class CsvValidator
{
    private CodeListLoader $codeListLoader;

    public function __construct(?CodeListLoader $codeListLoader = null)
    {
        $this->codeListLoader = $codeListLoader ?? new CodeListLoader();
    }

    /**
     * @return array{
     *   valid: bool,
     *   template_id: string,
     *   schema_version: string,
     *   delimiter: string,
     *   row_count: int,
     *   is_empty_period: bool,
     *   errors: array<int, array{line: int, column: ?string, code: string, message: string}>,
     *   warnings: array<int, array{line: int, column: ?string, code: string, message: string}>
     * }
     */
    public function validateFile(string $filePath, TemplateDefinition $template, ?string $delimiterOverride = null): array
    {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if ($ext !== 'csv') {
            return [
                'valid' => false,
                'template_id' => $template->templateId,
                'schema_version' => $template->schemaVersion,
                'delimiter' => $delimiterOverride ?? $template->delimiter,
                'row_count' => 0,
                'is_empty_period' => false,
                'errors' => [[
                    'line' => 0,
                    'column' => null,
                    'code' => 'INVALID_FILE_EXTENSION',
                    'message' => sprintf('ETBIS yalnizca .csv dosyalarini kabul eder; yuklenen uzanti: .%s', $ext),
                ]],
                'warnings' => [],
            ];
        }

        if (!is_file($filePath) || !is_readable($filePath)) {
            return [
                'valid' => false,
                'template_id' => $template->templateId,
                'schema_version' => $template->schemaVersion,
                'delimiter' => $delimiterOverride ?? $template->delimiter,
                'row_count' => 0,
                'is_empty_period' => false,
                'errors' => [[
                    'line' => 0,
                    'column' => null,
                    'code' => 'FILE_UNREADABLE',
                    'message' => sprintf('CSV dosyasi okunamadi: %s', $filePath),
                ]],
                'warnings' => [],
            ];
        }

        $content = file_get_contents($filePath);
        if ($content === false) {
            return [
                'valid' => false,
                'template_id' => $template->templateId,
                'schema_version' => $template->schemaVersion,
                'delimiter' => $delimiterOverride ?? $template->delimiter,
                'row_count' => 0,
                'is_empty_period' => false,
                'errors' => [[
                    'line' => 0,
                    'column' => null,
                    'code' => 'FILE_READ_FAILED',
                    'message' => sprintf('CSV dosyasi icerigi okunamadi: %s', $filePath),
                ]],
                'warnings' => [],
            ];
        }

        return $this->validate($content, $template, $delimiterOverride);
    }

    /**
     * @return array{
     *   valid: bool,
     *   template_id: string,
     *   schema_version: string,
     *   delimiter: string,
     *   row_count: int,
     *   is_empty_period: bool,
     *   errors: array<int, array{line: int, column: ?string, code: string, message: string}>,
     *   warnings: array<int, array{line: int, column: ?string, code: string, message: string}>
     * }
     */
    public function validate(string $csvContent, TemplateDefinition $template, ?string $delimiterOverride = null): array
    {
        $delimiter = $delimiterOverride ?? $template->delimiter;
        $errors = [];
        $warnings = [];

        if (str_starts_with($csvContent, CsvExporter::UTF8_BOM)) {
            $csvContent = substr($csvContent, 3);
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $csvContent);
        // Dosya sonundaki tek satir sonu karakterini temizle; fazladan bos satirlari yakala
        if (str_ends_with($normalized, "\n")) {
            $normalized = substr($normalized, 0, -1);
        }

        if (trim($normalized) === '') {
            $errors[] = [
                'line' => 1,
                'column' => null,
                'code' => 'EMPTY_FILE',
                'message' => 'CSV icerigi bos. En azindan baslik satiri bulunmalidir.',
            ];

            return $this->buildReport($template, $delimiter, 0, false, $errors, $warnings);
        }

        $rawLines = explode("\n", $normalized);
        $expectedHeaders = $template->getHeaders();
        $expectedCount = count($expectedHeaders);

        // Baslik satiri kontrolu
        $headerFields = str_getcsv($rawLines[0], $delimiter, '"', '');
        $trimmedHeaders = array_map('trim', $headerFields);

        if (count($trimmedHeaders) !== $expectedCount) {
            $errors[] = [
                'line' => 1,
                'column' => null,
                'code' => 'HEADER_COLUMN_COUNT_MISMATCH',
                'message' => sprintf(
                    'Baslik sutun sayisi uyusmuyor: beklenen %d, bulunan %d (ayrac: "%s").',
                    $expectedCount,
                    count($trimmedHeaders),
                    $delimiter
                ),
            ];
        } else {
            foreach ($expectedHeaders as $idx => $expectedHeader) {
                if ($trimmedHeaders[$idx] !== $expectedHeader) {
                    $errors[] = [
                        'line' => 1,
                        'column' => $expectedHeader,
                        'code' => 'HEADER_NAME_MISMATCH',
                        'message' => sprintf(
                            '%d. sutun basligi uyusmuyor: beklenen "%s", bulunan "%s".',
                            $idx + 1,
                            $expectedHeader,
                            $trimmedHeaders[$idx]
                        ),
                    ];
                }
            }
        }

        if ($template->verificationStatus === 'TODO(verify-from-edevlet)') {
            $warnings[] = [
                'line' => 1,
                'column' => null,
                'code' => 'TEMPLATE_UNVERIFIED_FROM_EDEVLET',
                'message' => 'Bu sablon varsayilan basliklari kullaniyor. Yukleme oncesi e-Devlet ornek CSV basligi ile eslestirmeniz onerilir.',
            ];
        }

        $dataRowCount = 0;
        $totalLines = count($rawLines);

        for ($i = 1; $i < $totalLines; $i++) {
            $lineNo = $i + 1;
            $rawLine = $rawLines[$i];

            if (trim($rawLine) === '') {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => null,
                    'code' => 'BLANK_LINE_NOT_ALLOWED',
                    'message' => 'ETBIS CSV dosyalarinda bos satir bulunmamalidir.',
                ];
                continue;
            }

            $dataRowCount++;
            $cells = str_getcsv($rawLine, $delimiter, '"', '');
            if (count($cells) !== $expectedCount) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => null,
                    'code' => 'COLUMN_COUNT_MISMATCH',
                    'message' => sprintf(
                        'Satir sutun sayisi uyusmuyor: beklenen %d, bulunan %d.',
                        $expectedCount,
                        count($cells)
                    ),
                ];
                continue;
            }

            foreach ($template->columns as $colIndex => $colDef) {
                $colHeader = (string) ($colDef['header'] ?? $colDef['key'] ?? ('col_' . $colIndex));
                $colType = (string) ($colDef['type'] ?? 'string');
                $required = (bool) ($colDef['required'] ?? false);
                $cellValue = trim((string) ($cells[$colIndex] ?? ''));

                if ($cellValue === '') {
                    if ($required) {
                        $errors[] = [
                            'line' => $lineNo,
                            'column' => $colHeader,
                            'code' => 'REQUIRED_FIELD_MISSING',
                            'message' => sprintf('"%s" alani zorunludur ve bos birakilamaz.', $colHeader),
                        ];
                    }
                    continue;
                }

                $this->validateCellValue($cellValue, $colDef, $colType, $colHeader, $lineNo, $errors, $warnings);
            }
        }

        $isEmptyPeriod = ($dataRowCount === 0);
        if ($isEmptyPeriod && !$template->allowEmptyDataRows) {
            $errors[] = [
                'line' => 1,
                'column' => null,
                'code' => 'EMPTY_DATA_NOT_ALLOWED',
                'message' => 'Bu sablon icin en az bir veri satiri gereklidir.',
            ];
        }

        return $this->buildReport($template, $delimiter, $dataRowCount, $isEmptyPeriod, $errors, $warnings);
    }

    /**
     * @param array<string, mixed>                                                            $colDef
     * @param array<int, array{line: int, column: ?string, code: string, message: string}>    $errors
     * @param array<int, array{line: int, column: ?string, code: string, message: string}>    $warnings
     */
    private function validateCellValue(
        string $value,
        array $colDef,
        string $colType,
        string $colHeader,
        int $lineNo,
        array &$errors,
        array &$warnings,
    ): void {
        if ($colType === 'decimal') {
            if (MoneyHelper::hasCommaDecimal($value)) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'COMMA_DECIMAL_NOT_ALLOWED',
                    'message' => sprintf(
                        '"%s" alaninda virgul kullanilamaz; ondalik ayraci nokta (.) olmalidir (deger: "%s").',
                        $colHeader,
                        $value
                    ),
                ];

                return;
            }

            if (!MoneyHelper::isValidStrictDecimal($value)) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'INVALID_DECIMAL',
                    'message' => sprintf('"%s" alani gecerli ondalik sayi degil: "%s".', $colHeader, $value),
                ];

                return;
            }

            $num = (float) $value;
            if (isset($colDef['min']) && $num < (float) $colDef['min']) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'VALUE_BELOW_MIN',
                    'message' => sprintf('"%s" degeri minimum sinirin (%s) altinda: %s.', $colHeader, (string) $colDef['min'], $value),
                ];
            }
            if (isset($colDef['max']) && $num > (float) $colDef['max']) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'VALUE_ABOVE_MAX',
                    'message' => sprintf('"%s" degeri maksimum sinirin (%s) ustunde: %s.', $colHeader, (string) $colDef['max'], $value),
                ];
            }

            return;
        }

        if ($colType === 'integer') {
            if (preg_match('/^-?\d+$/', $value) !== 1) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'INVALID_INTEGER',
                    'message' => sprintf('"%s" alani tam sayi olmalidir: "%s".', $colHeader, $value),
                ];

                return;
            }

            $intVal = (int) $value;
            if (isset($colDef['min']) && $intVal < (int) $colDef['min']) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'VALUE_BELOW_MIN',
                    'message' => sprintf('"%s" degeri minimum %d olmalidir.', $colHeader, (int) $colDef['min']),
                ];
            }
            if (isset($colDef['max']) && $intVal > (int) $colDef['max']) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'VALUE_ABOVE_MAX',
                    'message' => sprintf('"%s" degeri maksimum %d olmalidir.', $colHeader, (int) $colDef['max']),
                ];
            }

            return;
        }

        if ($colType === 'country_code') {
            $upper = strtoupper($value);
            if (preg_match('/^[A-Z]{2}$/', $upper) !== 1) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'INVALID_COUNTRY_CODE',
                    'message' => sprintf('"%s" alani 2 harfli ISO ulke kodu olmalidir: "%s".', $colHeader, $value),
                ];
            } elseif (!$this->codeListLoader->isKnownCountryCode($upper)) {
                $warnings[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'UNKNOWN_COUNTRY_CODE',
                    'message' => sprintf('"%s" ulke kodu yerlesik kod listesinde bulunamadi; e-Devlet listesiyle teyit ediniz.', $upper),
                ];
            }

            return;
        }

        if ($colType === 'tr_province_code') {
            if (!$this->codeListLoader->isValidProvinceCode($value)) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'INVALID_PROVINCE_CODE',
                    'message' => sprintf('"%s" gecersiz Turkiye il plaka kodu (01-81 beklenir): "%s".', $colHeader, $value),
                ];
            }

            return;
        }

        if ($colType === 'vkn_tckn') {
            if (preg_match('/^\d{10,11}$/', $value) !== 1) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'INVALID_VKN_TCKN',
                    'message' => sprintf('"%s" alani 10 haneli VKN veya 11 haneli TCKN olmalidir.', $colHeader),
                ];
            }

            return;
        }

        if ($colType === 'date') {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if ($dt === false || $dt->format('Y-m-d') !== $value) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'INVALID_DATE',
                    'message' => sprintf('"%s" alani YYYY-AA-GG tarih biciminde olmalidir: "%s".', $colHeader, $value),
                ];
            }
        }
    }

    /**
     * @param array<int, array{line: int, column: ?string, code: string, message: string}> $errors
     * @param array<int, array{line: int, column: ?string, code: string, message: string}> $warnings
     * @return array{
     *   valid: bool,
     *   template_id: string,
     *   schema_version: string,
     *   delimiter: string,
     *   row_count: int,
     *   is_empty_period: bool,
     *   errors: array<int, array{line: int, column: ?string, code: string, message: string}>,
     *   warnings: array<int, array{line: int, column: ?string, code: string, message: string}>
     * }
     */
    private function buildReport(
        TemplateDefinition $template,
        string $delimiter,
        int $rowCount,
        bool $isEmptyPeriod,
        array $errors,
        array $warnings,
    ): array {
        return [
            'valid' => count($errors) === 0,
            'template_id' => $template->templateId,
            'schema_version' => $template->schemaVersion,
            'delimiter' => $delimiter,
            'row_count' => $rowCount,
            'is_empty_period' => $isEmptyPeriod,
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }
}
