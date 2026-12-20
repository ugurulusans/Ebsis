<?php

declare(strict_types=1);

namespace Ebsis\Core\Services;

use Ebsis\Core\Schema\CodeListLoader;
use Ebsis\Core\Schema\TemplateDefinition;
use Ebsis\Core\Support\MoneyHelper;

/**
 * ETBIS yukleme oncesi tarayici/PHP ici CSV on dogrulayici.
 * RFC 4180 cok satirli tirnakli alanlari destekler; resmi Windows masaustu
 * "ETBIS Csv Kontrol Uygulamasi" oncesi hizli hata yakalama saglar.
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

        if ($this->hasUnclosedQuote($normalized)) {
            $errors[] = [
                'line' => 1,
                'column' => null,
                'code' => 'UNCLOSED_QUOTE',
                'message' => 'CSV iceriginde kapatilmamis cift tirnak (") bulundu.',
            ];

            return $this->buildReport($template, $delimiter, 0, false, $errors, $warnings);
        }

        $records = $this->parseRfc4180Records($normalized, $delimiter);
        if ($records === []) {
            $errors[] = [
                'line' => 1,
                'column' => null,
                'code' => 'EMPTY_FILE',
                'message' => 'CSV icerigi ayristirilamadi veya bos.',
            ];

            return $this->buildReport($template, $delimiter, 0, false, $errors, $warnings);
        }

        $expectedHeaders = $template->getHeaders();
        $expectedCount = count($expectedHeaders);

        // Baslik satiri kontrolu
        $headerRecord = $records[0];
        $trimmedHeaders = array_map(static fn (?string $h): string => trim((string) $h), $headerRecord['cells']);

        if (count($trimmedHeaders) !== $expectedCount) {
            $errors[] = [
                'line' => $headerRecord['line'],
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
                        'line' => $headerRecord['line'],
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
        $totalRecords = count($records);

        for ($i = 1; $i < $totalRecords; $i++) {
            $record = $records[$i];
            $lineNo = $record['line'];
            $cells = $record['cells'];

            if ($record['is_blank']) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => null,
                    'code' => 'BLANK_LINE_NOT_ALLOWED',
                    'message' => 'ETBIS CSV dosyalarinda bos satir bulunmamalidir.',
                ];
                continue;
            }

            $dataRowCount++;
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
                $colKey = (string) ($colDef['key'] ?? '');
                $colHeader = (string) ($colDef['header'] ?? ($colKey !== '' ? $colKey : ('col_' . $colIndex)));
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

                $effectiveType = ($colType === 'string' && $colKey === 'payment_method')
                    ? 'payment_method'
                    : $colType;

                $this->validateCellValue($cellValue, $colDef, $effectiveType, $colHeader, $lineNo, $errors, $warnings);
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
     * php://temp + fgetcsv(..., escape: '') ile gercek RFC 4180 cok satirli tirnakli
     * alan ayristirmasi yapar ve her kaydin fiziksel baslangic satir numarasini korur.
     *
     * @return array<int, array{line: int, cells: array<int, ?string>, is_blank: bool}>
     */
    private function parseRfc4180Records(string $normalizedCsv, string $delimiter): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Gecici CSV akisi (php://temp) acilamadi.');
        }

        fwrite($stream, $normalizedCsv);
        rewind($stream);

        $records = [];
        $currentLine = 1;

        while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $isBlank = (count($row) === 1 && ($row[0] === null || trim((string) $row[0]) === ''));
            $records[] = [
                'line' => $currentLine,
                'cells' => $row,
                'is_blank' => $isBlank,
            ];

            $embeddedNewlines = 0;
            foreach ($row as $cell) {
                if (is_string($cell) && str_contains($cell, "\n")) {
                    $embeddedNewlines += substr_count($cell, "\n");
                }
            }
            $currentLine += 1 + $embeddedNewlines;
        }

        fclose($stream);

        return $records;
    }

    private function hasUnclosedQuote(string $csv): bool
    {
        $inQuotes = false;
        $len = strlen($csv);
        for ($i = 0; $i < $len; $i++) {
            if ($csv[$i] === '"') {
                if ($inQuotes && ($i + 1) < $len && $csv[$i + 1] === '"') {
                    $i++;
                    continue;
                }
                $inQuotes = !$inQuotes;
            }
        }

        return $inQuotes;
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

            $allowNegative = isset($colDef['min']) && (float) $colDef['min'] < 0.0;
            $decimalPattern = $allowNegative ? '/^-?\d+(\.\d+)?$/' : '/^\d+(\.\d+)?$/';
            if (preg_match($decimalPattern, $value) !== 1) {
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
            $allowNegative = isset($colDef['min']) && (int) $colDef['min'] < 0;
            $intPattern = $allowNegative ? '/^-?\d+$/' : '/^\d+$/';
            if (preg_match($intPattern, $value) !== 1) {
                $errors[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'INVALID_INTEGER',
                    'message' => sprintf('"%s" alani gecerli tam sayi degil: "%s".', $colHeader, $value),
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

        if ($colType === 'payment_method') {
            if (!$this->codeListLoader->isKnownPaymentMethodCode($value)) {
                $warnings[] = [
                    'line' => $lineNo,
                    'column' => $colHeader,
                    'code' => 'UNKNOWN_PAYMENT_METHOD',
                    'message' => sprintf(
                        '"%s" odeme yontemi kodu yerlesik referans listesinde bulunamadi (hata degildir; e-Devlet kod listesiyle teyit ediniz).',
                        $value
                    ),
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
