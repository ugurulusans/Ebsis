<?php

declare(strict_types=1);

namespace Ebsis\Core\Services;

use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Schema\TemplateDefinition;
use Ebsis\Core\Support\JsonHelper;

/**
 * Yerlesik surumlu ETBIS CSV sablonlarini yukler ve kullanicinin e-Devlet'ten
 * indirdigi guncel bos CSV sablonuyla surumlu custom override olusturur.
 */
final class TemplateRegistry
{
    private const GLOBAL_SCOPE = '__global__';
    private const OVERRIDE_KEY_PREFIX = 'ebsis.template_override.';

    private string $templatesDirectory;

    /** @var array<string, TemplateDefinition> */
    private array $builtInCache = [];

    public function __construct(
        ?string $templatesDirectory = null,
        private readonly ?ConfigStorageInterface $storage = null,
    ) {
        $this->templatesDirectory = $templatesDirectory ?? dirname(__DIR__, 2) . '/schemas/templates';
    }

    /**
     * @return string[]
     */
    public function listTemplateIds(): array
    {
        $pattern = rtrim($this->templatesDirectory, '/\\') . DIRECTORY_SEPARATOR . '*.json';
        $files = glob($pattern);
        if ($files === false) {
            return [];
        }

        $ids = [];
        foreach ($files as $file) {
            $ids[] = pathinfo($file, PATHINFO_FILENAME);
        }
        sort($ids);

        return $ids;
    }

    public function getBuiltIn(string $templateId): TemplateDefinition
    {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $templateId) ?? '';
        if (isset($this->builtInCache[$safeId])) {
            return $this->builtInCache[$safeId];
        }

        $path = rtrim($this->templatesDirectory, '/\\') . DIRECTORY_SEPARATOR . $safeId . '.json';
        $data = JsonHelper::decodeFile($path);
        $definition = TemplateDefinition::fromArray($data);
        $this->builtInCache[$safeId] = $definition;

        return $definition;
    }

    /**
     * Oncelik sirasi: magaza bazli custom override -> global custom override -> yerlesik sablon.
     */
    public function get(string $templateId, ?string $storeKey = null): TemplateDefinition
    {
        if ($this->storage !== null) {
            $storageKey = self::OVERRIDE_KEY_PREFIX . $templateId;

            if ($storeKey !== null && $storeKey !== '') {
                $storeOverride = $this->storage->get($storeKey, $storageKey);
                if (is_array($storeOverride)) {
                    return TemplateDefinition::fromArray($storeOverride);
                }
            }

            $globalOverride = $this->storage->get(self::GLOBAL_SCOPE, $storageKey);
            if (is_array($globalOverride)) {
                return TemplateDefinition::fromArray($globalOverride);
            }
        }

        return $this->getBuiltIn($templateId);
    }

    /**
     * Kullanicinin e-Devlet ETBIS panelinden indirdigi bos ornek CSV dosyasinin baslik
     * satirini ve ayracini ayristirarak surumlu custom override olusturur.
     *
     * @param array<int, string> $columnKeyOverrides Istege bagli sutun indeksi -> dahili key eslestirmesi
     */
    public function importCustomCsvHeader(
        string $templateId,
        string $sampleCsvContent,
        ?string $storeKey = null,
        ?string $customVersion = null,
        array $columnKeyOverrides = [],
    ): TemplateDefinition {
        $base = $this->getBuiltIn($templateId);

        if (str_starts_with($sampleCsvContent, CsvExporter::UTF8_BOM)) {
            $sampleCsvContent = substr($sampleCsvContent, 3);
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $sampleCsvContent);
        $firstLine = '';
        foreach (explode("\n", $normalized) as $line) {
            if (trim($line) !== '') {
                $firstLine = trim($line);
                break;
            }
        }

        if ($firstLine === '') {
            throw new \InvalidArgumentException('Ornek CSV iceriginde baslik satiri bulunamadi.');
        }

        $delimiter = $this->detectDelimiter($firstLine);
        $parsedHeaders = array_map('trim', str_getcsv($firstLine, $delimiter, '"', ''));
        $parsedHeaders = array_values(array_filter($parsedHeaders, static fn (string $h): bool => $h !== ''));

        if ($parsedHeaders === []) {
            throw new \InvalidArgumentException('Ornek CSV baslik sutunlari ayristirilamadi.');
        }

        $newColumns = [];
        foreach ($parsedHeaders as $index => $header) {
            $baseCol = $base->columns[$index] ?? null;
            $key = $columnKeyOverrides[$index]
                ?? (is_array($baseCol) && isset($baseCol['key']) ? (string) $baseCol['key'] : $this->slugifyHeader($header));

            $colDef = [
                'key' => $key,
                'header' => $header,
                'type' => is_array($baseCol) && isset($baseCol['type']) ? (string) $baseCol['type'] : 'string',
                'required' => is_array($baseCol) && isset($baseCol['required']) ? (bool) $baseCol['required'] : true,
            ];

            if (is_array($baseCol) && isset($baseCol['min'])) {
                $colDef['min'] = $baseCol['min'];
            }
            if (is_array($baseCol) && isset($baseCol['max'])) {
                $colDef['max'] = $baseCol['max'];
            }

            $newColumns[] = $colDef;
        }

        $override = new TemplateDefinition(
            templateId: $base->templateId,
            schemaVersion: $customVersion ?? ('custom-' . date('Y.m.d')),
            updatedAt: date('Y-m-d'),
            verificationStatus: 'user_imported_from_edevlet',
            sourceNote: 'Kullanici tarafindan e-Devlet ornek CSV dosyasindan ice aktarilmis ozel sablon.',
            applicableRoles: $base->applicableRoles,
            delimiter: $delimiter,
            includeBom: $base->includeBom,
            decimalSeparator: '.',
            allowEmptyDataRows: $base->allowEmptyDataRows,
            columns: $newColumns,
            isCustomOverride: true,
        );

        if ($this->storage !== null) {
            $scope = ($storeKey !== null && $storeKey !== '') ? $storeKey : self::GLOBAL_SCOPE;
            $this->storage->set($scope, self::OVERRIDE_KEY_PREFIX . $templateId, $override->toArray());
        }

        return $override;
    }

    public function clearCustomOverride(string $templateId, ?string $storeKey = null): void
    {
        if ($this->storage === null) {
            return;
        }

        $scope = ($storeKey !== null && $storeKey !== '') ? $storeKey : self::GLOBAL_SCOPE;
        $this->storage->set($scope, self::OVERRIDE_KEY_PREFIX . $templateId, null);
    }

    private function detectDelimiter(string $headerLine): string
    {
        $semicolonCount = substr_count($headerLine, ';');
        $commaCount = substr_count($headerLine, ',');

        return $semicolonCount > $commaCount ? ';' : ',';
    }

    private function slugifyHeader(string $header): string
    {
        $slug = strtolower(trim($header));
        $slug = (string) preg_replace('/[^a-z0-9]+/', '_', $slug);
        $slug = trim($slug, '_');

        return $slug !== '' ? $slug : 'column';
    }
}
