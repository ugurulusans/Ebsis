<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Model;

use DateTimeImmutable;
use DateTimeZone;
use Ebsis\Compliance\Adapter\ConfigStorageAdapter;
use Ebsis\Compliance\Adapter\StoreContextResolver;
use Ebsis\Compliance\Adapter\VendorProviderAdapter;
use Ebsis\Compliance\Model\Config\Source\Channel;
use Ebsis\Core\Models\ChangeEvent;
use Ebsis\Core\Models\LegacyQrFinding;
use Ebsis\Core\Models\ReminderItem;
use Ebsis\Core\Models\StoreContext;
use Ebsis\Core\Services\ChangeDetector;
use Ebsis\Core\Services\ComplianceCalendar;
use Ebsis\Core\Services\CrossBorderReportBuilder;
use Ebsis\Core\Services\CsvExporter;
use Ebsis\Core\Services\CsvValidator;
use Ebsis\Core\Services\LegacyQrScanner;
use Ebsis\Core\Services\TemplateRegistry;
use Ebsis\Core\Services\Updater;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * Facade integrating Magento 2 adapters with ebsis-core services:
 * - ChangeDetector (30-day configuration change notifications)
 * - CrossBorderReportBuilder + TemplateRegistry + CsvExporter + CsvValidator
 * - LegacyQrScanner (post-2025 deprecated ETBIS QR remnant cleanup across CMS & design config)
 * - ComplianceCalendar (March 31 annual, monthly CSV, and 30-day change deadlines)
 * - Updater (signed HTTPS release manifest verification)
 */
class ComplianceService
{
    public const REPORT_CROSS_BORDER = 'hs_export';
    public const REPORT_AHS_VENDORS = 'ahs';
    public const REPORT_INFRASTRUCTURE = 'infrastructure';

    public const CORE_MISSING_MESSAGE = 'Eklenti paketi eksik yüklenmiş. Lütfen tam kurulum paketini veya `composer require ebsis/core` adımını tamamlayın.';

    private const REPORT_TO_TEMPLATE_ID = [
        self::REPORT_CROSS_BORDER => 'cross_border_annual',
        self::REPORT_AHS_VENDORS => 'ahs_monthly_vendors',
        self::REPORT_INFRASTRUCTURE => 'infrastructure_monthly',
    ];

    private const COLUMN_KEY_LABELS_TR = [
        'year' => 'Yıl',
        'period_year' => 'Dönem Yılı',
        'period_month' => 'Dönem Ayı',
        'country_code' => 'Ülke Kodu',
        'payment_method' => 'Ödeme Yöntemi',
        'order_count' => 'İşlem / Sipariş Adedi',
        'net_amount_try' => 'Toplam Net Tutar (TRY)',
        'vkn_tckn' => 'VKN / TCKN',
        'client_vkn_tckn' => 'Hizmet Alan VKN / TCKN',
        'mersis_no' => 'MERSİS No',
        'trade_name' => 'Ticaret Unvanı',
        'province_code' => 'İl Plaka Kodu',
        'category_code' => 'Kategori Kodu',
        'gross_volume_try' => 'İşlem Hacmi (TRY)',
        'domain' => 'Alan Adı',
        'service_start_date' => 'Hizmet Başlangıç Tarihi',
        'status' => 'Durum',
    ];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ProductMetadataInterface $productMetadata,
        private readonly LoggerInterface $logger,
        private readonly ?StoreContextResolver $storeContextResolver = null,
        private readonly ?ConfigStorageAdapter $configStorageAdapter = null,
        private readonly ?VendorProviderAdapter $vendorProviderAdapter = null,
        private readonly ?CrossBorderReportBuilder $crossBorderReportBuilder = null,
        private readonly ?CsvExporter $csvExporter = null,
        private readonly ?CsvValidator $csvValidator = null,
        private readonly ?TemplateRegistry $templateRegistry = null,
        private readonly ?ChangeDetector $changeDetector = null,
        private readonly ?ComplianceCalendar $complianceCalendar = null,
        private readonly ?LegacyQrScanner $legacyQrScanner = null,
        private readonly ?Updater $updater = null
    ) {
    }

    /**
     * Checks whether the required ebsis/core library is loaded and available.
     */
    public static function isCoreAvailable(): bool
    {
        if (function_exists('ebsis_compliance_core_available')) {
            return ebsis_compliance_core_available();
        }

        if (defined('EBSIS_MAGENTO_CORE_AVAILABLE')) {
            return (bool) constant('EBSIS_MAGENTO_CORE_AVAILABLE');
        }

        return class_exists('Ebsis\\Core\\Services\\ComplianceCalendar');
    }

    public static function getCoreMissingMessage(): string
    {
        if (function_exists('ebsis_compliance_core_missing_message')) {
            return ebsis_compliance_core_missing_message();
        }

        if (defined('EBSIS_MAGENTO_CORE_MISSING_MESSAGE')) {
            return (string) constant('EBSIS_MAGENTO_CORE_MISSING_MESSAGE');
        }

        return self::CORE_MISSING_MESSAGE;
    }

    /**
     * Captures a live configuration snapshot for a store, diffs it via ebsis-core ChangeDetector,
     * persists snapshots in `ebsis_config_snapshot`, and logs 30-day events in `ebsis_change_event`.
     *
     * @return ChangeEvent[]
     */
    public function detectChangesForStore(string $storeKey): array
    {
        $this->assertCoreAvailable();

        $previous = $this->configStorageAdapter->getLatestSnapshot($storeKey);
        $current = $this->configStorageAdapter->buildCurrentSnapshot($storeKey);

        if ($previous === null) {
            $this->configStorageAdapter->saveSnapshot($current);
            return [];
        }

        if ($previous->getFingerprint() === $current->getFingerprint()) {
            return [];
        }

        $events = $this->changeDetector->detectChanges($previous, $current, $current->capturedAt);
        $this->configStorageAdapter->saveSnapshot($current);

        if ($events !== []) {
            $this->configStorageAdapter->saveChangeEvents($storeKey, $events);
        }

        return $events;
    }

    /**
     * Runs snapshot diffing for every active store scope.
     *
     * @return array<string, int> Map of storeKey => detected event count
     */
    public function detectChangesForAllActiveStores(): array
    {
        $summary = [];
        foreach ($this->storeContextResolver->getActiveStores() as $store) {
            $events = $this->detectChangesForStore($store->storeKey);
            $summary[$store->storeKey] = count($events);
        }

        return $summary;
    }

    /**
     * Generates an ETBIS-compliant CSV report via ebsis-core services (dot decimal separator,
     * single header row on empty periods), validates it via CsvValidator, and archives metadata.
     *
     * @return array{
     *     filename: string,
     *     content: string,
     *     row_count: int,
     *     period: string,
     *     report_type: string,
     *     validation: array<string, mixed>
     * }
     */
    public function exportCsvReport(string $storeKey, string $reportType, string $period): array
    {
        $this->assertCoreAvailable();

        $normalizedType = strtolower(trim($reportType));
        $templateId = self::REPORT_TO_TEMPLATE_ID[$normalizedType] ?? null;
        if ($templateId === null) {
            throw new \InvalidArgumentException(
                sprintf('Unsupported ETBIS report type "%s". Supported: hs_export, ahs, infrastructure.', $reportType)
            );
        }

        $store = $this->storeContextResolver->getStore($storeKey);
        if ($store === null) {
            throw new \InvalidArgumentException(sprintf('Unknown store key "%s".', $storeKey));
        }

        [$from, $to, $normalizedPeriod, $year, $month] = $this->resolvePeriodRange($normalizedType, $period);
        $template = $this->templateRegistry->get($templateId, $store->storeKey);
        $rows = [];

        if ($normalizedType === self::REPORT_CROSS_BORDER) {
            $summaryRows = $this->crossBorderReportBuilder->buildForStore($store, $year);
            $rows = $this->crossBorderReportBuilder->toTemplateRows($summaryRows);
        } elseif ($normalizedType === self::REPORT_AHS_VENDORS) {
            foreach ($this->vendorProviderAdapter->getVendors($store->storeKey, $from, $to) as $vendor) {
                $rows[] = $vendor->toTemplateRow();
            }
        } elseif ($normalizedType === self::REPORT_INFRASTRUCTURE) {
            if ($store->vknTckn !== '' && $store->domain !== '') {
                $rows[] = [
                    'period_year' => $year,
                    'period_month' => $month,
                    'client_vkn_tckn' => $store->vknTckn,
                    'domain' => $store->domain,
                    'service_start_date' => sprintf('%04d-%02d-01', $year, $month),
                    'status' => $store->active ? 'ACTIVE' : 'INACTIVE',
                ];
            }
        }

        $csvContent = $this->csvExporter->export($template, $rows);
        $validation = $this->csvValidator->validate($csvContent, $template);

        $safeStoreSlug = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $store->storeKey) ?: 'store';
        $fileName = sprintf('etbis_%s_%s_%s.csv', $normalizedType, $safeStoreSlug, $normalizedPeriod);

        $errorMessages = array_map(
            static fn (array $e): string => (string) ($e['message'] ?? ''),
            (array) ($validation['errors'] ?? [])
        );
        $warningMessages = array_map(
            static fn (array $w): string => (string) ($w['message'] ?? ''),
            (array) ($validation['warnings'] ?? [])
        );
        $validationStatus = !empty($validation['valid'])
            ? ($warningMessages !== [] ? 'warning' : 'valid')
            : 'invalid';

        $this->configStorageAdapter->archiveReport(
            $store->storeKey,
            $normalizedType,
            $normalizedPeriod,
            $fileName,
            $csvContent,
            count($rows),
            $validationStatus,
            array_merge($errorMessages, $warningMessages)
        );

        return [
            'filename' => $fileName,
            'content' => $csvContent,
            'row_count' => count($rows),
            'period' => $normalizedPeriod,
            'report_type' => $normalizedType,
            'validation' => $validation,
        ];
    }

    /**
     * Validates CSV content against ebsis-core CsvValidator and TemplateRegistry.
     *
     * @return array<string, mixed>
     */
    public function validateCsvContent(string $csvContent, string $reportType, ?string $storeKey = null): array
    {
        $this->assertCoreAvailable();

        $normalizedType = strtolower(trim($reportType));
        $templateId = self::REPORT_TO_TEMPLATE_ID[$normalizedType] ?? $normalizedType;
        $template = $this->templateRegistry->get($templateId, $storeKey);

        return $this->csvValidator->validate($csvContent, $template);
    }

    /**
     * Imports a user-uploaded blank e-Devlet sample CSV header for a store scope
     * via TemplateRegistry::importCustomCsvHeader() and returns a plain Turkish summary.
     *
     * @return array{
     *     template_id: string,
     *     schema_version: string,
     *     store_key: string,
     *     delimiter: string,
     *     is_custom_override: bool,
     *     column_count: int,
     *     columns: array<int, array{index: int, header: string, mapped_key: string, label_tr: string, type: string, required: bool}>,
     *     summary_tr: string
     * }
     */
    public function importCustomTemplate(
        string $reportType,
        string $sampleCsvContent,
        ?string $storeKey = null
    ): array {
        $this->assertCoreAvailable();

        $normalizedType = strtolower(trim($reportType));
        $templateId = self::REPORT_TO_TEMPLATE_ID[$normalizedType] ?? $normalizedType;
        $cleanStoreKey = ($storeKey !== null && trim($storeKey) !== '') ? trim($storeKey) : null;

        $definition = $this->templateRegistry->importCustomCsvHeader(
            templateId: $templateId,
            sampleCsvContent: $sampleCsvContent,
            storeKey: $cleanStoreKey
        );

        $columns = [];
        $columnSummaryParts = [];
        foreach ($definition->columns as $idx => $col) {
            $header = (string) ($col['header'] ?? '');
            $mappedKey = (string) ($col['key'] ?? '');
            $labelTr = self::COLUMN_KEY_LABELS_TR[$mappedKey] ?? $mappedKey;
            $columns[] = [
                'index' => $idx + 1,
                'header' => $header,
                'mapped_key' => $mappedKey,
                'label_tr' => $labelTr,
                'type' => (string) ($col['type'] ?? 'string'),
                'required' => (bool) ($col['required'] ?? true),
            ];
            $columnSummaryParts[] = sprintf('%s → %s', $header, $labelTr);
        }

        $scopeLabel = $cleanStoreKey ?? 'Tüm Mağazalar (Global)';
        $summaryTr = sprintf(
            'Özel e-Devlet şablonu kaydedildi (%s | Kapsam: %s | Ayraç: "%s"). Eşleşen %d sütun: %s.',
            $definition->templateId,
            $scopeLabel,
            $definition->delimiter,
            count($columns),
            implode(', ', $columnSummaryParts)
        );

        return [
            'template_id' => $definition->templateId,
            'schema_version' => $definition->schemaVersion,
            'store_key' => $cleanStoreKey ?? 'global',
            'delimiter' => $definition->delimiter,
            'is_custom_override' => $definition->isCustomOverride,
            'column_count' => count($columns),
            'columns' => $columns,
            'summary_tr' => $summaryTr,
        ];
    }

    /**
     * Resets a store's custom e-Devlet CSV header override back to the built-in template.
     */
    public function resetCustomTemplate(string $reportType, ?string $storeKey = null): string
    {
        $this->assertCoreAvailable();

        $normalizedType = strtolower(trim($reportType));
        $templateId = self::REPORT_TO_TEMPLATE_ID[$normalizedType] ?? $normalizedType;
        $cleanStoreKey = ($storeKey !== null && trim($storeKey) !== '') ? trim($storeKey) : null;

        $this->templateRegistry->clearCustomOverride($templateId, $cleanStoreKey);

        return sprintf(
            'Özel e-Devlet şablonu sıfırlandı; %s için yerleşik varsayılan şablon yeniden etkinleştirildi.',
            $templateId
        );
    }

    /**
     * Returns status overview of active CSV templates (built-in vs custom e-Devlet override).
     *
     * @return array<int, array{report_type: string, template_id: string, schema_version: string, is_custom: bool, delimiter: string, headers: string[]}>
     */
    public function getTemplateOverview(?string $storeKey = null): array
    {
        if (!self::isCoreAvailable()) {
            return [];
        }

        $overview = [];
        foreach (self::REPORT_TO_TEMPLATE_ID as $reportType => $templateId) {
            try {
                $def = $this->templateRegistry->get($templateId, $storeKey);
                $overview[] = [
                    'report_type' => $reportType,
                    'template_id' => $def->templateId,
                    'schema_version' => $def->schemaVersion,
                    'is_custom' => $def->isCustomOverride,
                    'delimiter' => $def->delimiter,
                    'headers' => $def->getHeaders(),
                ];
            } catch (\Throwable $e) {
                $this->logger->debug('Ebsis_Compliance: Could not load template ' . $templateId . ': ' . $e->getMessage());
            }
        }

        return $overview;
    }

    /**
     * Returns the latest AHS multi-vendor provider status for dashboard display.
     *
     * @return array<string, mixed>
     */
    public function getVendorProviderStatus(): array
    {
        $this->assertCoreAvailable();

        return $this->vendorProviderAdapter->getLastStatus();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getStoreHierarchySummary(): array
    {
        $this->assertCoreAvailable();

        return $this->storeContextResolver->getStoreHierarchySummary();
    }

    public function getGlobalScopeMode(): string
    {
        $this->assertCoreAvailable();

        return $this->storeContextResolver->getGlobalScopeMode();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getPendingChangeEvents(?string $storeKey = null, int $limit = 50): array
    {
        $this->assertCoreAvailable();

        return $this->configStorageAdapter->getPendingChangeEvents($storeKey, $limit);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getAllUpcomingReminders(): array
    {
        $this->assertCoreAvailable();

        $items = [];
        foreach ($this->storeContextResolver->getActiveStores() as $store) {
            foreach ($this->getRemindersForStore($store) as $reminder) {
                if ($reminder instanceof ReminderItem) {
                    $items[] = $reminder->toArray();
                }
            }
        }

        usort(
            $items,
            static fn (array $a, array $b): int => strcmp((string) ($a['due_at'] ?? ''), (string) ($b['due_at'] ?? ''))
        );

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getRecentArchives(?string $storeKey = null, int $limit = 15): array
    {
        $this->assertCoreAvailable();

        return $this->configStorageAdapter->getRecentArchives($storeKey, $limit);
    }

    /**
     * Builds a plain Turkish non-technical Quick Start & Compliance Checklist for Adminhtml Dashboard.
     *
     * @return array<int, array{key: string, status: string, icon: string, title: string, detail: string, action_label: ?string}>
     */
    public function buildComplianceChecklist(): array
    {
        if (!self::isCoreAvailable()) {
            return [[
                'key' => 'core_package',
                'status' => 'error',
                'icon' => '❌',
                'title' => 'Eklenti Çekirdek Paketi (ebsis-core)',
                'detail' => self::getCoreMissingMessage(),
                'action_label' => null,
            ]];
        }

        $checklist = [];
        $stores = $this->storeContextResolver->getStoreHierarchySummary();
        $activeStores = array_values(array_filter($stores, static fn (array $s): bool => !empty($s['enabled'])));

        // 1. VKN / MERSIS / KEP registration readiness
        $missingVkn = [];
        $missingKep = [];
        $missingMersis = [];
        $missingDbCountry = [];
        $hasExportRole = false;
        $hasAhsRole = false;

        foreach ($activeStores as $row) {
            $label = (string) $row['store_key'];
            if (trim((string) ($row['vkn_tckn'] ?? '')) === '') {
                $missingVkn[] = $label;
            }
            if (trim((string) ($row['kep'] ?? '')) === '') {
                $missingKep[] = $label;
            }
            if (trim((string) ($row['mersis'] ?? '')) === '') {
                $missingMersis[] = $label;
            }
            if (trim((string) ($row['database_country'] ?? '')) === '') {
                $missingDbCountry[] = $label;
            }
            if (($row['role'] ?? '') === 'hs_export') {
                $hasExportRole = true;
            }
            if (($row['role'] ?? '') === 'ahs') {
                $hasAhsRole = true;
            }
        }

        if ($activeStores === []) {
            $checklist[] = [
                'key' => 'registration_identity',
                'status' => 'error',
                'icon' => '❌',
                'title' => 'ETBİS Kayıt & Firma Kimlik Bilgileri (VKN / MERSİS / KEP)',
                'detail' => 'ETBİS takibi etkinleştirilmiş aktif mağaza bulunamadı. ETBİS Ayarları ekranından mağazanızı etkinleştirip VKN/TCKN, MERSİS ve KEP bilgilerini girin.',
                'action_label' => 'ETBİS Ayarlarını Aç',
            ];
        } elseif ($missingVkn !== []) {
            $checklist[] = [
                'key' => 'registration_identity',
                'status' => 'error',
                'icon' => '❌',
                'title' => 'ETBİS Kayıt & Firma Kimlik Bilgileri (VKN / MERSİS / KEP)',
                'detail' => sprintf('VKN/TCKN eksik mağazalar: %s. e-Devlet ETBİS kaydı ve CSV doğrulama için zorunludur.', implode(', ', $missingVkn)),
                'action_label' => 'ETBİS Ayarlarını Aç',
            ];
        } elseif ($missingKep !== [] || $missingMersis !== []) {
            $parts = [];
            if ($missingKep !== []) {
                $parts[] = 'KEP eksik: ' . implode(', ', $missingKep);
            }
            if ($missingMersis !== []) {
                $parts[] = 'MERSİS eksik (tüzel kişiler için): ' . implode(', ', $missingMersis);
            }
            $checklist[] = [
                'key' => 'registration_identity',
                'status' => 'warning',
                'icon' => '⚠️',
                'title' => 'ETBİS Kayıt & Firma Kimlik Bilgileri (VKN / MERSİS / KEP)',
                'detail' => implode(' | ', $parts) . '. Eksik alanları ETBİS Ayarları üzerinden tamamlayın.',
                'action_label' => 'ETBİS Ayarlarını Aç',
            ];
        } else {
            $checklist[] = [
                'key' => 'registration_identity',
                'status' => 'ok',
                'icon' => '✅',
                'title' => 'ETBİS Kayıt & Firma Kimlik Bilgileri (VKN / MERSİS / KEP)',
                'detail' => sprintf('%d aktif mağaza kapsamında VKN/TCKN, MERSİS ve KEP bilgileri tanımlı.', count($activeStores)),
                'action_label' => null,
            ];
        }

        // 2. Database Hosting Country & Infrastructure Provider
        if ($missingDbCountry !== []) {
            $checklist[] = [
                'key' => 'database_country',
                'status' => 'warning',
                'icon' => '⚠️',
                'title' => 'Veritabanının Barındığı Ülke & Altyapı Bilgisi',
                'detail' => sprintf('Veritabanı ülkesi (ör. TR, DE) henüz seçilmemiş mağazalar: %s. ETBİS kaydında veritabanı lokasyonu zorunludur.', implode(', ', $missingDbCountry)),
                'action_label' => 'ETBİS Ayarlarını Aç',
            ];
        } else {
            $checklist[] = [
                'key' => 'database_country',
                'status' => 'ok',
                'icon' => '✅',
                'title' => 'Veritabanının Barındığı Ülke & Altyapı Bilgisi',
                'detail' => 'Tüm aktif mağazalarda veritabanı ülkesi ve altyapı sağlayıcı bilgisi tanımlı.',
                'action_label' => null,
            ];
        }

        // 3. Legacy ETBIS QR Remnants (deprecated Aug/Sep 2025)
        try {
            $qrFindings = $this->scanLegacyQrRemnants();
            if ($qrFindings !== []) {
                $checklist[] = [
                    'key' => 'legacy_qr',
                    'status' => 'warning',
                    'icon' => '⚠️',
                    'title' => 'Eski ETBİS Karekod (QR) Kalıntı Kontrolü',
                    'detail' => sprintf('CMS blok/sayfa veya tema tasarım ayarlarında %d adet eski ETBİS karekod kalıntısı bulundu. Karekod uygulaması 2025 yılında sona erdi; aşağıdaki tarayıcıyla yerlerini görüp temizleyin.', count($qrFindings)),
                    'action_label' => null,
                ];
            } else {
                $checklist[] = [
                    'key' => 'legacy_qr',
                    'status' => 'ok',
                    'icon' => '✅',
                    'title' => 'Eski ETBİS Karekod (QR) Kalıntı Kontrolü',
                    'detail' => 'CMS blokları, sayfalar ve tema üst/alt alanlarında eski ETBİS karekod kalıntısı tespit edilmedi.',
                    'action_label' => null,
                ];
            }
        } catch (\Throwable $e) {
            $checklist[] = [
                'key' => 'legacy_qr',
                'status' => 'warning',
                'icon' => '⚠️',
                'title' => 'Eski ETBİS Karekod (QR) Kalıntı Kontrolü',
                'detail' => 'Otomatik karekod ön taraması tamamlanamadı; aşağıdaki "Eski Karekod Kalıntılarını Tara" düğmesini kullanın.',
                'action_label' => null,
            ];
        }

        // 4. 30-Day Change Alerts
        $pendingChanges = $this->configStorageAdapter->getPendingChangeEvents(null, 50);
        if ($pendingChanges !== []) {
            $checklist[] = [
                'key' => 'change_alerts',
                'status' => 'warning',
                'icon' => '⚠️',
                'title' => '30 Günlük ETBİS Değişiklik Bildirimi',
                'detail' => sprintf('Bekleyen %d adet yapılandırma değişikliği (KEP, ödeme, kargo, alan adı veya veritabanı ülkesi) bulunuyor. 30 gün içinde e-Devlet ETBİS ekranından güncelleyin.', count($pendingChanges)),
                'action_label' => null,
            ];
        } else {
            $checklist[] = [
                'key' => 'change_alerts',
                'status' => 'ok',
                'icon' => '✅',
                'title' => '30 Günlük ETBİS Değişiklik Bildirimi',
                'detail' => 'Bekleyen 30 günlük yapılandırma değişikliği uyarısı yok.',
                'action_label' => null,
            ];
        }

        // 5. March 31 Annual Export / Monthly CSV Deadlines
        $overdueCount = 0;
        $dueSoonCount = 0;
        foreach ($this->storeContextResolver->getActiveStores() as $storeContext) {
            foreach ($this->getRemindersForStore($storeContext) as $reminder) {
                if ($reminder->status === ReminderItem::STATUS_OVERDUE) {
                    $overdueCount++;
                } elseif ($reminder->status === ReminderItem::STATUS_DUE_SOON) {
                    $dueSoonCount++;
                }
            }
        }

        if ($overdueCount > 0) {
            $checklist[] = [
                'key' => 'csv_deadlines',
                'status' => 'error',
                'icon' => '❌',
                'title' => '31 Mart Yıllık E-İhracat & Aylık CSV Bildirimleri',
                'detail' => sprintf('Süresi geçmiş %d adet ETBİS CSV bildirimi var. CSV raporunu indirip doğrulayarak derhal e-Devlet ETBİS portalına yükleyin.', $overdueCount),
                'action_label' => null,
            ];
        } elseif ($dueSoonCount > 0) {
            $checklist[] = [
                'key' => 'csv_deadlines',
                'status' => 'warning',
                'icon' => '⚠️',
                'title' => '31 Mart Yıllık E-İhracat & Aylık CSV Bildirimleri',
                'detail' => sprintf('Yaklaşan %d adet bildirim son tarihi bulunuyor. Aşağıdaki CSV dışa aktarım ve doğrulama araçlarıyla dosyanızı şimdiden hazırlayın.', $dueSoonCount),
                'action_label' => null,
            ];
        } else {
            $roleHint = $hasExportRole
                ? 'Yurt dışı satış yapan mağazalar için 31 Mart yıllık CSV takvimi izleniyor.'
                : 'Yaklaşan gecikmiş CSV bildirimi bulunmuyor.';
            $checklist[] = [
                'key' => 'csv_deadlines',
                'status' => 'ok',
                'icon' => '✅',
                'title' => '31 Mart Yıllık E-İhracat & Aylık CSV Bildirimleri',
                'detail' => $roleHint,
                'action_label' => null,
            ];
        }

        // 6. AHS Vendor Provider Status (when an AHS store exists or last status has error)
        $vendorStatus = $this->getVendorProviderStatus();
        if ($hasAhsRole || ($vendorStatus['status'] ?? '') === 'error') {
            $vStatus = (string) ($vendorStatus['status'] ?? 'warning');
            $checklist[] = [
                'key' => 'ahs_vendor_provider',
                'status' => $vStatus,
                'icon' => $vStatus === 'ok' ? '✅' : ($vStatus === 'error' ? '❌' : '⚠️'),
                'title' => 'Pazaryeri (AHS) Satıcı Veri Sağlayıcı Bağlantısı',
                'detail' => (string) ($vendorStatus['message'] ?? ''),
                'action_label' => null,
            ];
        }

        return $checklist;
    }

    private function assertCoreAvailable(): void
    {
        if (
            !self::isCoreAvailable()
            || $this->storeContextResolver === null
            || $this->configStorageAdapter === null
            || $this->vendorProviderAdapter === null
            || $this->crossBorderReportBuilder === null
            || $this->csvExporter === null
            || $this->csvValidator === null
            || $this->templateRegistry === null
            || $this->changeDetector === null
            || $this->complianceCalendar === null
            || $this->legacyQrScanner === null
            || $this->updater === null
        ) {
            throw new \RuntimeException(self::getCoreMissingMessage());
        }
    }

    /**
     * Scans Magento design config (`design/head/includes`, `design/footer/copyright`, etc.),
     * `cms_block`, and `cms_page` tables using ebsis-core `LegacyQrScanner` to locate
     * deprecated pre-2025 ETBIS QR code remnants.
     *
     * @return LegacyQrFinding[]
     */
    public function scanLegacyQrRemnants(?string $storeKey = null): array
    {
        $this->assertCoreAvailable();

        $findings = [];
        $connection = $this->resourceConnection->getConnection();
        $scopeFilter = null;

        if ($storeKey !== null && $storeKey !== '') {
            $scopeFilter = $this->storeContextResolver->resolveScope($storeKey);
        }

        // 1. Scan core_config_data design/header/footer HTML fields
        $configTable = $this->resourceConnection->getTableName('core_config_data');
        if ($connection->isTableExists($configTable)) {
            $select = $connection->select()
                ->from($configTable, ['scope', 'scope_id', 'path', 'value'])
                ->where('path IN (?)', [
                    'design/head/includes',
                    'design/footer/copyright',
                    'design/footer/absolute_footer',
                    'design/header/welcome',
                ])
                ->where('value IS NOT NULL')
                ->where("value <> ''");

            if ($scopeFilter !== null && $scopeFilter['scopeId'] > 0) {
                $scopedCondition = sprintf(
                    '(%s AND %s)',
                    $connection->quoteInto('scope = ?', (string) $scopeFilter['scopeType']),
                    $connection->quoteInto('scope_id = ?', (int) $scopeFilter['scopeId'])
                );
                $defaultCondition = sprintf(
                    '(%s AND scope_id = 0)',
                    $connection->quoteInto('scope = ?', ScopeConfigInterface::SCOPE_TYPE_DEFAULT)
                );
                $select->where($scopedCondition . ' OR ' . $defaultCondition);
            }

            foreach ($connection->fetchAll($select) as $row) {
                $source = sprintf('core_config_data:%s[%s:%d]', $row['path'], $row['scope'], (int) $row['scope_id']);
                foreach ($this->legacyQrScanner->scanHtml((string) $row['value'], $source) as $finding) {
                    $findings[] = $finding;
                }
            }
        }

        // 2. Scan cms_block table if Magento_Cms is installed
        $cmsBlockTable = $this->resourceConnection->getTableName('cms_block');
        if ($connection->isTableExists($cmsBlockTable)) {
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($cmsBlockTable, ['block_id', 'identifier', 'content'])
                    ->where('content IS NOT NULL')
            );
            foreach ($rows as $row) {
                $source = sprintf('cms_block:%s (ID %d)', (string) $row['identifier'], (int) $row['block_id']);
                foreach ($this->legacyQrScanner->scanHtml((string) $row['content'], $source) as $finding) {
                    $findings[] = $finding;
                }
            }
        }

        // 3. Scan cms_page table if Magento_Cms is installed
        $cmsPageTable = $this->resourceConnection->getTableName('cms_page');
        if ($connection->isTableExists($cmsPageTable)) {
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($cmsPageTable, ['page_id', 'identifier', 'content', 'layout_update_xml'])
            );
            foreach ($rows as $row) {
                $pageSource = sprintf('cms_page:%s (ID %d)', (string) $row['identifier'], (int) $row['page_id']);
                if (!empty($row['content'])) {
                    foreach ($this->legacyQrScanner->scanHtml((string) $row['content'], $pageSource) as $finding) {
                        $findings[] = $finding;
                    }
                }
                if (!empty($row['layout_update_xml'])) {
                    foreach ($this->legacyQrScanner->scanHtml((string) $row['layout_update_xml'], $pageSource . '[layout_xml]') as $finding) {
                        $findings[] = $finding;
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * Builds statutory compliance reminders via ebsis-core ComplianceCalendar.
     *
     * @return ReminderItem[]
     */
    public function getRemindersForStore(StoreContext $store, ?DateTimeImmutable $now = null): array
    {
        $this->assertCoreAvailable();

        $reference = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $scope = $this->storeContextResolver->resolveScope($store->storeKey);
        $leadDays = max(1, (int) ($this->scopeConfig->getValue(
            'ebsis_compliance/notifications/reminder_days_before',
            $scope['scopeType'],
            $scope['scopeId']
        ) ?: 15));

        $pendingChangeModels = [];
        foreach ($this->configStorageAdapter->getPendingChangeEvents($store->storeKey, 25) as $row) {
            try {
                $detectedAt = new DateTimeImmutable((string) ($row['detected_at'] ?? 'now'), new DateTimeZone('UTC'));
                $dueAt = new DateTimeImmutable((string) ($row['due_at'] ?? 'now'), new DateTimeZone('UTC'));
            } catch (\Throwable) {
                $detectedAt = $reference;
                $dueAt = $reference->modify('+30 days');
            }

            $pendingChangeModels[] = new ChangeEvent(
                storeKey: (string) $row['store_key'],
                field: (string) $row['field_name'],
                previousValue: $row['old_value'] ?? null,
                currentValue: $row['new_value'] ?? null,
                detectedAt: $detectedAt,
                dueAt: $dueAt,
                severity: (string) ($row['severity'] ?? ChangeEvent::SEVERITY_WARNING),
                description: sprintf('Pending 30-day ETBIS update for %s (%s)', (string) $row['field_name'], (string) $row['category'])
            );
        }

        return $this->complianceCalendar->buildReminders($store, $reference, $pendingChangeModels, $leadDays);
    }

    /**
     * Checks the signed EBSIS release manifest via ebsis-core Updater against
     * installed module, PHP, Magento, and ebsis-core versions.
     *
     * @return array<string, mixed>
     */
    public function checkForUpdates(): array
    {
        $this->assertCoreAvailable();

        $installedMeta = $this->getInstalledPackageMeta();
        $installedVersion = (string) ($installedMeta['version'] ?? '0.1.0');
        $installedCoreVersion = $this->resolveInstalledCoreVersion();
        $channel = (string) ($this->scopeConfig->getValue(
            'ebsis_compliance/updates/channel',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        ) ?: Channel::CHANNEL_STABLE);
        $checkedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);

        try {
            $check = $this->updater->checkForUpdate(
                currentVersion: $installedVersion,
                platform: 'magento2',
                channel: $channel,
                currentPhpVersion: PHP_VERSION,
                currentPlatformVersion: $this->productMetadata->getVersion(),
                currentCoreVersion: $installedCoreVersion
            );

            $entry = (array) ($check['manifest_entry'] ?? []);
            $result = [
                'status' => 'ok',
                'checked_at' => $checkedAt,
                'channel' => $channel,
                'installed_version' => $installedVersion,
                'latest_version' => (string) ($check['latest_version'] ?? $installedVersion),
                'update_available' => (bool) ($check['update_available'] ?? false),
                'compatible' => (bool) ($check['compatible'] ?? true),
                'incompatibility_reasons' => (array) ($check['incompatibility_reasons'] ?? []),
                'requires_migration' => (bool) ($check['requires_migration'] ?? false),
                'download_url' => (string) ($entry['download_url'] ?? ''),
                'sha256' => (string) ($entry['sha256'] ?? ''),
                'changelog_url' => (string) ($entry['changelog_url'] ?? ''),
                'notes' => (string) ($entry['notes'] ?? ''),
            ];
        } catch (\Throwable $e) {
            $this->logger->warning('Ebsis_Compliance: Update manifest check failed: ' . $e->getMessage());
            $result = [
                'status' => 'error',
                'checked_at' => $checkedAt,
                'channel' => $channel,
                'installed_version' => $installedVersion,
                'latest_version' => $installedVersion,
                'update_available' => false,
                'error' => $e->getMessage(),
            ];
        }

        $this->configStorageAdapter->set(StoreContextResolver::KEY_DEFAULT, 'last_update_check', $result);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function getInstalledPackageMeta(): array
    {
        $metaPath = dirname(__DIR__) . '/package-meta.json';
        if (!is_file($metaPath)) {
            return ['package' => 'ebsis/magento2-compliance', 'version' => '0.1.0'];
        }

        $decoded = json_decode((string) file_get_contents($metaPath), true);
        return is_array($decoded) ? $decoded : ['package' => 'ebsis/magento2-compliance', 'version' => '0.1.0'];
    }

    /**
     * Resolves the actually installed ebsis/core runtime version from EBSIS_CORE_VERSION
     * or Composer\InstalledVersions rather than relying on static min_core_version metadata.
     */
    private function resolveInstalledCoreVersion(): ?string
    {
        if (defined('EBSIS_CORE_VERSION')) {
            $version = trim((string) constant('EBSIS_CORE_VERSION'));
            if ($version !== '') {
                return ltrim($version, 'vV');
            }
        }

        if (
            class_exists(\Composer\InstalledVersions::class)
            && \Composer\InstalledVersions::isInstalled('ebsis/core')
        ) {
            $raw = \Composer\InstalledVersions::getPrettyVersion('ebsis/core')
                ?? \Composer\InstalledVersions::getVersion('ebsis/core');
            if (is_string($raw) && trim($raw) !== '') {
                $clean = ltrim(trim($raw), 'vV');
                if (preg_match('/^(\d+\.\d+\.\d+)/', $clean, $matches) === 1) {
                    return $matches[1];
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getLastUpdateCheck(): array
    {
        $cached = $this->configStorageAdapter->get(StoreContextResolver::KEY_DEFAULT, 'last_update_check', []);
        return is_array($cached) ? $cached : [];
    }

    /**
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable, 2: string, 3: int, 4: int}
     */
    private function resolvePeriodRange(string $reportType, string $period): array
    {
        $clean = trim($period);
        $utc = new DateTimeZone('UTC');

        if ($reportType === self::REPORT_CROSS_BORDER) {
            if (!preg_match('/^\d{4}$/', $clean)) {
                $clean = (string) ((int) (new DateTimeImmutable('now', $utc))->format('Y') - 1);
            }
            $year = (int) $clean;
            return [
                new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year), $utc),
                new DateTimeImmutable(sprintf('%04d-12-31 23:59:59', $year), $utc),
                (string) $year,
                $year,
                12,
            ];
        }

        if (!preg_match('/^(\d{4})-(\d{2})$/', $clean, $matches)) {
            $prevMonth = new DateTimeImmutable('first day of last month', $utc);
            $year = (int) $prevMonth->format('Y');
            $month = (int) $prevMonth->format('m');
            $clean = sprintf('%04d-%02d', $year, $month);
        } else {
            $year = (int) $matches[1];
            $month = (int) $matches[2];
        }

        $from = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), $utc);
        $to = new DateTimeImmutable($from->format('Y-m-t') . ' 23:59:59', $utc);

        return [$from, $to, $clean, $year, $month];
    }
}
