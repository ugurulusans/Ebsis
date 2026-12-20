# Paketleme, Doğrulama ve Sürüm Süreci

## 1. Platform Paketlerinin Oluşturulması

`scripts/build-packages.sh` betiği, `ebsis-core` çekirdeğini her platform adaptörünün beklediği konuma yerleştirerek sürüm numaralı dağıtım paketleri üretir:

| Hedef | Çıktı Paketi | `ebsis-core` Yerleşimi |
| --- | --- | --- |
| OpenCart 3.x | `dist/ebsis-opencart-3x-v{VERSION}.ocmod.zip` | `upload/system/library/ebsis-core/` |
| OpenCart 4.x | `dist/ebsis-opencart-4x-v{VERSION}.ocmod.zip` | `system/library/ebsis-core/` |
| Magento 2 | `dist/ebsis-magento2-v{VERSION}.zip` | Composer bağımlılığı (`ebsis/core`) veya `lib/ebsis-core/` |
| PrestaShop 8/9 | `dist/ebsis-prestashop-v{VERSION}.zip` | `ebsiscompliance/vendor/ebsis/core/` |
| WordPress / WooCommerce | `dist/ebsis-woocommerce-v{VERSION}.zip` | `ebsis-compliance/vendor/ebsis/core/` |

### Kullanım

```bash
# Dry-run (dosya yazmadan paketleme planını doğrular)
bash scripts/build-packages.sh --dry-run

# Gerçek sürüm paketlerini üret (zip veya python3 zipfile kullanır)
bash scripts/build-packages.sh --version 0.1.0
```

Not: Makinede `zip` komutu yoksa betik otomatik olarak `python3 -m zipfile` yedek mekanizmasını kullanır ve her paket için `.sha256` özet dosyası üretir.

## 2. Doğrulama Komutları

```bash
# PHP 8.1+ kurulu ortamlarda:
php scripts/validate-all.php

# PHP olmayan ortamlarda statik denetim (JSON, XML, PSR-4, PHP açılış/parantez):
python3 scripts/validate_static.py
```

## 3. Sürüm Yayın Kontrol Listesi

1. `CHANGELOG.md` ve ilgili `composer.json` / `install.json` / `module.xml` / eklenti başlıklarındaki sürümleri güncelle.
2. `php scripts/validate-all.php` ile `php -l` + tüm birim testlerinin geçtiğini doğrula.
3. `bash scripts/build-packages.sh --version X.Y.Z` ile dağıtım paketlerini ve SHA-256 özetlerini üret.
4. `updates/manifest.json` dosyasını yeni sürüm, `download_url`, `sha256` ve `changelog` ile güncelle.
5. Hedef platformların staging kurulumlarında kurulum, multistore ve upgrade senaryolarını test et.
