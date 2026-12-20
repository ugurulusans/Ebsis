# Güvenlik Politikası (SECURITY)

## 1. Güvenlik Açığı Bildirimi

Bir güvenlik açığı tespit ederseniz lütfen herkese açık (public) bir GitHub Issue **açmayın**. Bunun yerine:
- GitHub deposu üzerindeki **Security → Advisories → Report a vulnerability** (Private Vulnerability Reporting) özelliğini kullanın:
  `https://github.com/ugurulusans/Ebsis/security/advisories/new`
- Raporda etkilenen paket (`ebsis-core` veya ilgili platform adaptörü), sürüm numarası, yeniden üretme adımları ve olası etkiyi paylaşın.

## 2. Güncelleme ve Bütünlük Politikası (HTTPS & SHA-256)

- `updates/manifest.schema.json` ve `Ebsis\Core\Services\Updater` yalnızca **`https://`** şemasına sahip `download_url` ve `changelog_url` adreslerini kabul eder; `http://` ve `file://` şemaları güvenlik gerekçesiyle reddedilir.
- Tüm dağıtım paketleri yerel doğrulama ve `scripts/build-packages.sh` paketleme adımı sonrasında **SHA-256** özet değerleriyle (`.sha256` ve `manifest.json`) GitHub Releases üzerinden yayımlanır. Kurulum veya otomatik güncelleme öncesinde SHA-256 doğrulaması yapılması zorunludur.
- CSV dışa aktarımlarında (`CsvSanitizer` / `CsvExporter`), elektronik tablo yazılımlarında kod çalışmasını önlemek için başlık ve metin hücrelerinde formül enjeksiyonu (DDE: `=`, `+`, `-`, `@`) koruması uygulanır.

## 3. KVKK ve Kişisel Veri (PII) İlkeleri

- **Veri Minimizasyonu:** `ebsis-core` sınır ötesi satış hacmi hesaplamasında son tüketiciye ait kişisel verileri (ad-soyad, e-posta, telefon, TCKN, açık adres) işlem modeline (`OrderRecord`) dahil etmez.
- **Maskeleme:** Log ve hata çıktılarında hassas alanları maskelemek için `Ebsis\Core\Support\PiiMasker` kullanılmalıdır.
- **Arşivleme:** Bildirilen CSV dosyalarının ham kopyası yerine yalnızca SHA-256 özeti ve tarih/dönem üst verisi saklanır.
- **Sorumluluk:** E-ticaret sitenizdeki veri saklama, erişim yetkisi ve KVKK aydınlatma/güvenlik tedbirlerinden işletme sorumludur.
