# EBSIS — OpenCart (3.x & 4.x) ETBİS Uyum ve Bildirim Modülü

Türkiye Ticaret Bakanlığı **ETBİS (Elektronik Ticaret Bilgi Sistemi)** mevzuatına uyumlu, OpenCart 3.x ve OpenCart 4.x için ayrı ayrı paketlenmiş, çoklu mağaza (`store_id`) destekli uyum, değişiklik izleme, CSV bildirim üretimi ve eski karekod kalıntı tarama modülü.

> **Önemli Mevzuat Notları**
> 1. **Açık ETBİS API'si Yoktur:** Standart Hizmet Sağlayıcı (HS) kayıtları ve bildirimleri e-Devlet / ETBİS portalı üzerinden yapılır; toplu bildirimler `.csv` dosyası yüklenerek gerçekleştirilir. Bu modül sahte ETBİS API uç noktası içermez.
> 2. **ETBİS Karekod (QR) Uygulaması Sona Ermiştir:** Ağustos/Eylül 2025 itibarıyla ETBİS karekod zorunluluğu/uygulaması kaldırılmıştır. Bu modül **karekod üretmez**; bunun yerine tema dosyaları, özel HTML modülleri, bilgi sayfaları ve ayarlarda kalmış eski ETBİS karekod kalıntılarını tespit edip temizlemeye yardımcı olan **`LegacyQrScanner`** entegrasyonunu sunar.
> 3. **Desteklenen Roller:** `hs` (Hizmet Sağlayıcı), `hs_export` (Sınır Ötesi / E-İhracat — 31 Mart yıllık ülke × ödeme yöntemi CSV), `ahs` (Aracı Hizmet Sağlayıcı / Pazaryeri — aylık CSV), `infrastructure` (Altyapı Sağlayıcısı — aylık CSV).
> 4. **30 Günlük Değişiklik Bildirimi:** KEP adresi, alan adı, ödeme kuruluşları, kargo/lojistik firmaları, depo/sevkiyat adresleri veya şirket künyesi değiştiğinde anlık snapshot karşılaştırması yapılır ve **30 günlük** bildirim süresi takibi başlatılır.
> 5. **CSV Biçim Kuralı:** Tüm sayısal tutarlarda ondalık ayracı olarak nokta (`.`) kullanılır; işlem bulunmayan boş dönemlerde yalnızca başlık satırını içeren geçerli tek satırlık CSV üretilir.

---

## Dizin Yapısı

```text
platforms/opencart/
├── README.md
├── package-meta.json
├── opencart-3x/
│   ├── install.xml
│   └── upload/
│       ├── admin/
│       │   ├── controller/extension/module/ebsis_compliance.php
│       │   ├── model/extension/module/ebsis_compliance.php
│       │   ├── view/template/extension/module/ebsis_compliance.twig
│       │   └── language/
│       │       ├── tr-tr/extension/module/ebsis_compliance.php
│       │       └── en-gb/extension/module/ebsis_compliance.php
│       └── system/library/ebsis/
│           ├── bootstrap.php
│           ├── Adapters/
│           │   ├── OpenCart3ConfigStorage.php
│           │   ├── OpenCart3ExchangeRateProvider.php
│           │   ├── OpenCart3OrderProvider.php
│           │   ├── OpenCart3StoreRepository.php
│           │   ├── OpenCart3UpdateFeedClient.php
│           │   └── OpenCart3VendorProvider.php
│           └── Migrations/
│               ├── MigrationInterface.php
│               ├── Migration_0001_InitialSchema.php
│               └── MigrationRunner.php
└── opencart-4x/
    ├── install.json
    ├── admin/
    │   ├── controller/module/ebsis_compliance.php
    │   ├── model/module/ebsis_compliance.php
    │   ├── view/template/module/ebsis_compliance.twig
    │   └── language/
    │       ├── tr-tr/module/ebsis_compliance.php
    │       └── en-gb/module/ebsis_compliance.php
    └── system/library/ebsis/
        ├── bootstrap.php
        ├── Adapters/
        │   ├── OpenCart4ConfigStorage.php
        │   ├── OpenCart4ExchangeRateProvider.php
        │   ├── OpenCart4OrderProvider.php
        │   ├── OpenCart4StoreRepository.php
        │   ├── OpenCart4UpdateFeedClient.php
        │   └── OpenCart4VendorProvider.php
        └── Migrations/
            ├── MigrationInterface.php
            ├── Migration_0001_InitialSchema.php
            └── MigrationRunner.php
```

---

## OpenCart 3.x ve OpenCart 4.x Farkları

| Özellik | OpenCart 3.x (`opencart-3x/`) | OpenCart 4.x (`opencart-4x/`) |
|---|---|---|
| Paket Biçimi | `install.xml` + `upload/` içeren `.ocmod.zip` | Kökünde `install.json` + `admin/` + `system/` bulunan `ebsis_compliance.ocmod.zip` |
| Çekirdek Dosya Koruması | OCMOD (`install.xml`) yalnızca admin menü bağlantısını enjekte eder; çekirdek dosya ezilmez | OCMOD kaldırıldığı için Event sistemi (`admin/view/common/column_left/before`) kullanılır |
| Controller Namespace | Global sınıf: `ControllerExtensionModuleEbsisCompliance` | PSR-4: `Opencart\Admin\Controller\Extension\EbsisCompliance\Module\EbsisCompliance` |
| Model Namespace | Global sınıf: `ModelExtensionModuleEbsisCompliance` | PSR-4: `Opencart\Admin\Model\Extension\EbsisCompliance\Module\EbsisCompliance` |
| Route / Action Ayracı | `/` (ör. `extension/module/ebsis_compliance/downloadCsv`) | **OC 4.0.2+ / 4.1.x:** `.` (`...ebsis_compliance.downloadCsv`)<br>**OC 4.0.0–4.0.1:** `|` (`...ebsis_compliance|downloadCsv`) — controller sürümü dinamik algılar |
| Sipariş Ödeme/Kargo Alanları | `oc_order.payment_code` ve `shipping_code` sütunları ayrıdır | OC 4.0.2+ sürümlerinde `payment_method` / `shipping_method` JSON (`{"name","code"}`) saklar; `OpenCart4OrderProvider` şemayı otomatik algılar |
| Admin Arayüzü | Bootstrap 3 (`data-toggle="tab"`, FontAwesome 4) | Bootstrap 5 (`data-bs-toggle="tab"`, FontAwesome 6, AJAX `save`) |
| PHP Gereksinimi | PHP 8.1+ (OC 3.0.3.9+ / 3.0.4.x önerilir) | PHP 8.1+ (OC 4.0.2.0+ / 4.1.x) |

---

## `ebsis-core` Bağımlılığı ve Yükleme Önceliği

Her iki sürümdeki `system/library/ebsis/bootstrap.php` dosyası `ebsis/core` kütüphanesini aşağıdaki sırayla arar:

1. OpenCart depolama/vendor dizinindeki Composer autoloader (`DIR_STORAGE . 'vendor/autoload.php'` veya eklenti içi `vendor/autoload.php`)
2. Eklenti içine gömülmüş veya monorepo kökü üzerinden erişilebilen fallback yükleyici: `ebsis-core/src/autoload.php`
3. İlgili OpenCart adaptörleri ve migration sınıfları (`Ebsis\OpenCart3\*` veya `Ebsis\OpenCart4\*`) için dahili PSR-4 autoloader

Eğer `ebsis-core` henüz kurulmamışsa admin ekranı ölümcül hata (fatal error) vermek yerine kullanıcıya kurulum uyarısı gösterir.

---

## Çoklu Mağaza (`store_id`) Mimarisi

OpenCart'ın yerleşik multistore yapısı tüm katmanlarda eksiksiz desteklenir:

- **Mağaza Listesi (`StoreRepositoryInterface`):** Varsayılan mağaza (`store_id = 0`, `oc_setting` üzerinden) ve ikincil mağazalar (`oc_store` tablosu üzerinden `store_id > 0`) tek bir `StoreContext` listesinde birleştirilir.
- **İzole Ayarlar:** Her mağazanın ETBİS rolü, VKN/MERSİS, KEP, alan adı, ödeme/kargo sağlayıcıları ve sipariş statü eşleşmeleri `oc_setting` tablosunda kendi `store_id` değeriyle saklanır.
- **İzole Veritabanı Tabloları:** Oluşturulan tüm tablolar (`{DB_PREFIX}ebsis_snapshot`, `{DB_PREFIX}ebsis_change_event`, `{DB_PREFIX}ebsis_archive`, `{DB_PREFIX}ebsis_migration_log`) zorunlu `store_id INT NOT NULL DEFAULT 0` sütununa ve `(store_id, ...)` indekslerine sahiptir.
- **Admin Mağaza Seçici:** Yönetici panelindeki mağaza seçici değiştirildiğinde ayarlar, 30 günlük değişiklik uyarıları, e-ihracat sipariş sorguları, CSV arşivi ve eski QR kalıntı taraması yalnızca seçili `store_id` bağlamında çalışır.

---

## Kurulum

### OpenCart 3.x Kurulumu
1. `ebsis/core` paketini Composer ile kurun (`composer require ebsis/core`) veya `ebsis-core/` klasörünü `system/library/ebsis-core/` (alternatif olarak `system/library/ebsis/core/`) altına yerleştirin.
2. `opencart-3x/` içeriğini `ebsis-compliance-oc3.ocmod.zip` olarak paketleyin (kök dizinde `install.xml` ve `upload/` bulunmalıdır).
3. Admin panelde **Eklentiler → Eklenti Yükleyici (Extensions → Installer)** bölümünden `.ocmod.zip` dosyasını yükleyin.
4. **Eklentiler → Modifikasyonlar (Extensions → Modifications)** ekranında **Yenile (Refresh)** butonuna tıklayın.
5. **Eklentiler → Eklentiler → Modüller (Modules)** altında **EBSIS ETBİS Uyum Modülü**'nü kurun (Install) ve düzenleyin.
6. Kullanıcı grubunuza (`System → Users → User Groups`) `extension/module/ebsis_compliance` için erişim/değiştirme izni verin.

### OpenCart 4.x Kurulumu
1. `ebsis/core` paketini `DIR_STORAGE/vendor` altına Composer ile kurun veya `ebsis-core/` klasörünü `extension/ebsis_compliance/system/library/ebsis-core/` (alternatif olarak `.../ebsis/core/`) dizinine kopyalayın.
2. `opencart-4x/` içeriğini `ebsis_compliance.ocmod.zip` olarak paketleyin (zip kökünde doğrudan `install.json`, `admin/`, `system/` yer almalıdır).
3. Admin panelde **Extensions → Installer** üzerinden yükleyip **Install** edin.
4. **Extensions → Extensions → Modules** altında **EBSIS ETBİS Compliance** modülünü kurun (Install) — bu adım tabloları oluşturur, başlangıç migration'ını çalıştırır ve sol menü + ayar değişikliği event'lerini kaydeder.

---

## Paketleme Komutları

```bash
# OpenCart 3.x OCMOD paketi (zip kurulu ortamda)
cd platforms/opencart/opencart-3x
zip -r ../ebsis-compliance-oc3.ocmod.zip install.xml upload/

# OpenCart 4.x Extension paketi (zip adı install.json code alanıyla eşleşmelidir)
cd platforms/opencart/opencart-4x
zip -r ../ebsis_compliance.ocmod.zip install.json admin/ system/
```

---

## Güncelleme ve Migration Akışı

1. **Manifest Kontrolü:** Admin paneldeki **Güncellemeler & Migration** sekmesi `UpdateFeedClientInterface::fetchManifest($channel)` üzerinden yalnızca HTTPS uç noktasından güncel manifest JSON'ını çeker (`package`, `platform`, `version`, `min_php`, `min_platform_version`, `min_core_version`, `released_at`, `channel`, `download_url`, `sha256`, `changelog_url`, `notes`, `requires_migration`).
2. **Uyumluluk Doğrulama:** `Ebsis\Core\Services\Updater` mevcut PHP sürümünü, OpenCart sürümünü, `ebsis-core` sürümünü ve kurulu eklenti sürümünü manifest ile karşılaştırır; indirilecek paket için SHA-256 doğrulama bilgisini gösterir.
3. **Migration Çalıştırma:** Yeni sürüm `requires_migration: true` gerektiriyorsa veya yeni paket yüklendikten sonra **Migration Çalıştır (`upgrade`)** işlemi tetiklenir. `MigrationRunner`, `{DB_PREFIX}ebsis_migration_log` tablosuna bakarak yalnızca bekleyen migration'ları idempotent biçimde sırayla uygular ve loglar.

---

## Güvenlik ve Denetim İlkeleri

- Tüm admin işlemleri OpenCart `user_token` doğrulaması ve `hasPermission('access' | 'modify', ...)` yetki kontrolüne tabidir.
- Veritabanı sorgularında tam sayı cast `(int)` ve `$this->db->escape(...)` kullanılır.
- Güncelleme istemcisi yalnızca `https://` şemasını kabul eder, TLS sertifika doğrulamasını açık tutar ve özel/yerel ağ hedeflerini (SSRF) reddeder.
- CSV dışa aktarımlarında spreadsheet formül enjeksiyonu riskine karşı güvenli kodlama ve ETBİS biçim doğrulaması (`CsvValidator`) uygulanır.
