# Çoklu Mağaza (Multistore) Tasarımı

Türkiye'deki birçok e-ticaret işletmesi aynı panel altında birden fazla marka, alan adı (ör. `marka1.com.tr`, `marka2.com`), farklı para birimi veya farklı tüzel kişilik (VKN) yönetir. EBSIS, çoklu mağaza desteğini eklenti eklentisi sonradan yamanan bir özellik olarak değil, çekirdek domain modeli (`StoreContext`) olarak tasarlar.

## 1. Mağaza Bazlı İzole Alanlar

Her `StoreContext` kaydı aşağıdaki alanları bağımsız tutar:

- `storeKey`: Platforma özgü benzersiz kapsam kimliği (ör. `oc:0`, `oc:1`, `m2:store:2`, `ps:shop:3`, `wp:blog:1:default`).
- `parentScopeId`: Üst grup/website/ağ kimliği (isteğe bağlı).
- `name`: Yönetim panelinde gösterilen mağaza adı.
- `domain`: ETBİS'e kayıtlı ana alan adı.
- `vknTckn`: Vergi Kimlik Numarası (10 hane) veya TCKN (11 hane).
- `mersis`: MERSİS numarası (16 hane, tüzel kişiler için).
- `kep`: Kayıtlı Elektronik Posta adresi (`*@hs01.kep.tr` vb.).
- `role`: ETBİS rolü (`hs`, `hs_export`, `ahs`, `infrastructure`).
- `baseCurrency`: Mağazanın temel para birimi (`TRY`, `EUR`, `USD` vb.).
- `paymentMappings`: Platform ödeme kodu → ETBİS ödeme yöntemi kodu eşleştirmesi.
- `carrierMappings`: Platform kargo kodu → ETBİS kargo/lojistik kodu eşleştirmesi.
- `infrastructureProvider`: Altyapı sağlayıcı adı/kodu.
- `mobileApps`: Mağazaya bağlı iOS/Android uygulama kimlikleri.
- `active`: ETBİS takibine dahil edilip edilmediği.

## 2. Platform Eşleştirme Tablosu

| Platform | Yerel Çoklu Mağaza Mekanizması | `storeId` Biçimi | Ayar Depolama Kapsamı |
| --- | --- | --- | --- |
| **OpenCart 3.x** | `oc_store` (`store_id = 0` varsayılan + ek mağazalar) | `oc:{store_id}` | `oc_setting` (`store_id` sütunu) + `ebsis_store_snapshots` |
| **OpenCart 4.x** | `oc_store` (`store_id = 0` + ek mağazalar) | `oc4:{store_id}` | `oc_setting` (`store_id` sütunu) + `ebsis_store_snapshots` |
| **Magento 2** | Website → Store → Store View hiyerarşisi | `m2:website:{id}` veya `m2:store:{id}` | `core_config_data` (`websites` / `stores` scope) + `ebsis_compliance_snapshot` |
| **PrestaShop 8/9** | `Shop` & `ShopGroup` (`CONTEXT_SHOP` / `GROUP` / `ALL`) | `ps:shop:{id_shop}` | `ps_configuration` (`id_shop_group`, `id_shop`) + `ps_ebsis_snapshot` |
| **WordPress / WooCommerce** | WP Multisite (`blog_id`) + tek sitede çoklu mağaza profili (`profile_key`) | `wp:{blog_id}:{profile_key}` | `wp_options` / `wp_sitemeta` + `wp_ebsis_store_profiles` |

## 3. Ayrı ve Konsolide Raporlama

`CrossBorderReportBuilder` iki çalışma kipini destekler:

1. **`MODE_PER_STORE` (Mağaza Bazlı Ayrı):**
   - Her mağaza kendi satış hacmi tablosunu ve kendi `.csv` dosyasını üretir.
   - Farklı VKN'lere sahip mağazalar için **zorunlu** doğru yöntemdir.
2. **`MODE_CONSOLIDATED_BY_VKN` (VKN Bazlı Konsolide):**
   - Aynı VKN altında birden fazla alan adı/vitrin işleten firmalar (ör. TR vitrini + EU vitrini) için tüm mağazaların sınır ötesi satışları tek VKN altında ülke × ödeme yöntemi bazında birleştirilir.
   - Farklı VKN'lere ait mağazalar hiçbir zaman aynı konsolide rapora karıştırılmaz; VKN bazında gruplanır.

## 4. Mağaza Bazlı Değişiklik Takibi

`ChangeDetector`, her `storeKey` için son bildirilen `ConfigSnapshot` ile güncel `ConfigSnapshot` durumunu ayrı ayrı kıyaslar. Örneğin `store_id=1` üzerinde yeni bir ödeme kuruluşu eklendiğinde yalnızca `store_id=1` için 30 günlük değişiklik uyarısı oluşur; `store_id=0` etkilenmez.
