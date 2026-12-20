# Katkı Rehberi (CONTRIBUTING)

**EBSIS**, Türkiye'deki e-ticaret işletmelerinin ETBİS (Elektronik Ticaret Bilgi Sistemi) bildirim ve uyum süreçlerini kolaylaştırmak için geliştirilen açık kaynaklı (MIT) bir projedir. Her türlü hata bildirimi, mevzuat/şablon güncellemesi ve platform geliştirmesi memnuniyetle karşılanır.

## 1. Proje Yapısı (`ebsis-core` + `platforms/` Ayrımı)

- **`ebsis-core/`**: Platformdan bağımsız PHP 8.1+ iş kuralları (CSV üretim/doğrulama, 30 günlük değişiklik takibi, takvim, eski QR tarayıcı, güncelleme motoru, kod listeleri ve şablonlar). Sıfır harici Composer bağımlılığı hedeflenir.
- **`platforms/`**: Yalnızca ilgili e-ticaret sisteminin adaptör katmanı (`opencart`, `magento`, `prestashop`, `wordpress-woocommerce`). İş kurallarını platformlara kopyalamayın; ortak kuralı `ebsis-core/` içine ekleyin.
- **`docs/SHARED_CONTRACT.md`**: Çekirdek ile platformlar arasındaki kesin arayüz sözleşmesi.

## 2. e-Devlet Güncel CSV Şablon Katkısı

Ticaret Bakanlığı'nın e-Devlet oturumu içinde sunduğu güncel boş `.csv` şablon başlıklarını doğrulayabilen topluluk üyeleri:
1. **Gerçek işletme/müşteri verisi içermeyen** yalnızca başlık satırını ve ayraç bilgisini paylaşın.
2. İlgili `ebsis-core/schemas/templates/*.json` veya `ebsis-core/schemas/codes/*.json` dosyasını güncelleyip `schema_version`, `updated_at` ve `source_note` alanlarını düzenleyin.
3. Örnek PR içinde `ebsis-core/tests/run.php` testini ekleyin.

## 3. Pull Request Kontrol Listesi

PR açmadan önce şu doğrulamaları çalıştırın:

```bash
# PHP 8.1+ kurulu ortamda:
php scripts/validate-all.php
php ebsis-core/tests/run.php

# Statik JSON/XML/PSR-4/sözleşme denetimi (Python 3):
python3 scripts/validate_static.py

# Tek-ZIP paketleme testi:
bash scripts/build-packages.sh --dry-run
```

- [ ] `ebsis-core/` içinde sıfır zorunlu harici bağımlılık korundu ve `src/autoload.php` ile Composer'sız yükleme çalışıyor.
- [ ] Sahte ETBİS API endpoint'i veya sonlandırılmış ETBİS karekod üreticisi eklenmedi.
- [ ] CSV çıktılarında ondalık ayracı nokta (`.`), boş ay tek satır başlık kuralı ve formül koruması bozulmadı.
- [ ] Gerçek VKN/TCKN, müşteri e-postası, telefon, API anahtarı veya şifre repoya eklenmedi.
- [ ] İlgili değişiklik `CHANGELOG.md` dosyasına işlendi.
