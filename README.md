# EBSIS — Türkiye ETBİS Uyum, Raporlama ve Bildirim Eklentisi

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777bb4.svg)](ebsis-core/composer.json)

**EBSIS**, Türkiye'de faaliyet gösteren e-ticaret siteleri için **T.C. Ticaret Bakanlığı Elektronik Ticaret Bilgi Sistemi (ETBİS)** kayıt güncellemelerini, 30 günlük değişiklik uyarılarını, sınır ötesi e-ticaret (e-ihracat) yıllık raporlarını ve Aracı Hizmet Sağlayıcı (AHS) / Altyapı Sağlayıcı `.csv` bildirimlerini kolaylaştıran **açık kaynaklı (MIT)** ve çoklu mağaza (multistore) destekli bir uyum paketidir.

---

## Tek ZIP ile 3 Adımda Kurulum (Son Kullanıcı Rehberi)

> **Ayrı `ebsis-core` kurmanız gerekmez!** GitHub Releases sayfasındaki her platform paketi, gerekli `ebsis-core` çekirdeği içine gömülü **hazır tek ZIP** olarak sunulur.

1. **İndirin:** [GitHub Releases](https://github.com/ugurulusans/Ebsis/releases) sayfasından kullandığınız e-ticaret sistemine uygun tek ZIP dosyasını indirin.
2. **Yükleyin:** E-ticaret sitenizin yönetim panelinden (Eklenti/Modül Yükle ekranından) ZIP dosyasını yükleyip etkinleştirin.
3. **Ayarlayın:** Mağazanızın VKN/TCKN, MERSİS, KEP, alan adı, ETBİS rolü ve ödeme/kargo eşleştirmelerini kaydedin — raporlar, CSV ön doğrulama ve 30 günlük değişiklik uyarıları hemen çalışır.

### Platform İndirme ve Kurulum Tablosu

| E-Ticaret Platformu | Sürüm Desteği | İndirilecek Tek-ZIP Dosyası ([Releases](https://github.com/ugurulusans/Ebsis/releases)) | Kurulum Yeri |
| --- | --- | --- | --- |
| **WordPress / WooCommerce** | WP 6.4+, WC 8.x/9.x (HPOS uyumlu) | `ebsis-woocommerce-vX.Y.Z.zip` | `Eklentiler → Yeni Ekle → Eklenti Yükle` |
| **OpenCart 4.x** | OpenCart 4.0.2+ / 4.1.x | `ebsis-opencart-4x-vX.Y.Z.ocmod.zip` | `Eklentiler → Yükleyici (Installer)` |
| **OpenCart 3.x** | OpenCart 3.0.3.8+ | `ebsis-opencart-3x-vX.Y.Z.ocmod.zip` | `Eklentiler → Yükleyici` + `Modifikasyonları Yenile` |
| **PrestaShop** | PrestaShop 8.x / 9.x | `ebsis-prestashop-vX.Y.Z.zip` | `Modüller → Modül Yöneticisi → Modül Yükle` |
| **Magento 2 / Adobe Commerce** | Magento 2.4.6+ | `ebsis-magento2-vX.Y.Z.zip` (veya Composer) | `app/code/Ebsis/Compliance/` → `bin/magento setup:upgrade` |

---

## Önemli Mevzuat Gerçekleri ve Yasal Sorumluluk Reddi

> **Resmî Entegrasyon Değildir:** EBSIS bağımsız ve açık kaynaklı bir topluluk yazılımıdır; **T.C. Ticaret Bakanlığı veya ETBİS ile resmî bir bağı/entegrasyonu yoktur** ve hukuki/mali müşavirlik danışmanlığı yerine geçmez. e-Devlet üzerinden yapılan beyanların doğruluğu ve yasal sürelerin takibi tamamen işletmenin sorumluluğundadır.

| Konu | Güncel Mevzuat Gerçeği | EBSIS Nasıl Yardımcı Olur? |
| --- | --- | --- |
| **Açık HS API Yoktur** | Standart Hizmet Sağlayıcılar (HS) için Ticaret Bakanlığı'nın açık REST/SOAP API servisi yoktur; kayıt/güncelleme e-Devlet'ten, toplu bildirimler `.csv` yükleme ile yapılır. | Sahte API endpoint'i içermez; doğrudan platform siparişlerinden ETBİS uyumlu `.csv` üretir ve yükleme öncesi tarayıcı/PHP içinde doğrular (`CsvValidator`). |
| **ETBİS Karekod (QR) Kaldırıldı** | ETBİS karekod uygulaması **Ağustos/Eylül 2025** itibarıyla Ticaret Bakanlığı tarafından sonlandırılmıştır; eski karekod yönlendirmeleri çalışmamaktadır (kayıt/bildirim yükümlülüğü devam eder). | Yeni karekod üretmez; temanızda/footer alanınızda kalan ölü eski ETBİS karekod script ve görsellerini bulan `LegacyQrScanner` temizlik yardımcısını sunar. |
| **30 Günlük Değişiklik Bildirimi** | KEP, ödeme kuruluşu, kargo, altyapı, alan adı, veritabanı ülkesi vb. değişiklikler **30 gün içinde** ETBİS'te güncellenmelidir. | Mağaza bazlı `ConfigSnapshot` fark analizi (`ChangeDetector`) ile hangi alanın değiştiğini ve 30 günlük son tarihi bildirir. |
| **31 Mart Yıllık E-İhracat** | Sınır ötesi satış yapan HS'ler her yıl en geç **31 Mart**'a kadar önceki yılın (1 Ocak–31 Aralık) ülke × ödeme yöntemi hacmini bildirir. | `CrossBorderReportBuilder` iptal/iade/kısmi iadeleri düşer, yinelenen siparişleri tekilleştirir, dövizleri TRY'ye çevirir; mağaza bazlı ve VKN konsolide rapor üretir. |
| **Aylık CSV (AHS / Altyapı)** | Takip eden ayın son günü **24:00**'e kadar yüklenir; veri yoksa **başlık satırlı tek satır** CSV hazırlanır. | Nokta (`.`) ondalık kuralı, boş ay tek satır kuralı, RFC4180 çok satırlı tırnaklı alan doğrulaması ve e-Devlet'ten indirilen boş şablonla birebir eşleştirme (`TemplateRegistry`). |
| **İdari Para Cezaları (Referans)** | 2026: 143.102 TL – 715.516 TL; 1 Ocak 2027 itibarıyla: 182.927 TL – 914.644 TL (yıllık yeniden değerlemeye tabidir). | `ebsis-core/schemas/codes/deadlines.json` içinde sürümlü bilgi olarak tutulur. |

---

## Çoklu Mağaza (Multistore) ve Güncellenebilirlik

- **Multistore:** Her mağaza (`store_id`, `website/store_view`, `id_shop`, `blog_id`/profil) kendi VKN/TCKN, MERSİS, KEP, alan adı, ETBİS rolü (`hs`, `hs_export`, `ahs`, `infrastructure`), ödeme/kargo eşleştirmeleri ve para birimi ile izole yönetilir. Raporlar mağaza bazlı ayrı veya aynı VKN altında konsolide üretilebilir ([MULTISTORE.md](docs/MULTISTORE.md)).
- **Güncellenebilirlik:** SemVer sürümleme, yalnızca `https://` ve **SHA-256** doğrulamalı `manifest.json` kontrolü, idempotent `MigrationRunner` ve e-Devlet'ten indirilen güncel boş CSV şablonunu kod değiştirmeden içe aktarma ([UPDATE_MECHANISM.md](docs/UPDATE_MECHANISM.md)).
- **KVKK / Gizlilik:** Sınır ötesi hacim raporlarına müşteri adı, e-posta, telefon, adres gibi PII alanları alınmaz; destek katmanında `PiiMasker` bulunur ([SECURITY.md](SECURITY.md)).

---

## Geliştiriciler İçin Mimari ve Doğrulama

```text
Ebsis/
├── README.md, LICENSE, CONTRIBUTING.md, SECURITY.md, CHANGELOG.md
├── .github/workflows/release.yml   # Tag push ile PHP 8.2 test + tek-ZIP Release yayini
├── docs/                           # Mevzuat, mimari, multistore, shared contract, release
├── ebsis-core/                     # Platformdan bagimsiz PHP 8.1+ cekirdek (ebsis/core)
│   ├── schemas/                    # 249 ISO ulke, 81 il, odeme/kargo, 4 surumlu CSV sablonu
│   ├── src/                        # autoload.php, Contracts, Models, Services, Updater, Support
│   └── tests/run.php               # Bagimsiz calisan birim test paketi
├── platforms/                      # OpenCart 3/4, Magento 2, PrestaShop 8/9, WooCommerce HPOS
├── updates/                        # manifest.schema.json & manifest.example.json
└── scripts/                        # build-packages.sh, validate-all.php, validate_static.py
```

```bash
# PHP 8.1+ ortaminda tum syntax ve birim testleri:
php scripts/validate-all.php
php ebsis-core/tests/run.php

# Statik JSON/XML/PSR-4 ve sozlesme kontrolu (Python 3):
python3 scripts/validate_static.py

# Tek-ZIP dagitim paketleri ve dist/manifest.json uretimi:
bash scripts/build-packages.sh --version 0.1.0
```

Detaylı dokümantasyon: [MEVZUAT_VE_TEKNIK_ARASTIRMA.md](docs/MEVZUAT_VE_TEKNIK_ARASTIRMA.md) · [ARCHITECTURE.md](docs/ARCHITECTURE.md) · [SHARED_CONTRACT.md](docs/SHARED_CONTRACT.md) · [TEMPLATE_SPEC.md](docs/TEMPLATE_SPEC.md) · [BUILD_AND_RELEASE.md](docs/BUILD_AND_RELEASE.md) · [CONTRIBUTING.md](CONTRIBUTING.md)

---

## English Summary

**EBSIS** is an open-source (MIT), multistore-ready PHP 8.1+ compliance toolkit for **ETBİS (Electronic Commerce Information System of the Ministry of Trade of Türkiye)** with ready-to-install **single-ZIP** adapters for **WordPress/WooCommerce (HPOS)**, **OpenCart 3.x & 4.x**, **PrestaShop 8.x/9.x**, and **Magento 2 / Adobe Commerce**.

- **No fake APIs / No deprecated QR codes:** Standard service providers in Türkiye do not have a public ETBİS API (submissions happen via e-Devlet and `.csv` uploads), and the ETBİS QR badge program was retired in August/September 2025. EBSIS focuses on real operational needs: cross-border annual volume aggregation (deducting refunds/cancellations, deduplicating orders, converting currencies to TRY), RFC 4180 CSV generation & pre-upload validation (dot-decimal rule, empty-period header-only CSV, formula injection protection), 30-day configuration change detection, deadline reminders, and a `LegacyQrScanner` to clean up dead QR snippets.
- **One-click download:** Ready single-ZIP packages with bundled `ebsis-core` and SHA-256 verified `manifest.json` are published under [GitHub Releases](https://github.com/ugurulusans/Ebsis/releases).
- **Disclaimer:** This is an independent community project and is not affiliated with or endorsed by the Ministry of Trade of Türkiye.
