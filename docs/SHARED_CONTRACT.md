# EBSIS Ortak Entegrasyon Sözleşmesi (Shared Contract)

Bu belge, `ebsis/core` paketi ile 4 e-ticaret platform adaptörü (OpenCart 3.x/4.x, Magento 2, PrestaShop 8.x/9.x, WordPress/WooCommerce) arasındaki kesin PHP arayüz ve veri sözleşmesini tanımlar.

## 1. Paket, Sürüm ve Kanonik Platform Tablosu

- **Composer Paket Adı:** `ebsis/core`
- **Kanonik Sürüm:** `0.1.0` (`min_core_version: "0.1.0"`, platform `composer.json` bağımlılığı `"ebsis/core": "^0.1"`)
- **PSR-4 Namespace:** `Ebsis\Core\` → `ebsis-core/src/`
- **Minimum PHP Sürümü:** `PHP >= 8.1` (sıfır zorunlu harici bağımlılık; `ext-json`, `ext-mbstring` önerilir)
- **Composer Olmadan Yükleme:**
  ```php
  require_once '/path/to/ebsis-core/src/autoload.php';
  ```

### Kanonik `platform` / `package` ve Paketleme Eşleştirme Tablosu

Tüm `manifest.json`, `package-meta.json`, `composer.json` ve dağıtım betikleri aşağıdaki kanonik adları ve `0.1.0` sürümünü kullanmalıdır:

| Kanonik `platform` | Kanonik `package` | Sürüm | `min_core_version` | Dağıtım ZIP Kökü & `ebsis-core` Hedef Yolu |
| --- | --- | --- | --- | --- |
| `core` | `ebsis/core` | `0.1.0` | `0.1.0` | — (çekirdek kütüphane) |
| `opencart-3x` | `ebsis/opencart-3x` | `0.1.0` | `0.1.0` | `(root)` → `upload/system/library/ebsis-core/` |
| `opencart-4x` | `ebsis/opencart-4x` | `0.1.0` | `0.1.0` | `(root)` → `system/library/ebsis-core/` |
| `magento2` | `ebsis/magento2-compliance` | `0.1.0` | `0.1.0` | `(root)` → `lib/ebsis-core/` |
| `prestashop` | `ebsis/prestashop-compliance` | `0.1.0` | `0.1.0` | `ebsiscompliance/` → `ebsiscompliance/vendor/ebsis/core/` |
| `wordpress-woocommerce` | `ebsis/woocommerce-compliance` | `0.1.0` | `0.1.0` | `ebsis-compliance/` → `ebsis-compliance/vendor/ebsis/core/` |

---

## 2. Sözleşme Arayüzleri (`Ebsis\Core\Contracts\`)

### `StoreRepositoryInterface`
```php
namespace Ebsis\Core\Contracts;

use Ebsis\Core\Models\StoreContext;

interface StoreRepositoryInterface
{
    /** @return StoreContext[] */
    public function getStores(): array;

    public function getStore(string $storeKey): ?StoreContext;

    /** @return StoreContext[] */
    public function getActiveStores(): array;
}
```

### `OrderProviderInterface`
```php
namespace Ebsis\Core\Contracts;

use Ebsis\Core\Models\OrderRecord;

interface OrderProviderInterface
{
    /** @return OrderRecord[] */
    public function getOrders(string $storeKey, \DateTimeImmutable $from, \DateTimeImmutable $to): array;
}
```

### `ConfigStorageInterface`
```php
namespace Ebsis\Core\Contracts;

use Ebsis\Core\Models\ConfigSnapshot;

interface ConfigStorageInterface
{
    public function get(string $storeKey, string $key, mixed $default = null): mixed;

    public function set(string $storeKey, string $key, mixed $value): void;

    public function getLatestSnapshot(string $storeKey): ?ConfigSnapshot;

    public function saveSnapshot(ConfigSnapshot $snapshot): void;

    /** @return ConfigSnapshot[] */
    public function getAllSnapshots(string $storeKey): array;
}
```

> **`__global__` Kapsam Sözleşmesi (Zorunlu):** `MigrationRunner` (`MigrationRunner::STORAGE_SCOPE = '__global__'`) ve global `TemplateRegistry` custom CSV override kayıtları, mağaza dışı sistem ayarlarını saklamak için `storeKey` parametresine `'__global__'` değerini gönderir. Tüm platform `ConfigStorageInterface` adaptörleri `get('__global__', ...)` ve `set('__global__', ...)` çağrılarını hata fırlatmadan global/varsayılan kapsamda (ör. OpenCart `store_id = 0` veya ayrı global satır, Magento `default` scope, PrestaShop global konfigürasyon, WordPress `wp_options` / network `sitemeta`) kalıcı olarak desteklemek zorundadır.

### `ExchangeRateProviderInterface`
```php
namespace Ebsis\Core\Contracts;

interface ExchangeRateProviderInterface
{
    public function convertToTry(float $amount, string $currencyCode, \DateTimeImmutable $date): float;

    public function getRate(string $currencyCode, \DateTimeImmutable $date): float;
}
```

### `VendorProviderInterface`
```php
namespace Ebsis\Core\Contracts;

use Ebsis\Core\Models\VendorSummaryRecord;

interface VendorProviderInterface
{
    /** @return VendorSummaryRecord[] */
    public function getVendors(string $storeKey, \DateTimeImmutable $from, \DateTimeImmutable $to): array;
}
```

### `UpdateFeedClientInterface`
```php
namespace Ebsis\Core\Contracts;

interface UpdateFeedClientInterface
{
    /** @return array<string, mixed> */
    public function fetchManifest(string $channel = 'stable'): array;
}
```

---

## 3. Model Sınıfları (`Ebsis\Core\Models\`)

- `StoreContext`
  - Geçerli roller: `'hs'`, `'hs_export'`, `'ahs'`, `'infrastructure'` (`StoreContext::ROLE_HS`, `ROLE_HS_EXPORT`, `ROLE_AHS`, `ROLE_INFRASTRUCTURE`)
  - Metotlar: `requiresAnnualCrossBorderReport()`, `requiresMonthlyCsvReport()`, `mapPaymentMethod()`, `mapCarrier()`, `fromArray()`, `toArray()`
- `OrderRecord`
  - Durum sabitleri: `STATUS_COMPLETED`, `STATUS_CANCELLED`, `STATUS_REFUNDED`, `STATUS_PARTIALLY_REFUNDED`
  - Metotlar: `isCancelled()`, `isCrossBorder()`, `getNetAmount()`, `fromArray()`, `toArray()`
- `CrossBorderSummaryRow`: `toTemplateRow()`, `toArray()`
- `ConfigSnapshot`: `fromStoreContext()`, `getFingerprint()`, `fromArray()`, `toArray()`
- `ChangeEvent`: `getRemainingDays()`, `isOverdue()`, `toArray()`
- `VendorSummaryRecord`: `toTemplateRow()`, `toArray()`
- `ComplianceAlert`: `toArray()`
- `ReminderItem`: `toArray()`
- `LegacyQrFinding`: `toArray()`

---

## 4. Servis Sınıfları (`Ebsis\Core\Services\`)

- `CrossBorderReportBuilder(OrderProviderInterface $orderProvider, ExchangeRateProviderInterface $exchangeRateProvider)`
  - `buildForStore(StoreContext $store, int $year): array`
  - `buildPerStore(array $stores, int $year): array`
  - `buildConsolidatedByVkn(array $stores, int $year): array`
  - `toTemplateRows(array $rows): array`
- `CsvExporter`
  - `export(TemplateDefinition $template, array $rows, ?string $delimiterOverride = null, ?bool $includeBomOverride = null, string $lineEnding = "\n"): string`
  - `exportRaw(array $headers, array $rows, string $delimiter = ',', bool $includeBom = false, array $numericFlags = [], string $lineEnding = "\n"): string`
- `CsvValidator(?CodeListLoader $codeListLoader = null)`
  - `validate(string $csvContent, TemplateDefinition $template, ?string $delimiterOverride = null): array`
  - `validateFile(string $filePath, TemplateDefinition $template, ?string $delimiterOverride = null): array`
- `ChangeDetector(?ConfigStorageInterface $storage = null, int $notificationWindowDays = 30)`
  - `detectChanges(?ConfigSnapshot $previous, ConfigSnapshot $current, ?\DateTimeImmutable $detectedAt = null): array`
  - `detectForStore(StoreContext $store, ?\DateTimeImmutable $detectedAt = null, bool $persistSnapshot = false): array`
- `ComplianceCalendar(?CodeListLoader $codeListLoader = null, ?ConfigStorageInterface $storage = null)`
  - `getAnnualCrossBorderDeadline(int $reportYear): \DateTimeImmutable`
  - `getMonthlyCsvDeadline(int $periodYear, int $periodMonth): \DateTimeImmutable`
  - `getChangeNotificationDeadline(\DateTimeImmutable $changeDate): \DateTimeImmutable`
  - `buildReminders(StoreContext $store, \DateTimeImmutable $now, array $pendingChanges = [], int $dueSoonThresholdDays = 15): array`
  - `buildAlerts(StoreContext $store, \DateTimeImmutable $now, array $pendingChanges = []): array`
  - `markSubmitted(string $storeKey, string $reminderId, string $payloadForHash, string $note = '', ?\DateTimeImmutable $submittedAt = null): array`
  - `getSubmissionArchive(string $storeKey): array`
  - `getPenaltyReference(int $year): array`
- `LegacyQrScanner`
  - `scanHtml(string $html, string $source = 'inline'): array`
  - `scanFiles(array $filePaths): array`
  - `hasLegacyQrArtifacts(string $html): bool`
- `TemplateRegistry(?string $templatesDirectory = null, ?ConfigStorageInterface $storage = null)`
  - `listTemplateIds(): array`
  - `getBuiltIn(string $templateId): TemplateDefinition`
  - `get(string $templateId, ?string $storeKey = null): TemplateDefinition`
  - `importCustomCsvHeader(string $templateId, string $sampleCsvContent, ?string $storeKey = null, ?string $customVersion = null, array $columnKeyOverrides = []): TemplateDefinition`
  - `clearCustomOverride(string $templateId, ?string $storeKey = null): void`
- `Updater(UpdateFeedClientInterface $feedClient, ?MigrationRunner $migrationRunner = null)`
  - `checkForUpdate(string $currentVersion, string $platform = 'core', string $channel = 'stable', ?string $currentPhpVersion = null, ?string $currentPlatformVersion = null, ?string $currentCoreVersion = null): array`
  - `verifyArtifactChecksum(string $filePath, string $expectedSha256): bool`
  - `verifyContentChecksum(string $content, string $expectedSha256): bool`
  - `runPendingMigrations(?string $targetVersion = null): array`

---

## 5. Sürüm Geçişi / Migration (`Ebsis\Core\Updater\`)

```php
namespace Ebsis\Core\Updater;

use Ebsis\Core\Contracts\ConfigStorageInterface;

interface MigrationInterface
{
    public function getId(): string;
    public function getVersion(): string;
    public function getDescription(): string;
    public function up(ConfigStorageInterface $storage): void;
    public function down(ConfigStorageInterface $storage): void;
}
```

- `MigrationRunner(ConfigStorageInterface $storage, array $migrations = [])`
  - `register(MigrationInterface $migration): void`
  - `getAppliedMigrations(): array`
  - `getPendingMigrations(?string $targetVersion = null): array`
  - `migrate(?string $targetVersion = null, ?\DateTimeImmutable $now = null): array`
  - `rollbackLast(): ?string`

---

## 6. Şema ve Güncelleme Manifest Sözleşmesi

- Şablonlar: `ebsis-core/schemas/templates/{cross_border_annual,ahs_monthly_vendors,ahs_monthly_metrics,infrastructure_monthly}.json`
- Kod listeleri: `ebsis-core/schemas/codes/{countries,tr_provinces,payment_methods,carriers,roles,deadlines}.json`
- Güncelleme manifest zorunlu alanları (`updates/manifest.example.json`):
  `package`, `platform`, `version`, `min_php`, `min_platform_version`, `min_core_version`, `released_at`, `channel`, `download_url`, `sha256`, `changelog_url`, `notes`, `requires_migration`
- **HTTPS Güvenlik Kuralı:** `manifest.schema.json` ve `Updater::assertManifestEntryValid()` uyarınca `download_url` zorunlu olarak, `changelog_url` ise dolu olduğu sürece `https://` şeması ile başlamalıdır (`http://` ve `file://` reddedilir).
