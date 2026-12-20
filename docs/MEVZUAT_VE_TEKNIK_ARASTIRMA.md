# ETBİS Mevzuat ve Teknik Araştırma Raporu

Son doğrulama tarihi: **2026-12-20**

Bu belge, EBSIS çekirdeği ve 4 e-ticaret platform adaptörünün dayandığı doğrulanmış mevzuat gerçeklerini, platform mimari standartlarını ve e-Devlet oturumu gerektirdiği için kullanıcı doğrulamasına bırakılan alanları (`TODO(verify-from-edevlet)`) şeffaf biçimde belgeler.

---

## 1. Doğrulanmış ETBİS Mevzuat Gerçekleri

1. **Açık REST/SOAP API Yokluğu:**
   - Standart Hizmet Sağlayıcılar (HS) için T.C. Ticaret Bakanlığı tarafından sunulmuş genel erişimli bir ETBİS API/web servisi bulunmamaktadır.
   - İlk kayıt, bilgi güncellemeleri ve dönemsel toplu bildirimler e-Devlet kapısı üzerinden (`eticaret.gov.tr` / `etbis.ticaret.gov.tr`) gerçekleştirilir.
   - Aylık/dönemsel toplu bildirimler `.csv` şablonlarının sisteme yüklenmesiyle yapılır.
   - **Tasarım kararı:** EBSIS sahte HTTP/API endpoint'leri barındırmaz; doğrudan `.csv` üretim, doğrulama, değişiklik tespiti ve bildirim arşivi işlevlerine odaklanır.

2. **ETBİS Karekod (QR) Uygulamasının Sonlandırılması:**
   - T.C. Ticaret Bakanlığı duyurusu doğrultusunda ETBİS karekod uygulaması **Ağustos/Eylül 2025** itibarıyla sonlandırılmıştır.
   - Yeni karekod üretimi ve mevcut karekodların ETBİS doğrulama sayfasına yönlendirmesi kapatılmıştır.
   - Karekodun kaldırılması, işletmelerin ETBİS kayıt ve bildirim yükümlülüğünü ortadan kaldırmaz.
   - **Tasarım kararı:** Yeni karekod üretici eklenmemiştir; bunun yerine `LegacyQrScanner` ile tema/footer içindeki ölü ETBİS karekod kalıntıları tespit edilip temizlik önerisi sunulur.

3. **Rol Bazlı Yasal Yükümlülük ve Süreler:**
   - **Standart Hizmet Sağlayıcı (HS):** Faaliyete başlamadan önce ilk kayıt; KEP, ödeme kuruluşu, kargo/lojistik işletmesi, altyapı sağlayıcı, alan adı, mobil uygulama vb. bilgilerdeki değişikliklerde **30 gün içinde** ETBİS güncellemesi.
   - **Sınır Ötesi E-Ticaret (E-İhracat) Yapan HS:** Her yıl en geç **31 Mart**'a kadar, bir önceki takvim yılına (1 Ocak – 31 Aralık) ait **ülke × ödeme yöntemi** bazlı satış hacmi bildirimi.
   - **Aracı Hizmet Sağlayıcı (AHS / Pazaryeri) ve E-Ticaret Altyapı Sağlayıcı:** Aylık dönemler halinde, takip eden ayın son günü **saat 24:00**'e kadar `.csv` bildirimi.

4. **CSV Biçim ve Ön Doğrulama Kuralları:**
   - Dosya uzantısı mutlaka `.csv` olmalıdır (`.xls`/`.xlsx` kabul edilmez).
   - Ondalık/tutar ayracı **nokta (`.`)** olmalıdır; virgül kullanılmaz (ör. `100000.25`).
   - Veri olmayan (sıfır işlemli) dönemlerde yalnızca **başlık satırını içeren tek satırlık** CSV dosyası hazırlanır; boş satır bırakılmaz.
   - İlk satırdaki başlık adları değiştirilmemeli ve dosya boyunca aynı ayraç karakteri kullanılmalıdır.
   - Bakanlık tarafından sağlanan resmî `ETBİS Csv Kontrol Uygulaması` yalnızca Windows masaüstü ortamında çalışır. EBSIS içindeki `CsvValidator`, PHP ve yönetim paneli üzerinden çapraz platform ön doğrulama sağlar.

5. **İdari Para Cezaları (Bilgilendirme Referansı):**
   - 2026 yılı aralığı: **143.102 TL – 715.516 TL**
   - 1 Ocak 2027 itibarıyla yürürlükteki aralık: **182.927 TL – 914.644 TL**
   - Rakamlar her yıl yeniden değerleme oranına göre güncellenebildiğinden sabit kod yerine `ebsis-core/schemas/codes/deadlines.json` dosyasında sürümlü yapılandırma olarak tutulur.

---

## 2. Doğrulanamayan / e-Devlet Oturumu Gerektiren Alanlar (`TODO(verify-from-edevlet)`)

ETBİS'in güncel boş `.csv` şablonları yalnızca e-Devlet üzerinden yetkili firma oturumuyla ("Aylık Bildirim İşlemleri" / ilgili bildirim ekranındaki "Örnek CSV İndir" bağlantısından) erişilebildiğinden, aşağıdaki ayrıntılar **uydurulmamış** ve `TODO(verify-from-edevlet)` olarak işaretlenmiştir:

| Şablon / Kod Listesi | Durum | Çözüm Mekanizması |
| --- | --- | --- |
| `cross_border_annual` kesin sütun başlık metinleri ve ayraç (`,` vs `;`) | `TODO(verify-from-edevlet)` | `TemplateRegistry::importCustomCsvHeader()` ile kullanıcı e-Devlet'ten indirdiği boş CSV'yi panele yükleyip şablonu birebir eşleştirebilir. |
| `ahs_monthly_vendors` (Hizmet Verilen Firmalar) tam sütun sırası ve zorunlu kod alanları | `TODO(verify-from-edevlet)` | Varsayılan şablon çekirdek alanları (`vkn_tckn`, `mersis`, `unvan`, `kategori_kodu`, `il_kodu` vb.) içerir; custom CSV override destekler. |
| `ahs_monthly_metrics` (Ziyaretçi / Kullanıcı / Hasılat / İndirim) alt şablon ayrımı | `TODO(verify-from-edevlet)` | Alt şablonlar sürümlü JSON olarak genişletilebilir. |
| `infrastructure_monthly` (Altyapı Sağlayıcı) kesin başlık dizilimi | `TODO(verify-from-edevlet)` | Varsayılan şablon + custom override. |
| Ticaret Bakanlığı'nın özel **Sektör / Kategori Ağacı** ve **Ödeme/Kargo Kuruluşu ID** listesi | `TODO(verify-from-edevlet)` | `schemas/codes/payment_methods.json` ve `carriers.json` içinde yaygın Türkiye sağlayıcıları referans kodlarla verilmiştir; panelden özel ETBİS kod eşleştirmesi yapılabilir. |
| **81 İl Plaka Kodları** (`01`–`81`) ve **ISO 3166-1 alpha-2 Ülke Kodları** | Doğrulandı (standart kodlar; ETBİS sayısal ülke kodu kullanıyorsa eşleştirme tablosu ile güncellenebilir) | `schemas/codes/tr_provinces.json` ve `schemas/codes/countries.json` (`etbis_code` alanı ile genişletilebilir). |

---

## 3. E-Ticaret Platformları Teknik Araştırma Özeti

### 3.1 OpenCart 3.x vs OpenCart 4.x
- **OpenCart 3.x:** `upload/` dizin yapısı (çekirdek dizinlere yerleşen `admin/`, `catalog/`, `system/library/`), OCMOD `install.xml` dosyası, `oc_setting` tablosunda `store_id` bazlı multistore ayarları (`model_setting_setting->editSetting($code, $data, $store_id)`).
- **OpenCart 4.x:** OCMOD kaldırıldı; tüm dosyalar `extension/ebsis_compliance/` altında izole edilir. Kök dizinde `install.json` manifesti bulunur ve paket `.ocmod.zip` adlandırmasıyla yüklenir. Çekirdek müdahaleleri `oc_event` tablosu üzerinden Event Sistemi ile yapılır (`Opencart\Admin\Controller\Extension\EbsisCompliance\...`).

### 3.2 Magento 2.4.x / Adobe Commerce
- Modül kaydı `registration.php` ve `etc/module.xml` ile yapılır (`Ebsis_Compliance`).
- Veritabanı tabloları için eski `InstallSchema` yerine **Declarative Schema** (`etc/db_schema.xml`) kullanılır.
- İlk veri/varsayılan ayarlar için `Setup\Patch\Data\...` (`DataPatchInterface`) kullanılır.
- Çoklu mağaza kapsamı `ScopeConfigInterface` + `ScopeInterface::SCOPE_WEBSITES` ve `ScopeInterface::SCOPE_STORES` üzerinden okunur; sipariş sorguları `OrderRepositoryInterface` ve `SearchCriteriaBuilder` ile yapılır.

### 3.3 PrestaShop 8.x / 9.x
- PHP 8.1–8.4 ve Symfony DI uyumu için `composer.json` + `config/services.xml` (autowired/public servisler) kullanılır.
- Ana sınıf `Module` sınıfından türer (`ebsiscompliance.php`), Hook kayıtları `install()` ve `upgrade/upgrade-X.Y.Z.php` dosyalarıyla yönetilir.
- Çoklu mağaza için `Shop::isFeatureActive()`, `Shop::getContext()`, `Shop::CONTEXT_SHOP`, `Shop::CONTEXT_GROUP`, `Shop::CONTEXT_ALL` ve `Configuration::get($key, null, $idShopGroup, $idShop)` kullanılır.

### 3.4 WordPress / WooCommerce (HPOS Uyumlu)
- WooCommerce High-Performance Order Storage (HPOS / `custom_order_tables`) uyumluluğu `before_woocommerce_init` kancasında `Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true)` ile beyan edilmelidir.
- Siparişler kesinlikle `WP_Query` / `wp_posts` üzerinden değil, yalnızca `wc_get_orders()` ve `WC_Order` CRUD metotlarıyla çekilmelidir.
- Güncelleme kontrolü WordPress'in `pre_set_site_transient_update_plugins` ve `plugins_api` filtreleriyle uzak/yerel `manifest.json` beslemesine bağlanır.
- Çoklu mağaza hem WordPress **Multisite** (`get_sites()`, `switch_to_blog()`) hem de tek site içindeki çoklu mağaza profilleri (store-scope) üzerinden desteklenir.
