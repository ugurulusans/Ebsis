# WooCommerce için EBSİS

PHP 8.1+, WordPress 6.5+, WooCommerce 8+ ve ebsis/core 0.1 gerekir. Depoda
`ebsis-compliance` dizininde `composer install --no-dev -o` çalıştırın.
Composer yerel çekirdeği vendor içine kopyalar. Alternatif olarak çekirdeğin
`src` ve `schemas` dizinlerini eklenti altında `vendor/ebsis/core/` içine koyun.
Eklenti klasörünü wp-content/plugins altına taşıyıp WooCommerce sonrasında
etkinleştirin. WooCommerce → ETBİS ekranı manage_woocommerce yetkisi ister.

## Mağazalar

Multisite'ta eklentiyi site veya ağ düzeyinde etkinleştirebilirsiniz. Her sitenin
paneli yalnız o sitenin profillerini gösterir. Siteler arasında geçiş için WordPress
Sitelerim menüsünü kullanın. Profil anahtarı `wp:{blog_id}:{profil}` biçimindedir.
Profil ekleyin, seçin ve rolü kaydedin. Ödeme ve kargo eşlemelerini virgülle ayırın. Örneğin `bacs=BANK_TRANSFER, cod=CASH_ON_DELIVERY` biçimini kullanın. Tek başına yazılan kod kendisiyle eşlenir.
Kayıt sırasında izlenen alanlarda değişiklik varsa ilk açık uyarının 30 günlük
süresi korunur. Bildirimden sonra ilgili kutuyu işaretleyip kaydedin. Harici
ayar değişikliklerini panele elle girin. Global şablon ve geçiş ayarları ağ seçeneklerinde tutulur. Global anlık görüntüler ağın ana sitesinde saklanır. Site seçenekleri ve site önekli
ebsis_snapshots tablosu kaldırmada korunur. Tüm sitelerde silmek isterseniz
kaldırmadan önce wp-config.php içinde EBSIS_PURGE sabitini true yapın.

HPOS ve klasik depolamada siparişler wc_get_orders ve WooCommerce CRUD ile
okunur. Sipariş oluştururken _ebsis_profile metasına profil kısa adını yazın
veya ebsis_order_profile($profil, $order) filtresini kullanın. Etiketsiz siparişler
default profiline aittir. Tarihler mağaza saat dilimindeki oluşturma tarihidir.

## Hızlı kurulum

Yurt dışı satış ve diğer satıcılarla ilgili soruları yanıtlayın. Kayıtlı işletme
bilgilerini kontrol edin. Veritabanı ülkesini barındırma sağlayıcınızdan doğrulayın.
Uyum kartları kaydedilen bilgileri ve açık süreleri gösterir. Resmî bildirim
durumunu e-Devlet üzerinden kontrol edin.

Boş e-Devlet şablonunu UTF-8 CSV olarak seçin. Dosyada tek başlık satırı
olmalıdır. Başlıkları ekrandaki sırayla karşılaştırın. Sıra farklıysa yüklemeyin.
Eşleştirme seçili profil ve rapor türü için geçerlidir.

## Raporlar

- hs kaydı ve değişiklik bildirimleri e-Devlet üzerinden elle yapılır.
- hs_export için ilgili yıldan bir ay seçin. Ertesi yıl 31 Mart için TR dışı
  satışlar ülke ve ödeme kodu bazında hesaplanır. İptaller ve tam iadeler
  hariç tutulur, kısmi iadeler düşülür. ebsis_payment_code($kod, $order)
  filtresiyle ödeme kodlarını eşleyin. TRY dışındaki işlemler için
  ebsis_exchange_rate(null, $paraBirimi, $tarih) bir birimin pozitif TRY
  karşılığını döndürmelidir. Eksik kur raporu durdurur.
- ahs ve infrastructure aylık raporları için ebsis_monthly_rows(null,
  $anahtar, $rol, $başlangıç, $bitiş, $başlıklar, $şablon) filtresi başlık
  sırasına göre satır dizileri döndürür. AHS metrikleri kutusu ayrı şablon seçer.
  Dokan/WCFM satıcıları için alternatif olarak ebsis_vendors(null, $anahtar,
  $başlangıç, $bitiş) filtresi VendorSummaryRecord dizisi döndürmelidir.
  Bağlayıcıda mağaza ve dönemi filtreleyin. Boş ayda [] yalnız başlık üretir.
- UTF-8, virgülle ayrılmış CSV kullanın. Ondalık ayıracı noktadır. Ön kontrol
  başlık, dönem, sütun sayısı ve tutar biçimini inceler. Çekirdek şablonları
  taslaktır. Yüklemeden önce e-Devlet örneğiyle karşılaştırın.
- Eski karekod taraması ana sayfanın ilk 2 MiB HTML çıktısını, etkin temanın
  header.php ve footer.php dosyalarını ve metin/özel HTML bileşenlerini inceler.
  Bulunan eski bağlantıları tema, bileşen veya altbilgiden elle kaldırın.

## Güncelleme

wp-config.php içinde EBSIS_MANIFEST_URL için güvenilir bir HTTPS adresi tanımlayın.
Tek paketli JSON veya çoklu manifestin `packages[]` içindeki WooCommerce kaydı, package-meta.json kimlikleriyle birlikte released_at, download_url,
sha256 (küçük harf), changelog_url, notes ve requires_migration (boolean) içerir.
Stable kanalında PHP, WooCommerce ve çekirdek alt sınırları denetlenir. WordPress
eklenti güncelleme listesi ve ayrıntı penceresi altı saatlik ağ önbelleğini kullanır.
Manuel kontrol önbelleği yeniler. ZIP dosyası kurulmadan SHA-256 doğrulanır.
ZIP içinde vendor veya çekirdek ile ebsis-compliance klasörü bulunmalıdır.
Geçişlerden önce yedek alın. Şema sürümü her sitede ilk yönetim isteğinde dbDelta
ile denetlenir.
