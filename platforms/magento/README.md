# Ebsis_Compliance — Magento 2 / Adobe Commerce 2.4.x ETBİS Uyum Modülü

Türkiye Ticaret Bakanlığı **ETBİS (Elektronik Ticaret Bilgi Sistemi)** bildirim, 30 günlük değişiklik takibi, CSV dışa aktarım/doğrulama ve 2025 sonrası eski karekod kalıntı temizleme modülü (`ebsis/magento2-compliance`).

---

## Mevzuat Kuralları ve Tasarım İlkeleri

1. **Açık ETBİS API'si Yoktur:** Standart Hizmet Sağlayıcı (HS) bildirimleri için kamuya açık ETBİS API'si bulunmamaktadır. Bu modül hiçbir sahte API endpoint'ine bağlanmaz; şirket/KEP/ödeme/kargo/alan adı kayıtları **e-Devlet** üzerinden yapılır, toplu veriler **CSV** olarak dışa aktarılıp ETBİS portalına yüklenir.
2. **ETBİS Karekod (QR) Uygulaması Sona Erdi:** Karekod uygulaması Ağustos/Eylül 2025 itibarıyla sonlandırılmıştır. Modül karekod üretmez; bunun yerine CMS blokları (`cms_block`), CMS sayfaları (`cms_page`) ve tema tasarım ayarlarındaki (`design/head/includes`, `design/footer/copyright` vb.) eski karekod/script kalıntılarını bulan **Legacy QR Remnant Scanner** sunar.
3. **Desteklenen ETBİS Rolleri:**
   - `hs`: Standart Hizmet Sağlayıcı (e-Devlet kaydı + 30 günlük değişiklik bildirim takibi)
   - `hs_export`: Yurt Dışına Satış Yapan HS (her yıl **31 Mart**'a kadar ülke × ödeme yöntemi yıllık CSV)
   - `ahs`: Aracı Hizmet Sağlayıcı / Pazaryeri (aylık satıcı CSV bildirimi — genişletilebilir `VendorProviderAdapter` ile)
   - `infrastructure`: E-Ticaret Altyapı Sağlayıcı (aylık hizmet verilen siteler CSV bildirimi)
4. **CSV Kuralları:** Ondalık ayracı kesinlikle nokta (`.`) olarak üretilir ve doğrulanır. İşlem bulunmayan boş dönemlerde başlıklı tek satır CSV üretilir.
5. **30 Günlük Değişiklik Uyarısı:** KEP adresi, aktif ödeme yöntemleri, aktif kargo yöntemleri, alan adları (`web/secure/base_url`), MERSİS/VKN veya rol değişikliklerinde `ConfigChangedObserver` ve günlük cron anında fark tespiti yapıp 30 günlük son tarih üretir.

---

## Gereksinimler

- PHP **8.1+**
- Magento Open Source veya Adobe Commerce **2.4.4 – 2.4.8**
- `ebsis/core` (`^0.1`, Composer ile veya `lib/ebsis-core/src/autoload.php` / `ebsis-core/src/autoload.php` fallback ile)
- Kanonik platform kimliği: `magento2` (paket sürümü `0.1.0`)

---

## Kurulum

### 1. Composer ile (Önerilen)

```bash
composer require ebsis/core ebsis/magento2-compliance
bin/magento module:enable Ebsis_Compliance
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
```

### 2. Manuel (`app/code/Ebsis/Compliance`) Kurulum

1. Bu dizinin içeriğini `app/code/Ebsis/Compliance/` altına kopyalayın.
2. Paketlenmiş `lib/ebsis-core/src/autoload.php` veya monorepo yan dizini `ebsis-core/src/autoload.php` mevcutsa `registration.php` otomatik olarak fallback yükleyicisini devreye alır (veya `composer require ebsis/core` ile kurun).
3. Aşağıdaki komutları çalıştırın:

```bash
bin/magento module:enable Ebsis_Compliance
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f tr_TR en_US
bin/magento cache:flush
```

`setup:upgrade` sırasında:
- `etc/db_schema.xml` deklaratif şeması ile `ebsis_config_snapshot`, `ebsis_change_event` ve `ebsis_report_archive` tabloları (`website_id` ve `store_id` indeksli) oluşturulur.
- `Setup/Patch/Data/InitializeDefaultSettings.php` idempotent DataPatch çalışarak yalnızca eksik varsayılan ayarları yazar (mevcut yönetici ayarlarını asla ezmez).

---

## Multi-Website / Multi-Store / Store View Mimarisi

Modül Magento'nun 3 katmanlı mağaza hiyerarşisini (**Website → Store Group → Store View**) tam destekler:

- **Yapılandırma Kapsamı (`etc/adminhtml/system.xml`):** Tüm temel ETBİS alanları `showInDefault="1" showInWebsite="1" showInStore="1"` ile hem Website hem Store View bazında özelleştirilebilir (ör. Türkiye mağazası `hs`, Avrupa ihracat mağazası `hs_export`).
- **Raporlama Granülaritesi (`ebsis_compliance/general/scope_mode`):**
  - `store_view` (varsayılan): Her Store View ayrı ETBİS birimi olur (`store:default`, `store:eu_en`).
  - `website`: Her Website altındaki tüm Store View siparişleri tek ETBİS biriminde birleştirilir (`website:base`, `website:export_site`).
- **Sipariş Çekimi (`Adapter/OrderRepositoryAdapter.php`):** Doğrudan Magento Service Contracts (`OrderRepositoryInterface` + `SearchCriteriaBuilder`, 250'lik sayfalama) kullanır; iptal (`canceled`), tam iade (`refunded`) ve kısmi iade (`partially_refunded`) ayrımını `grand_total`, `total_refunded`, `total_canceled` üzerinden netleştirir.
- **Döviz Çevrimi (`Adapter/ExchangeRateAdapter.php`):** Önce Magento `directory_currency_rate` (doğrudan, ters veya baz para birimi çapraz kur) kullanır; eksik para birimlerinde kapsam içi `fallback_try_rates_json` değerine düşer ve uyarı loglar.
- **Pazaryeri (AHS) Genişletilebilirliği (`Adapter/VendorProviderAdapter.php`):** Magento çekirdeğinde çok satıcılı tablo olmadığından, 3. parti pazaryeri eklentileri `etc/di.xml` üzerinden `$delegates` dizisine kendi `VendorProviderInterface` implementasyonlarını enjekte edebilir.

---

## CLI Komutları (`bin/magento`)

```bash
# Tüm Website / Store View kapsamları, bekleyen 30 günlük değişiklikler ve yaklaşan son tarihler:
bin/magento ebsis:compliance:status

# JSON çıktı + eski ETBİS karekod taraması + canlı manifest güncelleme kontrolü:
bin/magento ebsis:compliance:status --format=json --scan-qr --check-updates

# Belirli bir Store View için yıllık sınır ötesi CSV dışa aktarımı:
bin/magento ebsis:compliance:export --store=store:default --type=hs_export --period=2025 --output=var/export/etbis_2025.csv

# Website kapsamı için aylık AHS satıcı CSV dışa aktarımı:
bin/magento ebsis:compliance:export --store=website:marketplace --type=ahs --period=2026-11 --output=var/export/ahs_2026_11.csv
```

---

## Cron Görevleri ve Olay Dinleyicileri

### Cron (`etc/crontab.xml`)
| Job Adı | Zamanlama | Görev |
|---|---|---|
| `ebsis_compliance_check_changes` | `15 2 * * *` (Her gün 02:15) | Aktif mağazaların config snapshot'ını alır, farkları `ebsis_change_event` tablosuna 30 gün son tarihli kaydeder. |
| `ebsis_compliance_reminders` | `0 8 * * *` (Her gün 08:00) | 31 Mart yıllık, aylık CSV ve bekleyen 30 günlük değişiklik son tarihleri için uyarı/hata logu üretir. |
| `ebsis_compliance_check_updates` | `30 3 * * *` (Her gün 03:30) | HTTPS üzerinden imzalı EBSIS manifest dosyasını kontrol eder. |

### Observers (`etc/events.xml`)
Aşağıdaki sistem ayar bölümleri kaydedildiğinde `Observer/ConfigChangedObserver.php` anında devreye girer ve yöneticiye 30 günlük e-Devlet bildirim uyarısı gösterir:
- `admin_system_config_changed_section_payment`
- `admin_system_config_changed_section_carriers`
- `admin_system_config_changed_section_ebsis_compliance`
- `admin_system_config_changed_section_web`

---

## Güncelleme ve Data Patch Akışı

Modül kendi kaynak kodunu asla otomatik değiştirmez (güvenlik ve Magento DI/statik derleme uyumu için):
1. `CheckUpdatesJob` veya `bin/magento ebsis:compliance:status --check-updates`, `UpdateFeedClient` aracılığıyla HTTPS release manifest dosyasından `platform: "magento2"` (`ebsis/magento2-compliance`) kaydını çeker; tüm zorunlu manifest alanlarını (`package`, `platform`, `version`, `min_php`, `min_platform_version`, `min_core_version`, `released_at`, `channel`, `download_url`, `sha256`, `changelog_url`, `notes`, `requires_migration`), 64 karakterlik hex `sha256` özetini ve SSRF korumalı HTTPS URL'lerini doğrular.
2. Yeni sürüm tespit edildiğinde yöneticiye bildirilir.
3. Yükseltme standart Magento yaşam döngüsüyle uygulanır:
   ```bash
   composer update ebsis/core ebsis/magento2-compliance
   bin/magento setup:upgrade
   bin/magento setup:di:compile
   bin/magento cache:flush
   ```
4. Yeni şema veya veri geçişleri `etc/db_schema.xml` ve idempotent `Setup/Patch/Data/*` patch sınıfları üzerinden güvenle uygulanır.
