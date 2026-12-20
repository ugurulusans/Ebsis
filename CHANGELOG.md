# Değişiklik Günlüğü (CHANGELOG)

Bu proje [Keep a Changelog](https://keepachangelog.com/tr/1.1.0/) biçimini ve [Semantik Sürümleme (SemVer)](https://semver.org/lang/tr/) kurallarını takip eder.

## [0.1.0] - 2026-12-20

### Eklendi
- **ebsis-core (v0.1.0):**
  - PSR-4 PHP 8.1+ çekirdek paketi (`Ebsis\Core\`).
  - Model katmanı (`Ebsis\Core\Models\`): `StoreContext`, `OrderRecord`, `CrossBorderSummaryRow`, `ConfigSnapshot`, `ChangeEvent`, `VendorSummaryRecord`, `ComplianceAlert`, `ReminderItem`, `LegacyQrFinding`.
  - Sürümlü ETBİS kod listeleri (`countries.json` [249 ISO 3166-1 ülke, TR+EN], `tr_provinces.json` [81 il], `payment_methods.json` [yaygın kısa kod/alias desteği], `carriers.json`, `roles.json`, `deadlines.json`) ve şablon şemaları (`cross_border_annual.json`, `ahs_monthly_vendors.json`, `ahs_monthly_metrics.json`, `infrastructure_monthly.json`).
  - Servisler (`Ebsis\Core\Services\`): `CrossBorderReportBuilder` (string-safe VKN konsolidasyonu ve `storeKey + orderId` tekilleştirme), `CsvExporter` (başlık ve veri formül koruması), `CsvValidator` (RFC4180 çok satırlı tırnaklı alan ayrıştırması, sıkı sayısal doğrulama ve ödeme yöntemi uyarısı), `ChangeDetector` (`databaseCountry` ve önemli `extra` alanları dahil 30 günlük takip), `ComplianceCalendar`, `LegacyQrScanner`, `TemplateRegistry` (sütun sırası değişse dahi başlık adıyla eşleştirme), `Updater` (HTTPS ve tekil manifest kanal zorunluluğu).
  - Güncelleme geçişleri (`Ebsis\Core\Updater\`): `MigrationInterface`, `MigrationRunner` (opsiyonel transaction sarmalayıcı ve ayrıntılı hata raporlama).
  - Composer gerektirmeyen PSR-4 yükleyici: `ebsis-core/src/autoload.php`.
- **Açık Kaynak & Tek-ZIP Dağıtım:**
  - `LICENSE` (MIT), `CONTRIBUTING.md`, `SECURITY.md`, son kullanıcı dostu 3 adımlı tek-ZIP kurulum rehberli `README.md`.
  - `.github/workflows/release.yml` (tag push'unda PHP 8.2 testleri + hazır tek-ZIP paketler + `dist/manifest.json` GitHub Release yayını).
  - `scripts/build-packages.sh` gerçek tek-ZIP üretimi, `autoload.php` iç doğrulaması ve gerçek SHA-256 ile `dist/manifest.json` üretimi.
  - Destek araçları: `MoneyHelper`, `CsvSanitizer`, `JsonHelper`, `PiiMasker`.
  - Bağımsız çalışabilir doğrulama paketi (`ebsis-core/tests/run.php`) ve PHPUnit yapılandırması.
- **Platform Adaptörleri (v0.1.0):**
  - `platforms/opencart/opencart-3x` (OCMOD + `upload/` + `store_id` multistore).
  - `platforms/opencart/opencart-4x` (`install.json` + Event sistemi + `store_id` multistore).
  - `platforms/magento` (Magento 2.4.x / Adobe Commerce modülü, `db_schema.xml`, Data Patch, website/store scope).
  - `platforms/prestashop` (PrestaShop 8.x/9.x modülü, Symfony `services.xml`, `Shop` multistore, `upgrade/` scriptleri).
  - `platforms/wordpress-woocommerce` (WooCommerce HPOS uyumlu eklenti, Multisite + profil bazlı multistore, `pre_set_site_transient_update_plugins` güncelleme kancası, migrasyon runner).
- **Güncelleme ve Dağıtım Altyapısı:**
  - `updates/manifest.schema.json` ve `updates/manifest.example.json`.
  - `scripts/build-packages.sh`, `scripts/validate-all.php` ve `scripts/validate_static.py`.
  - Mevzuat, mimari, multistore, güncelleme, şablon ve sürüm dokümantasyonu (`docs/`).
