# ETBİS CSV Şablon ve Kod Listesi Spesifikasyonu

## 1. Genel Biçim Kuralları

| Kural | Zorunluluk | Uygulayan Servis |
| --- | --- | --- |
| Dosya uzantısı | `.csv` (Excel `.xls`/`.xlsx` reddedilir) | `CsvExporter`, `CsvValidator` |
| Karakter kodlaması | UTF-8 (isteğe bağlı UTF-8 BOM desteği) | `CsvExporter` |
| Ondalık ayracı | **Nokta (`.`)** — virgül yasaktır (`100000.25`) | `MoneyHelper`, `CsvExporter`, `CsvValidator` |
| Boş dönem dosyası | Yalnızca başlık satırını içeren **tek satır** | `CsvExporter` |
| Boş satır | Dosya içinde/sonunda boş veri satırı bulunmamalı | `CsvValidator` |
| Ayraç tutarlılığı | Dosya boyunca tek ayraç (`,` veya `;`) | `CsvValidator` |
| Formül koruması | Metin hücrelerinde `=`, `+`, `-`, `@` başlangıcı nötrlenir | `CsvSanitizer` |

## 2. Yerleşik Sürümlü Şablonlar (`ebsis-core/schemas/templates/`)

> **Not:** Ticaret Bakanlığı'nın e-Devlet oturumu içinde sunduğu resmî CSV dosyalarındaki kesin Türkçe sütun adları dönemsel olarak güncellenebildiğinden, aşağıdaki yerleşik şablonlar `verification_status: "TODO(verify-from-edevlet)"` alanıyla işaretlenmiştir. Canlı yükleme öncesinde e-Devlet'ten indirilen güncel örnek CSV başlığı `TemplateRegistry` üzerinden içe aktarılmalıdır.

1. **`cross_border_annual.json`** (Sınır Ötesi E-Ticaret Yıllık Satış Hacmi — Son Tarih: 31 Mart)
   - Alanlar: `yil`, `ulke_kodu`, `odeme_yontemi_kodu`, `islem_adedi`, `toplam_tutar_try`
2. **`ahs_monthly_vendors.json`** (Aracı Hizmet Sağlayıcı — Aylık Hizmet Verilen Firmalar)
   - Alanlar: `donem_yil`, `donem_ay`, `vkn_tckn`, `mersis_no`, `unvan`, `il_kodu`, `kategori_kodu`, `aktif_durum`
3. **`ahs_monthly_metrics.json`** (Aracı Hizmet Sağlayıcı — Aylık Ziyaretçi/Kullanıcı ve Hasılat Özeti)
   - Alanlar: `donem_yil`, `donem_ay`, `tekil_ziyaretci_sayisi`, `aktif_uye_sayisi`, `toplam_siparis_adedi`, `toplam_hasilat_try`, `toplam_indirim_try`
4. **`infrastructure_monthly.json`** (Altyapı Sağlayıcı — Aylık Hizmet Verilen E-Ticaret Siteleri)
   - Alanlar: `donem_yil`, `donem_ay`, `hizmet_alan_vkn_tckn`, `alan_adi`, `hizmet_baslangic_tarihi`, `durum`

## 3. Kod Listeleri (`ebsis-core/schemas/codes/`)

Her kod listesi dosyasında şu üst veriler yer alır:
- `schema_version`: Sürüm (ör. `2026.12.1`)
- `updated_at`: ISO-8601 tarih
- `source_note`: Kaynak ve doğrulama notu
- `verification_status`: `verified` veya `TODO(verify-from-edevlet)`

Dosyalar:
- `tr_provinces.json`: Türkiye'nin 81 il plaka kodu (`01` Adana – `81` Düzce) — `verified`.
- `countries.json`: ISO 3166-1 alpha-2 ülke kodları + isteğe bağlı `etbis_code` eşleştirme alanı.
- `payment_methods.json`: Ödeme yöntemleri ve Türkiye'deki yaygın ödeme kuruluşu referansları (`TODO(verify-from-edevlet)` — ETBİS dahili ID'leri).
- `carriers.json`: Türkiye'deki yaygın kargo/lojistik işletmeleri (`TODO(verify-from-edevlet)` — ETBİS dahili ID'leri).
- `roles.json`: ETBİS yükümlü rolleri (`hs`, `hs_export`, `ahs`, `infrastructure`).
- `deadlines.json`: Yasal son tarih kuralları ve referans idari para cezası aralıkları (2026 & 2027).
