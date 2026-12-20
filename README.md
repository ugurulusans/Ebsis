# EBSIS — Türkiye ETBİS Uyum, Raporlama ve Bildirim Paketi

**EBSIS**, Türkiye'de faaliyet gösteren e-ticaret işletmeleri için **T.C. Ticaret Bakanlığı Elektronik Ticaret Bilgi Sistemi (ETBİS)** yükümlülüklerini yönetmeyi, çoklu mağaza (multistore) yapılarında yapılandırma değişikliklerini izlemeyi, sınır ötesi e-ticaret (e-ihracat) ile Aracı Hizmet Sağlayıcı (AHS) / Altyapı Sağlayıcı `.csv` bildirimlerini üretmeyi ve yükleme öncesi doğrulamayı amaçlayan modüler, güncellenebilir bir PHP paketidir.

> **Önemli Mevzuat Notu:** Standart Hizmet Sağlayıcılar (HS) için Ticaret Bakanlığı tarafından sunulmuş açık bir REST/SOAP API bulunmamaktadır. Kayıt ve güncelleme işlemleri e-Devlet (`eticaret.gov.tr` / `etbis.ticaret.gov.tr`) üzerinden yapılır; toplu dönemsel bildirimler `.csv` şablon yüklemesiyle gerçekleştirilir. Bu proje sahte bir ETBİS API istemcisi sunmaz; gerçek operasyonel ihtiyacı (veri toplama, iade düşümü, CSV üretimi, yükleme öncesi doğrulama, 30 günlük değişiklik takibi, takvim/arşiv ve eski karekod temizliği) çözer.

## Mevzuat Gerçekleri (Doğrulanmış Çerçeve)

| Konu | Güncel Durum | EBSIS Çözümü |
| --- | --- | --- |
| **ETBİS API** | Standart HS için açık web servisi yok; işlemler e-Devlet ve `.csv` yükleme ile yapılır. | Doğrudan platform verisinden CSV üretimi + tarayıcı/PHP içi ön doğrulama (`CsvValidator`). |
| **ETBİS Karekod (QR)** | Ağustos/Eylül 2025 itibarıyla Ticaret Bakanlığı tarafından **sonlandırıldı**; eski yönlendirmeler kapalı. | Yeni QR üretmez; tema/footer içindeki ölü/bozuk eski ETBİS karekod script ve görsellerini bulan `LegacyQrScanner` içerir. |
| **Standart HS Değişiklikleri** | İlk kayıt faaliyet öncesi; KEP, ödeme, kargo, altyapı, alan adı vb. değişiklikler **30 gün içinde** bildirilmeli. | Mağaza bazlı `ConfigSnapshot` fark analizi (`ChangeDetector`) + 30 günlük son tarih uyarısı. |
| **Sınır Ötesi E-İhracat (HS)** | Her yıl en geç **31 Mart**'a kadar bir önceki takvim yılının (1 Ocak–31 Aralık) ülke × ödeme yöntemi hacmi. | `CrossBorderReportBuilder` ile iptal/iade/kısmi iade düşümü, döviz→TRY çevrim kancası, mağaza bazlı ve konsolide rapor. |
| **AHS (Pazaryeri) & Altyapı** | **Aylık** dönemlerde takip eden ayın son günü **24:00**'e kadar `.csv` bildirimi. Veri yoksa başlık satırlı tek satır CSV. | Boş dönem tek satır kuralı (`CsvExporter`), sürümlü şablon kayıt defteri (`TemplateRegistry`) ve kullanıcı CSV şablonu override desteği. |
| **İdari Para Cezaları (Referans)** | 2026: 143.102 TL – 715.516 TL; 1 Ocak 2027 itibarıyla: 182.927 TL – 914.644 TL (yıllık yeniden değerlemeye tabidir). | `schemas/codes/deadlines.json` içinde sürümlü ve güncellenebilir bilgi olarak tutulur. |

## Klasör Yapısı

```text
Ebsis/
├── README.md
├── CHANGELOG.md
├── docs/
│   ├── MEVZUAT_VE_TEKNIK_ARASTIRMA.md
│   ├── ARCHITECTURE.md
│   ├── MULTISTORE.md
│   ├── UPDATE_MECHANISM.md
│   ├── TEMPLATE_SPEC.md
│   └── BUILD_AND_RELEASE.md
├── ebsis-core/                  # Platformdan bağımsız PSR-4 PHP 8.1+ çekirdek paketi (`ebsis/core`)
│   ├── composer.json
│   ├── schemas/                 # Sürümlü ETBİS kod listeleri ve CSV şablon tanımları
│   ├── src/
│   │   ├── autoload.php         # Composer olmadan da çalışan PSR-4 autoloader
│   │   ├── Config/
│   │   ├── Contracts/
│   │   ├── Models/
│   │   ├── Schema/
│   │   ├── Services/
│   │   ├── Support/
│   │   └── Updater/
│   └── tests/                   # Bağımsız çalışan test paketi (tests/run.php) + phpunit.xml.dist
├── platforms/
│   ├── opencart/
│   │   ├── opencart-3x/         # OpenCart 3.x (OCMOD + upload/)
│   │   └── opencart-4x/         # OpenCart 4.x (install.json + Event sistemi)
│   ├── magento/                 # Magento 2.4.x / Adobe Commerce (Declarative Schema + Data Patch)
│   ├── prestashop/              # PrestaShop 8.x / 9.x (Symfony DI + Shop multistore + upgrade/)
│   └── wordpress-woocommerce/   # WordPress / WooCommerce (HPOS uyumlu + Multisite/Store profili)
├── updates/
│   ├── manifest.schema.json     # Güncelleme manifest JSON Şeması
│   └── manifest.example.json    # Örnek sürüm manifest dosyası
└── scripts/
    ├── build-packages.sh        # Platform dağıtım zip üretici (--dry-run destekli)
    ├── validate-all.php         # PHP syntax (php -l), JSON ve core test doğrulayıcı
    └── validate_static.py       # PHP olmayan ortamlarda JSON/XML/PSR-4/yapısal doğrulayıcı
```

## Hızlı Başlangıç

### Gereksinimler
- **Çekirdek (`ebsis-core`)**: PHP 8.1+ (`ext-json`), isteğe bağlı Composer 2.x.
- **Platformlar**:
  - OpenCart 3.0.x (OCMOD) veya OpenCart 4.0.x / 4.1.x
  - Magento 2.4.6+ / Adobe Commerce (PHP 8.1–8.4)
  - PrestaShop 8.x / 9.x (PHP 8.1–8.4)
  - WordPress 6.4+ & WooCommerce 8.x/9.x (HPOS uyumlu)

### Doğrulama ve Testler

PHP kurulu ortamda:
```bash
php ebsis-core/tests/run.php
php scripts/validate-all.php
bash scripts/build-packages.sh --dry-run
```

PHP kurulu olmayan CI/inceleme ortamlarında statik doğrulama:
```bash
python3 scripts/validate_static.py
bash scripts/build-packages.sh --dry-run
```

## Çoklu Mağaza (Multistore) Özeti

Her platform adaptörü kendi yerel çoklu mağaza kapsamını (`store_id`, `website/store_view`, `id_shop/id_shop_group`, `blog_id` veya profil kimliği) ortak `Ebsis\Core\Models\StoreContext` nesnesine çevirir. Böylece:
- Her mağaza kendi **VKN/TCKN, MERSİS, KEP, alan adı, ETBİS rolü (`hs` / `hs_export` / `ahs` / `infrastructure`), ödeme/kargo eşleştirmeleri ve para birimi** ile izole yönetilir.
- Yapılandırma değişiklik snapshot'ları mağaza bazında tutulur; bir mağazadaki ödeme kuruluşu değişikliği diğer mağazaya karışmaz.
- Raporlar mağaza bazında **ayrı** üretilebilir veya aynı VKN altındaki mağazalar için **konsolide** edilebilir.

Detaylar için bkz. [MULTISTORE.md](docs/MULTISTORE.md).

## Güncellenebilirlik (Updatable Mimari)

- Tüm bileşenler **SemVer** (`MAJOR.MINOR.PATCH`) kullanır.
- ETBİS kod listeleri ve CSV şablonları ayrı `schema_version` sürümüne sahiptir; eklenti güncellemesi beklemeden yalnızca şablon/kod listesi paketi veya e-Devlet'ten indirilen güncel boş CSV şablonu içeri aktarılabilir.
- `Updater` servisi yerel veya uzak `manifest.json` beslemesini kontrol eder, sürüm karşılaştırır, SHA-256 doğrulama sözleşmesi sunar ve `MigrationRunner` üzerinden idempotent sürüm geçişlerini çalıştırır.

Detaylar için bkz. [UPDATE_MECHANISM.md](docs/UPDATE_MECHANISM.md).

## KVKK ve Sorumluluk Sınırı

- Bu yazılım **hukuki veya mali müşavirlik danışmanlığı yerine geçmez**. ETBİS'e yüklenecek nihai beyan ve belgelerin doğruluğu ile yasal sürelerin takibi işletmenin sorumluluğundadır.
- `ebsis-core`, son tüketiciye ait kişisel verileri (ad, e-posta, telefon, açık adres) standart sınır ötesi satış hacmi raporlarına **dahil etmez**; yalnızca toplulaştırılmış istatistiki veriler işlenir ve destek katmanında PII maskeleme (`PiiMasker`) sağlanır.
- E-Devlet üzerinden erişilen ve açık dokümantasyonda sütun sırası teyit edilemeyen şablon alanları kodda `TODO(verify-from-edevlet)` olarak açıkça işaretlenmiştir.
