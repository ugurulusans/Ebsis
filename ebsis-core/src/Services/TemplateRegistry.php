<?php

declare(strict_types=1);

namespace Ebsis\Core\Services;

use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Schema\TemplateDefinition;
use Ebsis\Core\Support\JsonHelper;

/**
 * Yerlesik surumlu ETBIS CSV sablonlarini yukler ve kullanicinin e-Devlet'ten
 * indirdigi guncel bos CSV sablonuyla surumlu custom override olusturur.
 * Sutun sirasi degisse bile baslik adina ve Turkce esanlamli haritaya gore
 * guvenli otomatik eslestirme yapar.
 */
final class TemplateRegistry
{
    private const GLOBAL_SCOPE = '__global__';
    private const OVERRIDE_KEY_PREFIX = 'ebsis.template_override.';

    /** @var array<string, string[]> internalKey => normalized header aliases */
    private const HEADER_ALIASES = [
        'year' => ['YIL', 'YIL_BILGISI', 'RAPOR_YILI', 'DONEM_YILI', 'YEAR'],
        'period_year' => ['DONEM_YIL', 'DONEM_YILI', 'YIL', 'YIL_BILGISI', 'YEAR'],
        'period_month' => ['DONEM_AY', 'DONEM_AYI', 'AY', 'AY_BILGISI', 'MONTH'],
        'country_code' => ['ULKE_KODU', 'HEDEF_ULKE', 'ULKE', 'SATIS_ULKESI', 'COUNTRY_CODE', 'COUNTRY'],
        'payment_method' => ['ODEME_YONTEMI', 'ODEME_ARACI', 'ODEME_TURU', 'ODEME_SEKLI', 'PAYMENT_METHOD'],
        'order_count' => ['ISLEM_ADEDI', 'SIPARIS_ADEDI', 'ADET', 'ISLEM_SAYISI', 'SIPARIS_SAYISI', 'ORDER_COUNT'],
        'net_amount_try' => ['TOPLAM_TUTAR_TRY', 'TOPLAM_TUTAR', 'HACIM_TL', 'SATIS_HACMI', 'TUTAR_TRY', 'TUTAR', 'NET_TUTAR_TRY'],
        'vkn_tckn' => ['VKN_TCKN', 'VKN', 'TCKN', 'VERGI_NO', 'VERGI_KIMLIK_NO', 'SATICI_VKN_TCKN'],
        'client_vkn_tckn' => ['HIZMET_ALAN_VKN_TCKN', 'MUSTERI_VKN_TCKN', 'VKN_TCKN', 'VKN', 'TCKN'],
        'mersis_no' => ['MERSIS_NO', 'MERSIS', 'MERSIS_NUMARASI'],
        'trade_name' => ['UNVAN', 'TICARI_UNVAN', 'FIRMA_UNVANI', 'ISLETME_UNVANI', 'SATICI_UNVANI'],
        'province_code' => ['IL_KODU', 'IL_PLAKA', 'IL_PLAKA_KODU', 'SEHIR_KODU', 'PROVINCE_CODE'],
        'category_code' => ['KATEGORI_KODU', 'SEKTOR_KODU', 'FAALIYET_KATEGORI_KODU', 'CATEGORY_CODE'],
        'gross_volume_try' => ['ISLEM_HACMI_TRY', 'ISLEM_HACMI', 'SATIS_HACMI_TRY', 'TOPLAM_HACIM_TRY', 'BRUT_TUTAR_TRY'],
        'unique_visitors' => ['TEKIL_ZIYARETCI_SAYISI', 'TEKIL_ZIYARETCI', 'ZIYARETCI_SAYISI'],
        'active_users' => ['AKTIF_UYE_SAYISI', 'AKTIF_KULLANICI_SAYISI', 'UYE_SAYISI'],
        'total_orders' => ['TOPLAM_SIPARIS_ADEDI', 'SIPARIS_ADEDI', 'TOPLAM_ISLEM_ADEDI'],
        'total_revenue_try' => ['TOPLAM_HASILAT_TRY', 'TOPLAM_HASILAT', 'HASILAT_TRY', 'HASILAT'],
        'total_discount_try' => ['TOPLAM_INDIRIM_TRY', 'TOPLAM_INDIRIM', 'INDIRIM_TRY', 'INDIRIM_TUTARI'],
        'domain' => ['ALAN_ADI', 'WEB_SITESI', 'SITE_ADRESI', 'DOMAIN'],
        'service_start_date' => ['HIZMET_BASLANGIC_TARIHI', 'BASLANGIC_TARIHI', 'SOZLESME_TARIHI'],
        'status' => ['DURUM', 'AKTIF_DURUM', 'HIZMET_DURUMU', 'STATUS'],
    ];

    private string $templatesDirectory;

    /** @var array<string, TemplateDefinition> */
    private array $builtInCache = [];

    /** @var array<string, mixed> */
    private array $lastImportSummary = [];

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
     * Son importCustomCsvHeader() cagrilarina ait eslestirme ozeti ve Turkce uyarilari dondurur.
     *
     * @return array<string, mixed>
     */
    public function getLastImportSummary(): array
    {
        return $this->lastImportSummary;
    }

    /**
     * Kullanicinin e-Devlet ETBIS panelinden indirdigi bos ornek CSV dosyasinin baslik
     * satirini ve ayracini ayristirarak surumlu custom override olusturur.
     * Sutun sirasi degisse dahi baslik adina ve Turkce esanlamli haritaya gore eslestirir.
     *
     * @param array<int|string, string> $columnKeyOverrides Istege bagli sutun indeksi veya baslik adi -> dahili key eslestirmesi
     */
    public function importCustomCsvHeader(
        string $templateId,
        string $sampleCsvContent,
        ?string $storeKey = null,
        ?string $customVersion = null,
        array $columnKeyOverrides = [],
    ): TemplateDefinition {
        $result = $this->importCustomCsvHeaderWithReport(
            $templateId,
            $sampleCsvContent,
            $storeKey,
            $customVersion,
            $columnKeyOverrides
        );

        return $result['template'];
    }

    /**
     * importCustomCsvHeader() ile ayni islemi yapar; ek olarak kullanici dostu Turkce ozet
     * ve uyarilari dogrudan dondurur.
     *
     * @param array<int|string, string> $columnKeyOverrides
     * @return array{
     *   template: TemplateDefinition,
     *   delimiter: string,
     *   reordered: bool,
     *   matched_by_name: array<string, string>,
     *   matched_by_alias: array<string, string>,
     *   matched_by_position: array<string, string>,
     *   unmatched_headers: string[],
     *   missing_base_keys: string[],
     *   warnings: string[],
     *   summary_tr: string
     * }
     */
    public function importCustomCsvHeaderWithReport(
        string $templateId,
        string $sampleCsvContent,
        ?string $storeKey = null,
        ?string $customVersion = null,
        array $columnKeyOverrides = [],
    ): array {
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

        // Yerlesik sablon sutunlarini key, normalize baslik ve alias bazinda indeksle
        /** @var array<string, array<string, mixed>> $baseByKey */
        $baseByKey = [];
        /** @var array<string, string> $exactHeaderToKey */
        $exactHeaderToKey = [];
        /** @var array<string, string> $aliasToKey */
        $aliasToKey = [];
        /** @var array<string, int> $baseKeyOrder */
        $baseKeyOrder = [];

        foreach ($base->columns as $idx => $baseCol) {
            if (!is_array($baseCol) || !isset($baseCol['key'])) {
                continue;
            }
            $key = (string) $baseCol['key'];
            $baseByKey[$key] = $baseCol;
            $baseKeyOrder[$key] = $idx;

            $normHeader = $this->normalizeHeaderName((string) ($baseCol['header'] ?? $key));
            $normKey = $this->normalizeHeaderName($key);
            if ($normHeader !== '') {
                $exactHeaderToKey[$normHeader] = $key;
            }
            if ($normKey !== '') {
                $exactHeaderToKey[$normKey] = $key;
            }

            foreach (self::HEADER_ALIASES[$key] ?? [] as $alias) {
                $normAlias = $this->normalizeHeaderName($alias);
                if ($normAlias !== '' && !isset($aliasToKey[$normAlias])) {
                    $aliasToKey[$normAlias] = $key;
                }
            }
        }

        $matchedByName = [];
        $matchedByAlias = [];
        $matchedByPosition = [];
        $unmatchedHeaders = [];
        /** @var array<string, bool> $usedBaseKeys */
        $usedBaseKeys = [];

        // 1. Gecis: override, birebir baslik adi veya Turkce alias ile eslesenleri bul
        /** @var array<int, array{header: string, key: ?string, method: ?string}> $resolved */
        $resolved = [];
        foreach ($parsedHeaders as $index => $header) {
            $normHeader = $this->normalizeHeaderName($header);

            if (isset($columnKeyOverrides[$index])) {
                $k = (string) $columnKeyOverrides[$index];
                $resolved[$index] = ['header' => $header, 'key' => $k, 'method' => 'override'];
                $usedBaseKeys[$k] = true;
                continue;
            }
            if (isset($columnKeyOverrides[$header])) {
                $k = (string) $columnKeyOverrides[$header];
                $resolved[$index] = ['header' => $header, 'key' => $k, 'method' => 'override'];
                $usedBaseKeys[$k] = true;
                continue;
            }

            if ($normHeader !== '' && isset($exactHeaderToKey[$normHeader]) && !isset($usedBaseKeys[$exactHeaderToKey[$normHeader]])) {
                $k = $exactHeaderToKey[$normHeader];
                $resolved[$index] = ['header' => $header, 'key' => $k, 'method' => 'name'];
                $usedBaseKeys[$k] = true;
                $matchedByName[$header] = $k;
                continue;
            }

            if ($normHeader !== '' && isset($aliasToKey[$normHeader]) && !isset($usedBaseKeys[$aliasToKey[$normHeader]])) {
                $k = $aliasToKey[$normHeader];
                $resolved[$index] = ['header' => $header, 'key' => $k, 'method' => 'alias'];
                $usedBaseKeys[$k] = true;
                $matchedByAlias[$header] = $k;
                continue;
            }

            $resolved[$index] = ['header' => $header, 'key' => null, 'method' => null];
        }

        // 2. Gecis: eslesmeyenleri yalnizca o pozisyondaki temel alan henuz kullanilmadiysa pozisyonla eslestir
        $newColumns = [];
        $matchedPositions = [];
        foreach ($resolved as $index => $entry) {
            $header = $entry['header'];
            $key = $entry['key'];
            $baseCol = null;

            if ($key !== null && isset($baseByKey[$key])) {
                $baseCol = $baseByKey[$key];
            } elseif ($key === null) {
                $positionalCol = $base->columns[$index] ?? null;
                $positionalKey = is_array($positionalCol) && isset($positionalCol['key']) ? (string) $positionalCol['key'] : null;
                if ($positionalKey !== null && !isset($usedBaseKeys[$positionalKey])) {
                    $key = $positionalKey;
                    $baseCol = $positionalCol;
                    $usedBaseKeys[$positionalKey] = true;
                    $matchedByPosition[$header] = $positionalKey;
                } else {
                    $key = $this->slugifyHeader($header);
                    $unmatchedHeaders[] = $header;
                }
            }

            if (isset($baseKeyOrder[$key])) {
                $matchedPositions[] = $baseKeyOrder[$key];
            }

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

        $reordered = false;
        for ($i = 1; $i < count($matchedPositions); $i++) {
            if ($matchedPositions[$i] < $matchedPositions[$i - 1]) {
                $reordered = true;
                break;
            }
        }

        $missingBaseKeys = [];
        foreach (array_keys($baseByKey) as $baseKey) {
            if (!isset($usedBaseKeys[$baseKey])) {
                $missingBaseKeys[] = $baseKey;
            }
        }

        $warnings = [];
        if ($reordered) {
            $warnings[] = 'Yüklenen e-Devlet şablonunda sütun sırası varsayılan şablondan farklı; sütunlar başlık adına göre otomatik eşleştirildi.';
        }
        if ($matchedByPosition !== []) {
            $warnings[] = sprintf(
                'Bazı sütunlar başlık adıyla eşleşmediği için konum sırasıyla eşleştirildi (%s). Lütfen eşleştirmeyi kontrol edin.',
                implode(', ', array_keys($matchedByPosition))
            );
        }
        if ($unmatchedHeaders !== []) {
            $warnings[] = sprintf(
                'Tanınmayan yeni sütun başlıkları eklendi (%s). Bu sütunlar varsayılan olarak metin alanı kabul edildi.',
                implode(', ', $unmatchedHeaders)
            );
        }
        if ($missingBaseKeys !== []) {
            $warnings[] = sprintf(
                'Varsayılan şablondaki bazı alanlar yüklenen örnek CSV başlığında bulunamadı: %s.',
                implode(', ', $missingBaseKeys)
            );
        }

        $summaryTr = sprintf(
            'Toplam %d sütun içe aktarıldı (ayraç: "%s", ad/alias eşleşen: %d, konumla eşleşen: %d, tanınmayan: %d%s).',
            count($newColumns),
            $delimiter,
            count($matchedByName) + count($matchedByAlias),
            count($matchedByPosition),
            count($unmatchedHeaders),
            $reordered ? ', sütun sırası yeniden düzenlendi' : ''
        );

        $override = new TemplateDefinition(
            templateId: $base->templateId,
            schemaVersion: $customVersion ?? ('custom-' . date('Y.m.d')),
            updatedAt: date('Y-m-d'),
            verificationStatus: 'user_imported_from_edevlet',
            sourceNote: 'Kullanici tarafindan e-Devlet ornek CSV dosyasindan ice aktarilmis ozel sablon. ' . $summaryTr,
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

        $report = [
            'template' => $override,
            'delimiter' => $delimiter,
            'reordered' => $reordered,
            'matched_by_name' => $matchedByName,
            'matched_by_alias' => $matchedByAlias,
            'matched_by_position' => $matchedByPosition,
            'unmatched_headers' => $unmatchedHeaders,
            'missing_base_keys' => $missingBaseKeys,
            'warnings' => $warnings,
            'summary_tr' => $summaryTr,
        ];

        $this->lastImportSummary = $report;
        unset($this->lastImportSummary['template']);

        return $report;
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

    private function normalizeHeaderName(string $header): string
    {
        $trMap = [
            'İ' => 'I', 'I' => 'I', 'ı' => 'I', 'i' => 'I',
            'Ş' => 'S', 'ş' => 'S',
            'Ğ' => 'G', 'ğ' => 'G',
            'Ü' => 'U', 'ü' => 'U',
            'Ö' => 'O', 'ö' => 'O',
            'Ç' => 'C', 'ç' => 'C',
        ];
        $folded = strtr(trim($header), $trMap);
        $upper = strtoupper($folded);
        $norm = (string) preg_replace('/[^A-Z0-9]+/', '_', $upper);

        return trim($norm, '_');
    }

    private function slugifyHeader(string $header): string
    {
        $norm = strtolower($this->normalizeHeaderName($header));

        return $norm !== '' ? $norm : 'column';
    }
}
