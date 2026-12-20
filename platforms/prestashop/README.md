# EBSİS ETBİS Uyum Modülü — PrestaShop 8.x / 9.x

Bu paket, Türkiye Ticaret Bakanlığı **ETBİS (Elektronik Ticaret Bilgi Sistemi)** bildirim ve uyum süreçlerini PrestaShop 8.0.0–9.99.99 mağazalarında yönetmek için `ebsiscompliance` modülünü içerir.

Standart hizmet sağlayıcılar için açık bir ETBİS API’si yoktur. Kayıt e-Devlet üzerinden yapılır; toplu bildirimler `.csv` dosyası olarak yüklenir. Bu modül sahte bir ETBİS uç noktası çağırmaz.

ETBİS karekod (QR) uygulaması Ağustos/Eylül 2025’te sonlandırılmıştır. Modül karekod üretmez; eski karekod kalıntılarını tarar ve temizleme yardımcısı sunar (`LegacyQrScanner`).

## Gereksinimler

- PrestaShop **8.0.0** ile **9.99.99** arası (`ps_versions_compliancy`)
- PHP **8.1+**
- `ebsis/core` (`Ebsis\Core\`, PHP 8.1+)
- Çoklu mağaza kurulumlarında Multistore’un açık olması

## Kurulum

1. `ebsis-core` paketini mağaza köküne veya Composer ile yükleyin.
2. `platforms/prestashop/ebsiscompliance` klasörünü PrestaShop `modules/ebsiscompliance` dizinine kopyalayın.
3. İsteğe bağlı: modül dizininde `composer install` çalıştırın. Composer yoksa `autoload.php` şu sırayla çekirdeği arar:
   - `modules/ebsiscompliance/vendor/autoload.php`
   - `modules/ebsiscompliance/vendor/ebsis/core/src/autoload.php`
   - `modules/ebsiscompliance/ebsis-core/src/autoload.php`
   - mağaza kökündeki `ebsis-core/src/autoload.php`
   - geliştirme ağacındaki `Ebsis/ebsis-core/src/autoload.php`
4. Yönetim panelinde **Modüller → Module Manager** üzerinden **EBSİS ETBİS Compliance** modülünü kurun.
5. Kurulum `ebsis_config_snapshot`, `ebsis_change_event` ve `ebsis_report_archive` tablolarını oluşturur; her tabloda `id_shop` ve `id_shop_group` sütunları vardır.
6. **Improve / EBSİS ETBİS** menüsünden paneli açın. Rol (`hs`, `hs_export`, `ahs`, `infrastructure`), KEP adresi ve güncelleme kanalını kaydedin.

Composer örneği (modül dizini):

```bash
cd modules/ebsiscompliance
composer install --no-dev
```

`composer.json` PSR-4 ile `Ebsis\PrestaShop\` → `src/` eşlemesini ve `ebsis/core` bağımlılığını tanımlar.

## PrestaShop 8.x ve 9.x uyumluluğu

- Ana sınıf `ps_versions_compliancy` değerini `min: 8.0.0`, `max: 9.99.99` olarak bildirir.
- Yönetim ekranı, her iki sürümde de çalışan **legacy** `ModuleAdminController` (`AdminEbsisComplianceController`) kullanır.
- `config/services.xml` Symfony servis tanımlarını PS 8/9 uyumlu XML biçiminde kaydeder. İleride bir Symfony admin rotası aynı `ComplianceManager` servisini köprüleyebilir; mevcut sürümde legacy denetleyici bu servisleri doğrudan kurar.
- Kancalar: `actionObjectOrderUpdateAfter`, `actionAdminControllerSetMedia`, `displayBackOfficeHeader`, `actionCarrierUpdate`, `actionObjectShopUpdateAfter`, `actionModuleInstallAfter`, `actionModuleUninstallAfter`.

## Multistore (`Shop::CONTEXT_SHOP` / `GROUP` / `ALL`)

| Bağlam | Davranış |
| --- | --- |
| `Shop::CONTEXT_SHOP` | Yalnızca seçili `id_shop` için yapılandırma, sipariş, CSV ve tarama |
| `Shop::CONTEXT_GROUP` | Gruptaki mağazalar; aynı VKN birleştirilebilir, farklı VKN ayrı CSV |
| `Shop::CONTEXT_ALL` | Tüm mağazalar; her VKN grubu ayrı CSV veya ZIP içinde ayrı dosyalar |

- Mağaza anahtarı `ps:shop:{id_shop}` biçimindedir.
- `ShopStoreRepository`, `Shop::getShops()` ile liste üretir ve aktif bağlamı dikkate alır.
- `PrestaShopConfigStorage`, `Configuration::get` / `updateValue` çağrılarını `id_shop_group` ve `id_shop` ile yapar; anlık görüntüler `ebsis_config_snapshot` tablosuna yazılır.
- Siparişler `Db::getInstance()` ile ilgili `id_shop` üzerinden okunur. İade tutarları `order_slip` kayıtlarından, iptaller iptal durumundaki siparişlerden düşülür.

## Roller ve CSV

| Rol | Dönem | İçerik |
| --- | --- | --- |
| `hs` | Aylık / dönemsel | Hizmet sağlayıcı sipariş özeti |
| `hs_export` | Yıllık, son gün **31 Mart** | Ülke × ödeme yöntemi |
| `ahs` | Aylık CSV | Aracı hizmet sağlayıcı / satıcı özeti |
| `infrastructure` | Aylık CSV | Yer sağlayıcı / altyapı özeti |

CSV kuralları:

- Ondalık ayraç noktadır (`.`).
- Boş ayda dosya yalnızca başlık satırından oluşur.
- Farklı VKN veya kimliksiz mağaza satırları tek CSV’de birleştirilmez. Çoklu VKN dışa aktarımında her VKN için ayrı CSV üretilir; birden fazla dosya ZIP olarak iner.
- `ebsis-core` yüklenemezse yönetim panelinde şu uyarı gösterilir: “Eklenti paketi eksik yüklenmiş. Lütfen tam kurulum ZIP dosyasını (ebsis-prestashop.zip) tekrar yükleyin.”

KEP, ödeme yöntemi, kargo veya alan adı değişince 30 gün içinde bildirim uyarısı üretilir.

## Güncelleme dosyaları

PrestaShop, yüklü sürümden büyük her `upgrade/upgrade-X.Y.Z.php` dosyasını sırayla çalıştırır ve `upgrade_module_X_Y_Z($module)` fonksiyonunu çağırır.

- `upgrade/upgrade-1.0.1.php` örnektir ve **idempotent** yazılmıştır: eksik sütun/indeks varsa ekler, varsa dokunmaz.
- Yeni sürümde `ebsiscompliance.php` içindeki `$this->version` değerini artırın ve eşleşen upgrade dosyasını ekleyin.
- `package-meta.json` içindeki `upgrade_files` listesini güncelleyin.

## Yönetim işlemleri

`AdminEbsisComplianceController` şu işlemleri sunar:

- Dashboard (bağlam, rol, 30 gün uyarıları)
- CSV dışa aktarma ve doğrulama
- Eski ETBİS karekod kalıntı taraması
- Güncelleme manifest kontrolü (`UpdateFeedClientInterface`)

## Kaldırma

Modül kaldırıldığında tablolar `sql/uninstall.php` ile silinir, yönetim sekmesi ve `EBSIS_*` yapılandırma anahtarları temizlenir.

## Lisans

Bu modül EBSİS proje ağacının parçasıdır. PrestaShop çekirdek sınıfları ilgili PrestaShop lisansına tabidir.
