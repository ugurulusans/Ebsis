# EBSIS — Türkiye E-Ticaret Siteleri için Açık Kaynak ETBİS Uyum Eklentisi

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777bb4.svg)](ebsis-core/composer.json)
[![OpenCart 3/4](https://img.shields.io/badge/OpenCart-3.x%20%2F%204.x-23a8f2.svg)](platforms/opencart/README.md)
[![Magento 2](https://img.shields.io/badge/Magento-2.4%2B-f26322.svg)](platforms/magento/README.md)
[![PrestaShop 8/9](https://img.shields.io/badge/PrestaShop-8.x%20%2F%209.x-df0067.svg)](platforms/prestashop/README.md)
[![WooCommerce](https://img.shields.io/badge/WooCommerce-HPOS%20Ready-96588a.svg)](platforms/wordpress-woocommerce/README.md)
[![Releases](https://img.shields.io/github/v/release/ugurulusans/Ebsis?include_prereleases&label=Releases)](https://github.com/ugurulusans/Ebsis/releases)

**EBSIS**, Türkiye'de e-ticaret yapan işletmelerin **ETBİS (Elektronik Ticaret Bilgi Sistemi)** bildirim süreçlerini kolaylaştıran, ücretsiz ve açık kaynaklı bir eklenti paketidir. Mağazanızdaki yapılandırma değişikliklerini 30 günlük yasal süre için izler, sınır ötesi satış ve pazaryeri `.csv` raporlarını ETBİS biçimine uygun üretip yükleme öncesi kontrol eder.

> **Mağaza Sahipleri İçin Tek Kural:** **Tek ZIP dosyasını indirip kurun; ayrı bir çekirdek (`core`) kurulumu ve komut satırı işlemi gerekmez.**
>
> **Ön Sürüm Uyarısı:** **`v0.1.0-alpha` bir ön sürümdür** (canlı PHP 8.1+ mağaza doğrulamaları devam etmektedir). Canlı mağazanıza kurmadan önce mutlaka **test (staging) ortamında** deneyin ve yedek alın.

---

## Tek Tıkla İndir (`v0.1.0-alpha` Ön Sürüm)

Kullandığınız e-ticaret sistemine ait **hazır tek ZIP** dosyasını aşağıdan doğrudan indirin (tüm paketlerin içinde ortak çekirdek gömülüdür; tüm sürümler için [Releases](https://github.com/ugurulusans/Ebsis/releases)):

| E-Ticaret Platformu | Desteklenen Sürüm | Doğrudan İndirme (Tek ZIP) |
| --- | --- | --- |
| **WordPress / WooCommerce** | WP 6.4+, WC 8.x/9.x (HPOS uyumlu) | [`ebsis-woocommerce-v0.1.0.zip`](https://github.com/ugurulusans/Ebsis/releases/download/v0.1.0-alpha/ebsis-woocommerce-v0.1.0.zip) |
| **OpenCart 4.x** | OpenCart 4.0.2+ / 4.1.x | [`ebsis-opencart-4x-v0.1.0.ocmod.zip`](https://github.com/ugurulusans/Ebsis/releases/download/v0.1.0-alpha/ebsis-opencart-4x-v0.1.0.ocmod.zip) |
| **OpenCart 3.x** | OpenCart 3.0.3.8+ | [`ebsis-opencart-3x-v0.1.0.ocmod.zip`](https://github.com/ugurulusans/Ebsis/releases/download/v0.1.0-alpha/ebsis-opencart-3x-v0.1.0.ocmod.zip) |
| **PrestaShop** | PrestaShop 8.x / 9.x | [`ebsis-prestashop-v0.1.0.zip`](https://github.com/ugurulusans/Ebsis/releases/download/v0.1.0-alpha/ebsis-prestashop-v0.1.0.zip) |
| **Magento 2 / Adobe Commerce** | Magento 2.4.6+ | [`ebsis-magento2-v0.1.0.zip`](https://github.com/ugurulusans/Ebsis/releases/download/v0.1.0-alpha/ebsis-magento2-v0.1.0.zip) |

---

## 3 Adımda Hızlı Kurulum

### 1. İndirdiğiniz ZIP Dosyasını Yönetim Panelinden Yükleyin
- **WordPress / WooCommerce:** Yönetim panelinde `Eklentiler → Yeni Ekle → Eklenti Yükle` ekranından ZIP dosyasını seçip **Hemen Yükle** ve **Etkinleştir** butonlarına tıklayın.
- **OpenCart 4.x:** Yönetim panelinde `Eklentiler → Yükleyici (Installer)` üzerinden `.ocmod.zip` dosyasını yükleyip kurun.
- **OpenCart 3.x:** Yönetim panelinde `Eklentiler → Yükleyici` üzerinden `.ocmod.zip` dosyasını yükleyin, ardından `Modifikasyonlar → Yenile` yapıp modülü etkinleştirin.
- **PrestaShop 8/9:** Yönetim panelinde `Modüller → Modül Yöneticisi → Modül Yükle` ekranından ZIP dosyasını yükleyin.
- **Magento 2:** ZIP içeriğini `app/code/Ebsis/Compliance/` klasörüne çıkarın *(Magento 2 gereği sunucuda standart `bin/magento setup:upgrade` adımı uygulanır)*.

### 2. 3 Soruluk Kurulum Sihirbazını Doldurun
Yönetim panelindeki **ETBİS / EBSIS** ekranını açıp mağazanız için yalnızca temel bilgileri girin:
1. **İşletme Kimliği:** VKN/TCKN, MERSİS, KEP adresi ve alan adı.
2. **ETBİS Rolü:** Standart site (`hs`), yurt dışına satış yapan site (`hs_export`), pazaryeri (`ahs`) veya altyapı sağlayıcı (`infrastructure`).
3. **Ödeme & Kargo Eşleştirmesi:** Aktif ödeme ve kargo yöntemlerinizi seçip kaydedin.

### 3. e-Devlet Boş CSV Şablonunu Yükleyin ve Doğrulanmış Raporunuzu İndirin
- e-Devlet ETBİS ekranından döneme ait güncel **örnek boş `.csv` şablonunu** indirip paneldeki şablon alanına yükleyin (sütun sırası değişmiş olsa bile başlık adına göre otomatik eşleştirilir).
- Tek tıkla raporunuzu üretin, yükleme öncesi dahili doğrulayıcıdan (`CsvValidator`) geçirin ve hazır `.csv` dosyasını e-Devlet'e yükleyin.

---

## Bilmeniz Gereken Önemli Gerçekler

- **Standart siteler için açık ETBİS API'si yoktur:** T.C. Ticaret Bakanlığı, standart Hizmet Sağlayıcılar (HS) için genel erişimli bir REST/SOAP API sunmaz. İlk kayıt ve bilgi güncellemeleri e-Devlet üzerinden, dönemsel toplu bildirimler ise `.csv` yükleme ile yapılır. EBSIS sahte bir API bağlantısı varmış gibi davranmaz; gerçek operasyonel işleri (veri hazırlama, iade düşümü, CSV biçim kontrolü, süre takibi) çözer.
- **ETBİS karekod (QR) uygulaması kaldırıldı:** Ticaret Bakanlığı, **Ağustos/Eylül 2025** itibarıyla ETBİS karekod uygulamasını sonlandırmıştır ve eski karekod bağlantıları artık çalışmamaktadır. Bu nedenle EBSIS **yeni karekod üretmez**; bunun yerine sitenizin footer/tema kodlarında kalan eski/ölü karekod kalıntılarını bulmanıza yardımcı olan **Eski QR Tarayıcısı** içerir. *(Karekodun kalkması ETBİS kayıt ve bildirim yükümlülüğünü kaldırmaz.)*
- **Temel yasal süreler:**
  - KEP, ödeme kuruluşu, kargo, alan adı, altyapı, veritabanı ülkesi vb. değişikliklerde **30 gün içinde** güncelleme.
  - Sınır ötesi e-ticaret (e-ihracat) yapan siteler için her yıl en geç **31 Mart**'a kadar önceki yılın (1 Ocak–31 Aralık) hacim bildirimi.
  - Aracı Hizmet Sağlayıcı (pazaryeri) ve Altyapı Sağlayıcılar için takip eden ayın son günü **24:00**'e kadar aylık `.csv` bildirimi (işlem olmayan aylarda yalnızca başlık satırlı tek satır CSV).
- **İdari para cezaları (bilgilendirme referansı):** Bildirim yükümlülüğüne aykırılık için referans ceza aralığı **2026** yılında **143.102 TL – 715.516 TL**, **1 Ocak 2027** itibarıyla **182.927 TL – 914.644 TL** düzeyindedir *(her yıl yeniden değerleme oranına göre değişebilir)*.

> **Yasal Sorumluluk Reddi:** EBSIS bağımsız ve açık kaynaklı bir topluluk projesidir; **T.C. Ticaret Bakanlığı veya ETBİS ile resmî bir bağı/entegrasyonu yoktur** ve hukuki ya da mali müşavirlik danışmanlığı yerine geçmez. e-Devlet üzerinden yapılan bildirimlerin doğruluğu ve yasal sürelerin takibi işletmenin sorumluluğundadır.

---

## Çoklu Mağaza (Multistore)

Aynı panel altında birden fazla alan adı, marka veya şirket yönetiyorsanız EBSIS her mağazayı ayrı izler:
- OpenCart (`store_id`), Magento 2 (`website / store / store_view`), PrestaShop (`Shop` / `ShopGroup`) ve WordPress/WooCommerce (Multisite veya mağaza profilleri) ile uyumludur.
- Her mağaza kendi VKN/TCKN, KEP, alan adı, rol, para birimi ve ödeme/kargo eşleştirmesine sahiptir; bir mağazadaki değişiklik diğerine karışmaz.
- Raporlar mağaza bazında **ayrı** veya aynı VKN altındaki mağazalar için **konsolide** üretilebilir (farklı VKN'ler asla karıştırılmaz).

---

## Otomatik Güncelleme ve Güvenlik

- **HTTPS + SHA-256 Zorunluluğu:** Güncelleme bildirimleri yalnızca `https://` adreslerini kabul eder (`http://` ve `file://` reddedilir) ve tüm paketler SHA-256 özeti ile doğrulanır.
- **Sıfır Gizli Anahtar & KVKK Odaklılık:** Eklenti harici bir sunucuya sipariş/müşteri verisi göndermez. Sınır ötesi hacim raporlarına müşteri adı, e-posta, telefon veya adres gibi kişisel veriler dahil edilmez; log çıktıları için maskeleme (`PiiMasker`) bulunur.
- **CSV Güvenliği:** Ondalık ayracı her zaman nokta (`.`) olarak yazılır, çok satırlı tırnaklı alanlar (RFC 4180) doğru ayrıştırılır ve elektronik tablo formül enjeksiyonuna (`=`, `+`, `-`, `@`) karşı koruma uygulanır.

---

<details>
<summary>Geliştiriciler için</summary>

### Ortak Çekirdek (`ebsis-core/`)
`ebsis-core/` klasörü tüm e-ticaret platformları tarafından paylaşılan, harici bağımlılığı olmayan PHP 8.1+ çekirdeğidir (Composer olmadan da çalışan `ebsis-core/src/autoload.php` içerir). Son kullanıcı paketleri üretilirken bu çekirdek her platform ZIP'inin içine otomatik olarak gömülür.

### Komutlar
```bash
# PHP 8.1+ ortamında syntax (php -l) ve çekirdek birim testleri
php scripts/validate-all.php
php ebsis-core/tests/run.php

# Python 3 ile statik JSON, XML, PSR-4 ve sözleşme doğrulaması
python3 scripts/validate_static.py

# Tüm platformlar için hazır tek-ZIP paketleri ve dist/manifest.json üretimi
bash scripts/build-packages.sh --version 0.1.0
```

### Dokümantasyon ve Proje Dosyaları
- [Mevzuat ve Teknik Araştırma](docs/MEVZUAT_VE_TEKNIK_ARASTIRMA.md)
- [Mimari Tasarım](docs/ARCHITECTURE.md)
- [Ortak Entegrasyon Sözleşmesi (Shared Contract)](docs/SHARED_CONTRACT.md)
- [Çoklu Mağaza Tasarımı](docs/MULTISTORE.md)
- [CSV Şablon Spesifikasyonu](docs/TEMPLATE_SPEC.md)
- [Güncelleme Mekanizması](docs/UPDATE_MECHANISM.md)
- [Paketleme ve Sürüm Süreci](docs/BUILD_AND_RELEASE.md)
- [Katkı Rehberi (CONTRIBUTING.md)](CONTRIBUTING.md)
- [Güvenlik Politikası (SECURITY.md)](SECURITY.md)
- [Değişiklik Günlüğü (CHANGELOG.md)](CHANGELOG.md)

</details>

---

## English Summary

**EBSIS** is an open-source (MIT), multistore-ready PHP 8.1+ compliance suite for **ETBİS (Türkiye Ministry of Trade Electronic Commerce Information System)** with ready-to-install **single-ZIP** packages (bundled with `ebsis-core`) for **WooCommerce (HPOS)**, **OpenCart 3.x & 4.x**, **PrestaShop 8.x/9.x**, and **Magento 2 / Adobe Commerce**.

- **Practical compliance:** Standard Turkish online stores have no public ETBİS API (registrations use e-Devlet and periodic filings use `.csv`), and the ETBİS QR code program was discontinued in August/September 2025. EBSIS provides 30-day configuration change tracking, cross-border annual sales aggregation (deducting cancellations/refunds, deduplicating orders, converting to TRY), RFC 4180 CSV export & pre-upload validation, custom e-Devlet header matching, and a legacy QR cleanup scanner.
- **Pre-release notice & disclaimer:** `v0.1.0-alpha` is a pre-release — test in staging before production use. This is an independent community project and is not affiliated with the Ministry of Trade of Türkiye.

## Lisans

Bu proje **MIT Lisansı** ile lisanslanmıştır. Ayrıntılar için [LICENSE](LICENSE) dosyasına bakın.
