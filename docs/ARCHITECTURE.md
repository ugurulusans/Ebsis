# EBSIS Mimari Tasarımı

## 1. Katmanlı Mimari (Hexagonal / Ports & Adapters)

EBSIS, mevzuat iş kurallarını e-ticaret platformlarının spesifik API'lerinden tamamen izole eder:

```text
+-------------------------------------------------------------------+
|  Platform Adaptörleri                                             |
|  [OpenCart 3/4]  [Magento 2]  [PrestaShop 8/9]  [WooCommerce]     |
|  - Admin UI / Menü / Yetki (ACL)                                  |
|  - StoreRepositoryInterface, OrderProviderInterface               |
|  - ConfigStorageInterface, UpdateFeedClientInterface              |
+---------------------------------+---------------------------------+
                                  | PSR-4 (Ebsis\Core\*)
                                  v
+-------------------------------------------------------------------+
|  ebsis-core (Platformdan Bağımsız PHP 8.1+ Çekirdek)              |
|                                                                   |
|  [Models]        StoreContext, OrderRecord, ConfigSnapshot,       |
|                  ChangeEvent, CrossBorderSummaryRow, ...          |
|  [Services]      CrossBorderReportBuilder, CsvExporter,           |
|                  CsvValidator, ChangeDetector,                    |
|                  ComplianceCalendar, LegacyQrScanner,             |
|                  TemplateRegistry, Updater                        |
|  [Updater]       MigrationInterface, MigrationRunner              |
|  [Schema]        Sürümlü JSON Şablonlar & ETBİS Kod Listeleri     |
|  [Support]       MoneyHelper, CsvSanitizer, JsonHelper, PiiMasker |
+-------------------------------------------------------------------+
```

## 2. Çekirdek Bileşenler

### Model Katmanı (`ebsis-core/src/Models/`)
- `StoreContext`: Mağazanın kimliği (`storeKey`), üst kapsamı (website/shop_group/blog), VKN/TCKN, MERSİS, KEP, alan adı, ETBİS rolü (`hs`, `hs_export`, `ahs`, `infrastructure`), temel para birimi, aktif ödeme ve kargo eşleştirmeleri.
- `OrderRecord`: Platform siparişinin normalize edilmiş, PII içermeyen mali özeti (sipariş ID, mağaza ID, tarih, hedef ülke ISO kodu, ödeme yöntemi kodu, para birimi, brüt/net tutar, iade/kısmi iade tutarı, iptal durumu, yurt dışı bayrağı).
- `CrossBorderSummaryRow`: Yıl + mağaza (veya konsolide VKN) + hedef ülke + ödeme yöntemi kırılımında sipariş adedi, brüt hacim, iade düşümü, net hacim (TRY).
- `ConfigSnapshot` & `ChangeEvent`: İki yapılandırma anlık görüntüsü arasındaki farklar ve 30 günlük ETBİS bildirim son tarihleri.
- `VendorSummaryRecord`: AHS (pazaryeri) modundaki satıcı özet satırı.
- `ComplianceAlert`, `ReminderItem`, `LegacyQrFinding`: Panel uyarıları, yasal takvim maddeleri ve eski karekod bulguları.

### Sözleşme Katmanı (`ebsis-core/src/Contracts/`)
Her platform adaptörü şu arayüzleri kendi veri erişim mekanizmasıyla uygular:
- `StoreRepositoryInterface`: Aktif mağaza bağlamlarını (`StoreContext[]`) listeler.
- `OrderProviderInterface`: Tarih aralığı ve mağaza kimliğine göre `OrderRecord` akışı/listesi üretir.
- `ConfigStorageInterface`: Mağaza bazlı ayarları, `ConfigSnapshot` geçmişini, bildirim arşiv kayıtlarını ve custom şablonları saklar.
- `ExchangeRateProviderInterface`: Dövizli siparişleri (USD, EUR vb.) TRY'ye çevirir (TCMB/özel kur sağlayıcı takılabilir).
- `VendorProviderInterface`: Pazaryeri (AHS) senaryosunda satıcı listesini verir.
- `UpdateFeedClientInterface`: Yerel veya uzak `manifest.json` içeriğini getirir.

### Servis Katmanı (`ebsis-core/src/Services/`)
1. `CrossBorderReportBuilder`:
   - Yalnızca hedef yılı (`YYYY-01-01` – `YYYY-12-31`) ve sınır ötesi (`isCrossBorder()`) siparişleri kapsar.
   - Tamamen iptal edilmiş siparişleri hariç tutar; tam veya kısmi iadeleri net satış hacminden düşer (negatif satır oluşmasını güvenli biçimde engeller/uyarı üretir).
   - Çoklu mağaza için hem **mağaza bazlı ayrı rapor** hem de **VKN bazlı konsolide rapor** üretir.
2. `CsvExporter`:
   - Ondalık ayracı her zaman nokta (`.`) olarak biçimlendirir (`100000.25`).
   - Veri satırı yoksa yalnızca başlık satırından oluşan tek satırlık CSV üretir (ETBİS boş ay kuralı).
   - RFC 4180 güvenli kaçış + CSV Formül Enjeksiyonu (DDE: `=`, `+`, `-`, `@`, `\t`, `\r`) koruması (`CsvSanitizer`) uygular.
   - İsteğe bağlı UTF-8 BOM ve ayraç (`,` veya `;`) yapılandırması sunar.
3. `CsvValidator`:
   - Yükleme öncesi başlık uyumu, sütun sayısı, boş satır yasağı, zorunlu alan kontrolü, virgüllü ondalık tespiti (`123,45` hatası), ISO ülke kodu / 81 il kodu / tarih formatı ve VKN(10 hane)/TCKN(11 hane) biçim kontrolü yapar.
   - Kullanıcının e-Devlet'ten içeri aktardığı özel şablon başlıklarını destekler.
4. `ChangeDetector`:
   - Önceki ve güncel `ConfigSnapshot` nesnelerini karşılaştırır (`domain`, `kep`, `vkn_tckn`, `mersis`, `role`, `payment_providers`, `carriers`, `infrastructure_provider`, `mobile_apps`).
   - Her değişiklik için tespit tarihine **+30 gün** ekleyerek `ChangeEvent` üretir.
5. `ComplianceCalendar`:
   - Mağazanın ETBİS rolüne göre yaklaşan yasal son tarihleri hesaplar: 31 Mart yıllık e-ihracat, aylık son gün 24:00 (AHS/Altyapı) ve bekleyen 30 günlük değişiklik bildirimleri.
   - Bildirim tamamlandığında SHA-256 içerik özetiyle (hash) arşiv kaydı oluşturur.
6. `LegacyQrScanner`:
   - Tema/footer HTML veya şablon dosyalarında eski `etbis.eticaret.gov.tr`, `etbis.ticaret.gov.tr`, `ETBIS` QR görsel/script kalıntılarını tarar ve temizleme önerisi üretir.
7. `TemplateRegistry`:
   - `schemas/templates/*.json` dosyalarını sürümüyle yükler.
   - Kullanıcının e-Devlet'ten indirdiği boş CSV dosyasının başlık satırını ve ayracını analiz ederek sürümlü override şablonu oluşturur.
8. `Updater` & `MigrationRunner`:
   - SemVer karşılaştırması, manifest doğrulama, SHA-256 checksum doğrulaması ve idempotent sürüm geçişleri.

## 3. Güvenlik ve KVKK İlkeleri

- **En Az Veri (Data Minimization):** Sınır ötesi satış hacmi hesaplamasında müşteri adı, TCKN, adres, e-posta, telefon gibi PII alanları çekirdeğe alınmaz.
- **CSV Formula Injection Koruması:** Metin alanları `=`, `+`, `-`, `@` ile başlıyorsa güvenli önek ile etkisizleştirilir (sayısal alanlar hariç).
- **Sağlıklı Arşivleme:** Bildirildi olarak işaretlenen CSV çıktılarının yalnızca özet metadata + SHA-256 hash bilgisi saklanır; gereksiz ham veri yığılması önlenir.
