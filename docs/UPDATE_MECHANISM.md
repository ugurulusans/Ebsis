# Güncellenebilirlik (Updatable) ve Sürüm Geçiş Mekanizması

ETBİS mevzuatı, ceza tutarları, kod listeleri ve CSV şablon sütunları Ticaret Bakanlığı tarafından dönemsel olarak güncellenebilir. EBSIS bu nedenle **üç katmanlı sürümleme** uygular:

1. **Çekirdek Sürümü (`core_version`):** `ebsis-core` SemVer sürümü (ör. `0.1.0`).
2. **Platform Adaptör Sürümü (`adapter_version`):** Her platform paketinin kendi SemVer sürümü (ör. OpenCart 4 için `0.1.0`).
3. **Şema / Kod Listesi Sürümü (`schema_version`):** `schemas/templates/*.json` ve `schemas/codes/*.json` dosyalarının bağımsız sürümü (ör. `2026.12.1`).

---

## 1. Uzak / Yerel Manifest Sözleşmesi

Güncelleme denetimleri `updates/manifest.schema.json` şemasına uyan bir `manifest.json` dosyası üzerinden yapılır (örnek: `updates/manifest.example.json`).

### Desteklenen Besleme Türleri
- **Uzak HTTPS Manifest:** Üretici güncelleme sunucusu veya kurumsal CDN (yalnızca `https://` önerilir).
- **Yerel Dosya Manifest:** İnternet çıkışı kısıtlı sunucular veya manuel yükleme senaryoları için `file://` / yerel dizin yolu.

### Güvenlik ve Bütünlük Kontrolleri
- `Updater::checkForUpdate()` şu kontrolleri yürütür:
  1. SemVer karşılaştırması (`version_compare` / `SemVer::compare`).
  2. Minimum PHP sürümü ve platform uyumluluk aralığı (`min_php`, `min_platform_version`, `max_platform_version`).
  3. İndirilen paketin **SHA-256** özet doğrulaması (`Updater::verifyArtifactChecksum()`).
  4. Kritik mevzuat değişikliği (`security_or_regulatory_critical: true`) varsa yönetici panelinde öncelikli uyarı gösterimi.

---

## 2. Migration / Upgrade Kancaları

### Çekirdek (`ebsis-core`)
`Ebsis\Core\Updater\MigrationRunner`, `Ebsis\Core\Updater\MigrationInterface` uygulayan geçiş sınıflarını sürüm sırasıyla yürütür:
- Her geçiş benzersiz `getVersion()` ve `getId()` taşır.
- Çalıştırılan geçişler `ConfigStorageInterface` üzerinde kaydedilir (**idempotent** — aynı geçiş iki kez çalışmaz).
- `down()` desteğiyle geriye alınabilir (rollback) geçişler tanımlanabilir.

### Platform Bazlı Upgrade Akışları
- **OpenCart 3.x / 4.x:** Yönetici eklenti ekranında veya kurulum sonrasında `ModelExtensionModuleEbsisCompliance::upgrade($fromVersion, $toVersion)` tetiklenir.
- **Magento 2:** Declarative Schema (`etc/db_schema.xml`) + yeni `Setup/Patch/Data/*` sınıfları `bin/magento setup:upgrade` ile otomatik uygulanır.
- **PrestaShop 8/9:** `upgrade/upgrade-X.Y.Z.php` dosyaları PrestaShop'un yerleşik modül yükseltme motoru tarafından çalıştırılır.
- **WordPress / WooCommerce:**
  - `pre_set_site_transient_update_plugins` ve `plugins_api` filtreleriyle WordPress Eklentiler ekranına doğrudan güncelleme bildirimi düşer.
  - Sürüm değiştiğinde `Ebsis_WP_Migration_Runner::maybe_upgrade()` çalışır.

---

## 3. Şablon ve Kod Listesi Canlı Güncellemesi (Kod Değiştirmeden)

Ticaret Bakanlığı CSV sütun başlığını veya ayraç kuralını değiştirdiğinde kullanıcı eklenti güncellemesini beklemek zorunda kalmaz:
1. e-Devlet → ETBİS üzerinden güncel boş `.csv` şablonunu indirir.
2. Platform yönetim panelindeki **EBSIS → Şablon Yönetimi** ekranından bu boş CSV'yi yükler.
3. `TemplateRegistry::importCustomCsvHeader()` başlıkları ve ayracı ayrıştırır, mağaza veya global kapsamda sürümlü bir `custom_override` olarak kaydeder.
4. `CsvExporter` ve `CsvValidator` bundan sonra bu güncel şablonla çalışır.
