<?php

declare(strict_types=1);

/**
 * Bagimsiz calisabilen ebsis-core dogrulama ve birim test paketi.
 * Calistirma: php ebsis-core/tests/run.php
 */

require_once dirname(__DIR__) . '/src/autoload.php';

use Ebsis\Core\Config\InMemoryConfigStorage;
use Ebsis\Core\Config\LocalFileUpdateFeedClient;
use Ebsis\Core\Config\StaticExchangeRateProvider;
use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Contracts\OrderProviderInterface;
use Ebsis\Core\Contracts\UpdateFeedClientInterface;
use Ebsis\Core\Models\ConfigSnapshot;
use Ebsis\Core\Models\LegacyQrFinding;
use Ebsis\Core\Models\OrderRecord;
use Ebsis\Core\Models\ReminderItem;
use Ebsis\Core\Models\StoreContext;
use Ebsis\Core\Schema\CodeListLoader;
use Ebsis\Core\Services\ChangeDetector;
use Ebsis\Core\Services\ComplianceCalendar;
use Ebsis\Core\Services\CrossBorderReportBuilder;
use Ebsis\Core\Services\CsvExporter;
use Ebsis\Core\Services\CsvValidator;
use Ebsis\Core\Services\LegacyQrScanner;
use Ebsis\Core\Services\TemplateRegistry;
use Ebsis\Core\Services\Updater;
use Ebsis\Core\Support\CsvSanitizer;
use Ebsis\Core\Support\PiiMasker;
use Ebsis\Core\Support\SemVer;
use Ebsis\Core\Updater\MigrationInterface;
use Ebsis\Core\Updater\MigrationRunner;

$passed = 0;
$failed = 0;

/**
 * @param callable(): void $fn
 */
$runTest = static function (string $name, callable $fn) use (&$passed, &$failed): void {
    try {
        $fn();
        $passed++;
        echo "[PASS] {$name}\n";
    } catch (\Throwable $e) {
        $failed++;
        echo "[FAIL] {$name}: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n";
    }
};

$assertSame = static function (mixed $expected, mixed $actual, string $message = ''): void {
    if ($expected !== $actual) {
        throw new \RuntimeException(
            sprintf(
                '%s Beklenen: %s, Gercek: %s',
                $message !== '' ? ($message . ' |') : '',
                var_export($expected, true),
                var_export($actual, true)
            )
        );
    }
};

$assertTrue = static function (bool $condition, string $message = 'Kosul saglanmadi'): void {
    if (!$condition) {
        throw new \RuntimeException($message);
    }
};

// 1. Multistore izolasyonu, konsolidasyonu, iade/iptal dusumu ve doviz cevrimi
$runTest('CrossBorderReportBuilder multistore isolation, VKN consolidation and refund deduction', static function () use ($assertSame): void {
    $storeTr = new StoreContext(
        storeKey: 'store_tr',
        name: 'Marka TR',
        domain: 'marka.com.tr',
        vknTckn: '1234567890',
        mersis: '0123456789000011',
        kep: 'marka@hs01.kep.tr',
        role: StoreContext::ROLE_HS_EXPORT,
        baseCurrency: 'TRY',
        paymentMappings: ['iyzico_cc' => 'CREDIT_CARD', 'stripe' => 'INTERNATIONAL_WALLET'],
    );
    $storeEu = new StoreContext(
        storeKey: 'store_eu',
        name: 'Marka EU (Ayni VKN)',
        domain: 'eu.marka.com',
        vknTckn: '1234567890',
        role: StoreContext::ROLE_HS_EXPORT,
        baseCurrency: 'EUR',
        paymentMappings: ['stripe' => 'INTERNATIONAL_WALLET'],
    );
    $storeOtherVkn = new StoreContext(
        storeKey: 'store_other',
        name: 'Baska Sirket',
        domain: 'baska.com',
        vknTckn: '9876543210',
        role: StoreContext::ROLE_HS_EXPORT,
        baseCurrency: 'USD',
        paymentMappings: ['stripe' => 'INTERNATIONAL_WALLET'],
    );

    $ordersByStore = [
        'store_tr' => [
            // Yurt ici siparis -> haric tutulmali
            new OrderRecord('1', 'store_tr', new \DateTimeImmutable('2025-05-10'), 'TR', 'iyzico_cc', 'TRY', 1000.0),
            // DE kismi iadeli siparis: 200 EUR gross - 50 EUR refund = 150 EUR * 40 = 6000 TRY
            new OrderRecord('2', 'store_tr', new \DateTimeImmutable('2025-06-15'), 'DE', 'stripe', 'EUR', 200.0, 50.0, OrderRecord::STATUS_PARTIALLY_REFUNDED),
            // Ayni store_tr + orderId '2' yinelenirse tekillestirilmeli (cift sayim olmamali)
            new OrderRecord('2', 'store_tr', new \DateTimeImmutable('2025-06-15'), 'DE', 'stripe', 'EUR', 200.0, 50.0, OrderRecord::STATUS_PARTIALLY_REFUNDED),
            // DE iptal siparis -> haric tutulmali
            new OrderRecord('3', 'store_tr', new \DateTimeImmutable('2025-07-01'), 'DE', 'stripe', 'EUR', 300.0, 0.0, OrderRecord::STATUS_CANCELLED),
            // DE tam iade -> haric tutulmali
            new OrderRecord('4', 'store_tr', new \DateTimeImmutable('2025-07-02'), 'DE', 'stripe', 'EUR', 100.0, 100.0, OrderRecord::STATUS_REFUNDED),
        ],
        'store_eu' => [
            // DE 100 EUR * 40 = 4000 TRY
            new OrderRecord('5', 'store_eu', new \DateTimeImmutable('2025-08-20'), 'DE', 'stripe', 'EUR', 100.0),
        ],
        'store_other' => [
            // US 100 USD * 35 = 3500 TRY (farkli VKN)
            new OrderRecord('6', 'store_other', new \DateTimeImmutable('2025-09-10'), 'US', 'stripe', 'USD', 100.0),
        ],
    ];

    $orderProvider = new class ($ordersByStore) implements OrderProviderInterface {
        /** @param array<string, OrderRecord[]> $orders */
        public function __construct(private readonly array $orders)
        {
        }

        public function getOrders(string $storeKey, \DateTimeImmutable $from, \DateTimeImmutable $to): array
        {
            return $this->orders[$storeKey] ?? [];
        }
    };

    $rates = new StaticExchangeRateProvider(['EUR' => 40.0, 'USD' => 35.0]);
    $builder = new CrossBorderReportBuilder($orderProvider, $rates);

    $perStore = $builder->buildPerStore([$storeTr, $storeEu, $storeOtherVkn], 2025);
    $assertSame(1, count($perStore['store_tr']), 'store_tr tek DE satiri uretmeli');
    $assertSame(6000.0, $perStore['store_tr'][0]->netAmountTry, 'Kismi iade dusulmus net TRY tutari');
    $assertSame(4000.0, $perStore['store_eu'][0]->netAmountTry, 'store_eu tutari');

    $consolidated = $builder->buildConsolidatedByVkn([$storeTr, $storeEu, $storeOtherVkn], 2025);
    $assertSame(2, count($consolidated), 'Iki farkli VKN grubu olmali');
    $assertSame('1234567890', $consolidated['1234567890'][0]->scopeKey, 'Sayisal VKN string scopeKey olarak korunmali (strict_types TypeError olmamali)');
    $assertSame(10000.0, $consolidated['1234567890'][0]->netAmountTry, 'Ayni VKN magazalari 6000+4000=10000 olarak birlesmeli (yinelenen siparis tekillestirilmis)');
    $assertSame(2, $consolidated['1234567890'][0]->orderCount, 'Konsolide siparis adedi 2 olmali');
    $assertSame(3500.0, $consolidated['9876543210'][0]->netAmountTry, 'Farkli VKN karismamali');

    // strict_types=1 ortamlarda 64-bit PHP'nin sayisal dizi anahtarini int'e cevirmesine karsi
    // buildConsolidatedGroupsByVkn() her zaman string dis anahtar ("vkn:...") ve string vkn_tckn dondurur
    $strictStringConsumer = static fn (string $vknKey, string $vknValue): string => $vknKey . '=' . $vknValue;
    $strictGroups = $builder->buildConsolidatedGroupsByVkn([$storeTr, $storeEu, $storeOtherVkn], 2025);
    $assertSame(2, count($strictGroups));
    foreach ($strictGroups as $safeKey => $group) {
        $assertSame(true, is_string($safeKey), 'buildConsolidatedGroupsByVkn dis anahtari daima string olmali');
        $assertSame(true, str_starts_with($safeKey, 'vkn:'));
        $assertSame(true, is_string($group['vkn_tckn']));
        $assertSame($safeKey . '=' . $group['vkn_tckn'], $strictStringConsumer($safeKey, $group['vkn_tckn']));
        foreach ($group['rows'] as $row) {
            $assertSame($group['vkn_tckn'], $row->scopeKey);
        }
    }
});

// 2. Bos ay tek satir baslik CSV ve dogrulama
$runTest('CsvExporter & CsvValidator empty period single-line header rule', static function () use ($assertSame, $assertTrue): void {
    $registry = new TemplateRegistry();
    $template = $registry->get('ahs_monthly_metrics');
    $exporter = new CsvExporter();
    $validator = new CsvValidator();

    $csv = $exporter->export($template, []);
    $lines = explode("\n", $csv);
    $assertSame(1, count($lines), 'Veri olmayan donemde yalnizca baslik satiri (tek satir) olmali');

    $report = $validator->validate($csv, $template);
    $assertTrue($report['valid'], 'Bos donem tek satir CSV gecerli olmali');
    $assertTrue($report['is_empty_period'], 'is_empty_period true olmali');
    $assertSame(0, $report['row_count']);
});

// 3. Virgullu ondalik yakalama ve formul enjeksiyonu korumasi
$runTest('CsvValidator catches comma decimal and CsvExporter protects formula injection', static function () use ($assertSame, $assertTrue): void {
    $registry = new TemplateRegistry();
    $template = $registry->get('ahs_monthly_vendors');
    $exporter = new CsvExporter();
    $validator = new CsvValidator();

    $csvWithFormula = $exporter->export($template, [[
        'period_year' => 2026,
        'period_month' => 11,
        'vkn_tckn' => '1234567890',
        'mersis_no' => '',
        'trade_name' => '=CMD|\' /C calc\'!A0',
        'province_code' => '34',
        'category_code' => 'ELEKTRONIK',
        'gross_volume_try' => 100000.25,
        'order_count' => 12,
    ]]);

    $assertTrue(str_contains($csvWithFormula, "'=CMD"), 'Metin hucresindeki formul tetikleyici tek tirnakla notrlenmeli');
    $assertTrue(str_contains($csvWithFormula, '100000.25'), 'Ondalik nokta ile yazilmali');

    $validReport = $validator->validate($csvWithFormula, $template);
    $assertTrue($validReport['valid'], 'Export edilen CSV dogrulamadan gecmeli');

    // Virgullu ondalik hatasi yakalama
    $badCsv = "DONEM_YIL,DONEM_AY,VKN_TCKN,MERSIS_NO,UNVAN,IL_KODU,KATEGORI_KODU,ISLEM_HACMI_TRY,SIPARIS_ADEDI\n"
        . "2026,11,1234567890,,Ornek A.S.,34,GENEL,\"100000,25\",5";
    $badReport = $validator->validate($badCsv, $template);
    $assertSame(false, $badReport['valid'], 'Virgullu ondalik reddedilmeli');
    $codes = array_column($badReport['errors'], 'code');
    $assertTrue(in_array('COMMA_DECIMAL_NOT_ALLOWED', $codes, true), 'COMMA_DECIMAL_NOT_ALLOWED hata kodu donmeli');
});

// 4. Custom e-Devlet CSV basligi ice aktarma (noktali virgul ayracli)
$runTest('TemplateRegistry imports custom semicolon e-Devlet CSV template override', static function () use ($assertSame, $assertTrue): void {
    $storage = new InMemoryConfigStorage();
    $registry = new TemplateRegistry(null, $storage);

    $sampleFromEdevlet = "\xEF\xBB\xBFYIL_BILGISI;HEDEF_ULKE;ODEME_ARACI;ADET;HACIM_TL\r\n";
    $custom = $registry->importCustomCsvHeader('cross_border_annual', $sampleFromEdevlet, 'store_1', '2026.12-edevlet');

    $assertSame(';', $custom->delimiter, 'Noktali virgul ayraci algilanmali');
    $assertTrue($custom->isCustomOverride, 'isCustomOverride true olmali');
    $assertSame(['YIL_BILGISI', 'HEDEF_ULKE', 'ODEME_ARACI', 'ADET', 'HACIM_TL'], $custom->getHeaders());

    $resolvedForStore1 = $registry->get('cross_border_annual', 'store_1');
    $resolvedForStore2 = $registry->get('cross_border_annual', 'store_2');
    $assertSame(';', $resolvedForStore1->delimiter, 'store_1 ozel sablonu almali');
    $assertSame(',', $resolvedForStore2->delimiter, 'store_2 yerlesik sablonda kalmali');
});

// 5. 30 gunluk degisiklik tespiti ve magaza izolasyonu
$runTest('ChangeDetector detects 30-day reportable changes per store', static function () use ($assertSame): void {
    $storage = new InMemoryConfigStorage();
    $detector = new ChangeDetector($storage, 30);

    $t0 = new \DateTimeImmutable('2026-01-10 10:00:00');
    $storeBefore = new StoreContext(
        storeKey: 'oc:0',
        name: 'Ana Magaza',
        domain: 'ornek.com.tr',
        vknTckn: '1234567890',
        kep: 'eski@hs01.kep.tr',
        role: StoreContext::ROLE_HS,
        paymentMappings: ['iyzico' => 'iyzico'],
        carrierMappings: ['yurtici' => 'YURTICI'],
    );
    $storage->saveSnapshot(ConfigSnapshot::fromStoreContext($storeBefore, $t0));

    $t1 = new \DateTimeImmutable('2026-02-01 12:00:00');
    $storeAfter = new StoreContext(
        storeKey: 'oc:0',
        name: 'Ana Magaza',
        domain: 'ornek.com.tr',
        vknTckn: '1234567890',
        kep: 'yeni@hs01.kep.tr',
        role: StoreContext::ROLE_HS,
        paymentMappings: ['iyzico' => 'iyzico', 'paytr' => 'PayTR'],
        carrierMappings: ['yurtici' => 'YURTICI'],
    );

    $events = $detector->detectForStore($storeAfter, $t1, true);
    $assertSame(2, count($events), 'KEP ve odeme saglayicisi olmak uzere 2 degisiklik tespit edilmeli');
    $fields = array_map(static fn ($e): string => $e->field, $events);
    sort($fields);
    $assertSame(['kep', 'payment_providers'], $fields);
    $assertSame('2026-03-03', $events[0]->dueAt->format('Y-m-d'), '1 Subat + 30 gun = 3 Mart 2026');
});

// 6. Yasal takvim: 31 Mart, aylik son gun (artik yil dahil) ve arsivleme
$runTest('ComplianceCalendar calculates 31 March, monthly deadlines, archive hash and penalties', static function () use ($assertSame): void {
    $storage = new InMemoryConfigStorage();
    $calendar = new ComplianceCalendar(null, $storage);

    $assertSame('2026-03-31 23:59:59', $calendar->getAnnualCrossBorderDeadline(2025)->format('Y-m-d H:i:s'));
    $assertSame('2026-02-28 23:59:59', $calendar->getMonthlyCsvDeadline(2026, 1)->format('Y-m-d H:i:s'));
    $assertSame('2024-02-29 23:59:59', $calendar->getMonthlyCsvDeadline(2024, 1)->format('Y-m-d H:i:s'));
    $assertSame('2027-01-31 23:59:59', $calendar->getMonthlyCsvDeadline(2026, 12)->format('Y-m-d H:i:s'));

    $store = new StoreContext(
        storeKey: 'wp:1:default',
        name: 'Export Magaza',
        domain: 'export.com.tr',
        vknTckn: '1234567890',
        kep: 'export@hs01.kep.tr',
        role: StoreContext::ROLE_HS_EXPORT,
    );

    $now = new \DateTimeImmutable('2026-03-20 09:00:00');
    $reminders = $calendar->buildReminders($store, $now);
    $assertSame(1, count($reminders));
    $assertSame(ReminderItem::STATUS_DUE_SOON, $reminders[0]->status);

    $entry = $calendar->markSubmitted($store->storeKey, $reminders[0]->id, 'YIL,ULKE_KODU', 'e-Devlet yuklendi', $now);
    $assertSame(64, strlen($entry['sha256']), 'SHA-256 ozeti 64 karakter olmali');

    $remindersAfter = $calendar->buildReminders($store, $now);
    $assertSame(ReminderItem::STATUS_SUBMITTED, $remindersAfter[0]->status);

    $penalty2026 = $calendar->getPenaltyReference(2026);
    $penalty2027 = $calendar->getPenaltyReference(2027);
    $assertSame(143102, $penalty2026['min']);
    $assertSame(182927, $penalty2027['min']);
});

// 7. Eski ETBIS karekod (QR) kalintisi tespiti
$runTest('LegacyQrScanner detects deprecated ETBIS QR scripts, links, images and containers', static function () use ($assertSame, $assertTrue): void {
    $scanner = new LegacyQrScanner();
    $html = <<<'HTML'
<footer>
    <div id="ETBIS">
        <a href="https://etbis.eticaret.gov.tr/sitedogrulama/123456" target="_blank">
            <img src="/assets/etbis-qr.png" alt="ETBİS'e Kayıtlıdır" />
        </a>
    </div>
    <script src="https://etbis.ticaret.gov.tr/static/etbis.js"></script>
</footer>
HTML;

    $findings = $scanner->scanHtml($html, 'footer.twig');
    $assertTrue(count($findings) >= 4, 'Container, link, img ve script kalintilari bulunmali');
    $types = array_map(static fn (LegacyQrFinding $f): string => $f->type, $findings);
    $assertTrue(in_array(LegacyQrFinding::TYPE_CONTAINER, $types, true));
    $assertTrue(in_array(LegacyQrFinding::TYPE_LINK, $types, true));
    $assertTrue(in_array(LegacyQrFinding::TYPE_IMAGE, $types, true));
    $assertTrue(in_array(LegacyQrFinding::TYPE_SCRIPT, $types, true));
    $assertSame(false, $scanner->hasLegacyQrArtifacts('<footer><p>Temiz footer</p></footer>'));
});

// 8. Guncelleme manifesti, SemVer, SHA-256 ve idempotent/rollback migration
$runTest('Updater manifest check, checksum verification and MigrationRunner idempotency/rollback', static function () use ($assertSame, $assertTrue): void {
    $storage = new InMemoryConfigStorage();

    $m1 = new class () implements MigrationInterface {
        public function getId(): string { return '2026_12_01_init'; }
        public function getVersion(): string { return '0.1.0'; }
        public function getDescription(): string { return 'Ilk sema ayari'; }
        public function up(ConfigStorageInterface $storage): void { $storage->set('__global__', 'schema_level', 1); }
        public function down(ConfigStorageInterface $storage): void { $storage->set('__global__', 'schema_level', 0); }
    };
    $m2 = new class () implements MigrationInterface {
        public function getId(): string { return '2026_12_20_v2'; }
        public function getVersion(): string { return '0.2.0'; }
        public function getDescription(): string { return 'Ikinci sema ayari'; }
        public function up(ConfigStorageInterface $storage): void { $storage->set('__global__', 'schema_level', 2); }
        public function down(ConfigStorageInterface $storage): void { $storage->set('__global__', 'schema_level', 1); }
    };

    $runner = new MigrationRunner($storage, [$m2, $m1]); // Bilerek ters sirada kayit
    $ran = $runner->migrate();
    $assertSame(['2026_12_01_init', '2026_12_20_v2'], $ran, 'Migrationlar SemVer sirasiyla calismali');
    $assertSame(2, $storage->get('__global__', 'schema_level'));
    $assertSame([], $runner->migrate(), 'Ikinci cagrida idempotent olmali');

    $rolledBack = $runner->rollbackLast();
    $assertSame('2026_12_20_v2', $rolledBack);
    $assertSame(1, $storage->get('__global__', 'schema_level'));

    // Manifest kontrolu (ornek dosya uzerinden)
    $manifestPath = dirname(__DIR__, 2) . '/updates/manifest.example.json';
    $feedClient = new LocalFileUpdateFeedClient($manifestPath);
    $updater = new Updater($feedClient, $runner);
    $check = $updater->checkForUpdate('0.0.9', 'opencart-4x', 'stable', '8.2.0', '4.0.2.3', '0.1.0');
    $assertTrue($check['update_available'], '0.0.9 -> 0.1.0 guncelleme algilanmali');
    $assertTrue($check['compatible'], 'PHP 8.2 ve OC 4.0.2.3 uyumlu olmali');

    $incompat = $updater->checkForUpdate('0.0.9', 'opencart-4x', 'stable', '7.4.33', '4.0.2.3', '0.1.0');
    $assertSame(false, $incompat['compatible'], 'PHP 7.4 uyumsuz olarak isaretlenmeli');

    // SHA-256 kontrolu
    $assertTrue($updater->verifyContentChecksum('', 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855'));
    $assertSame(false, $updater->verifyContentChecksum('degismis', 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855'));
    $assertTrue(SemVer::isGreaterThan('1.0.0', '0.9.9'));

    // Guvenlik: HTTP ve file:// download_url / changelog_url reddedilmeli
    $badUrls = [
        ['download_url' => 'http://releases.ebsis.example.com/pkg.zip', 'changelog_url' => 'https://releases.ebsis.example.com/CHANGELOG.md'],
        ['download_url' => 'file:///tmp/pkg.zip', 'changelog_url' => 'https://releases.ebsis.example.com/CHANGELOG.md'],
        ['download_url' => 'https://releases.ebsis.example.com/pkg.zip', 'changelog_url' => 'http://releases.ebsis.example.com/CHANGELOG.md'],
        ['download_url' => 'https://releases.ebsis.example.com/pkg.zip', 'changelog_url' => 'file:///etc/passwd'],
    ];

    foreach ($badUrls as $badPair) {
        $badFeed = new class ($badPair) implements UpdateFeedClientInterface {
            /** @param array{download_url: string, changelog_url: string} $urls */
            public function __construct(private readonly array $urls)
            {
            }

            public function fetchManifest(string $channel = 'stable'): array
            {
                return [
                    'package' => 'ebsis/core',
                    'platform' => 'core',
                    'version' => '0.2.0',
                    'min_php' => '8.1.0',
                    'min_platform_version' => '0.0.0',
                    'min_core_version' => '0.1.0',
                    'released_at' => '2026-12-20',
                    'channel' => 'stable',
                    'download_url' => $this->urls['download_url'],
                    'sha256' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
                    'changelog_url' => $this->urls['changelog_url'],
                    'notes' => 'Test',
                    'requires_migration' => false,
                ];
            }
        };

        $badUpdater = new Updater($badFeed);
        $rejected = false;
        try {
            $badUpdater->checkForUpdate('0.1.0', 'core');
        } catch (\RuntimeException) {
            $rejected = true;
        }
        $assertTrue($rejected, 'HTTPS disi manifest URL reddedilmeli: ' . $badPair['download_url'] . ' / ' . $badPair['changelog_url']);
    }
});

// 9. 81 il kod listesi ve PII maskeleme
$runTest('CodeListLoader loads 81 TR provinces and PiiMasker masks sensitive fields', static function () use ($assertSame, $assertTrue): void {
    $loader = new CodeListLoader();
    $provinces = $loader->getProvinceMap();
    $assertSame(81, count($provinces), 'Turkiye 81 il tam yuklenmeli');
    $assertSame('İstanbul', $provinces['34']);
    $assertTrue($loader->isValidProvinceCode('06'));
    $assertSame(false, $loader->isValidProvinceCode('99'));

    $masked = PiiMasker::sanitizeArray([
        'vkn_tckn' => '12345678901',
        'email' => 'musteri@ornek.com',
        'phone' => '05321234567',
        'country_code' => 'DE',
    ]);
    $assertSame('12*******01', $masked['vkn_tckn']);
    $assertSame('mu***@ornek.com', $masked['email']);
    $assertSame('*******4567', $masked['phone']);
    $assertSame('DE', $masked['country_code']);
});

// 10. RFC 4180 cok satirli tirnakli CSV, gecersiz sayisal reddi, baslik formul korumasi ve odeme uyarisi
$runTest('CsvValidator parses RFC4180 multiline quoted fields, rejects invalid numerics, and warns on unknown payment', static function () use ($assertSame, $assertTrue): void {
    $registry = new TemplateRegistry();
    $vendorsTpl = $registry->get('ahs_monthly_vendors');
    $crossTpl = $registry->get('cross_border_annual');
    $validator = new CsvValidator();

    // Cok satirli tirnakli unvan
    $multilineCsv = "DONEM_YIL,DONEM_AY,VKN_TCKN,MERSIS_NO,UNVAN,IL_KODU,KATEGORI_KODU,ISLEM_HACMI_TRY,SIPARIS_ADEDI\n"
        . "2026,11,1234567890,,\"Ornek Ticaret\nVe Lojistik A.S.\",34,GENEL,12500.50,3";
    $multiReport = $validator->validate($multilineCsv, $vendorsTpl);
    $assertTrue($multiReport['valid'], 'RFC4180 cok satirli tirnakli alan gecerli olmali');
    $assertSame(1, $multiReport['row_count'], 'Cok satirli tirnakli kayit tek veri satiri sayilmali');

    // Gecersiz sayisal metin sessizce 0'a cevrilmemeli, reddedilmeli
    $invalidNumCsv = "DONEM_YIL,DONEM_AY,VKN_TCKN,MERSIS_NO,UNVAN,IL_KODU,KATEGORI_KODU,ISLEM_HACMI_TRY,SIPARIS_ADEDI\n"
        . "2026,11,1234567890,,Ornek A.S.,34,GENEL,abc,xyz";
    $invalidNumReport = $validator->validate($invalidNumCsv, $vendorsTpl);
    $assertSame(false, $invalidNumReport['valid'], 'Gecersiz sayisal metinler reddedilmeli');
    $errCodes = array_column($invalidNumReport['errors'], 'code');
    $assertTrue(in_array('INVALID_DECIMAL', $errCodes, true), 'INVALID_DECIMAL donmeli');
    $assertTrue(in_array('INVALID_INTEGER', $errCodes, true), 'INVALID_INTEGER donmeli');

    // Baslik formul enjeksiyonu korumasi
    $safeHeader = CsvSanitizer::encodeHeaderRow(['=YIL', 'ULKE_KODU'], ',', true);
    $assertSame("'=YIL,ULKE_KODU", $safeHeader, 'Baslik satirinda formul tetikleyici notrlenmeli');

    // Yaygin odeme kodlari uyarisiz gecmeli, bilinmeyen kod hata degil uyari vermeli
    $paymentCsv = "YIL,ULKE_KODU,ODEME_YONTEMI,ISLEM_ADEDI,TOPLAM_TUTAR_TRY\n"
        . "2025,DE,CARD,2,1000.00\n"
        . "2025,US,IYZICO,1,500.00\n"
        . "2025,FR,OZEL_KOD_99,1,250.00";
    $payReport = $validator->validate($paymentCsv, $crossTpl);
    $assertTrue($payReport['valid'], 'Bilinmeyen odeme kodu hata degil yalnizca uyari uretmeli');
    $warnCodes = array_column($payReport['warnings'], 'code');
    $assertTrue(in_array('UNKNOWN_PAYMENT_METHOD', $warnCodes, true), 'UNKNOWN_PAYMENT_METHOD uyarisi uretilmeli');
});

// 11. TemplateRegistry sutun sirasi degistiginde baslik adina gore otomatik eslestirme
$runTest('TemplateRegistry maps reordered e-Devlet CSV headers by name and builds Turkish summary', static function () use ($assertSame, $assertTrue): void {
    $storage = new InMemoryConfigStorage();
    $registry = new TemplateRegistry(null, $storage);

    $reorderedSample = "TOPLAM_TUTAR_TRY;ODEME_YONTEMI;ULKE_KODU;ISLEM_ADEDI;YIL\n";
    $report = $registry->importCustomCsvHeaderWithReport('cross_border_annual', $reorderedSample, 'store_reordered');
    $tpl = $report['template'];

    $assertTrue($report['reordered'], 'Yeniden siralanmis baslik algilanmali');
    $assertSame(['net_amount_try', 'payment_method', 'country_code', 'order_count', 'year'], $tpl->getColumnKeys());
    $assertTrue(count($report['warnings']) >= 1, 'Kullanici dostu Turkce uyari uretilmeli');
    $assertTrue($report['summary_tr'] !== '', 'Turkce ozet dolu olmali');
});

// 12. ConfigSnapshot databaseCountry ve ChangeDetector extra alan fark tespiti
$runTest('ChangeDetector tracks databaseCountry and important extra keys with 30-day deadline', static function () use ($assertSame, $assertTrue): void {
    $detector = new ChangeDetector(null, 30);
    $t0 = new \DateTimeImmutable('2026-03-01 10:00:00');
    $t1 = new \DateTimeImmutable('2026-03-10 10:00:00');

    $prev = new ConfigSnapshot(
        storeKey: 'm2:store:1',
        capturedAt: $t0,
        domain: 'magaza.com.tr',
        vknTckn: '1234567890',
        mersis: '0123456789000011',
        kep: 'magaza@hs01.kep.tr',
        role: StoreContext::ROLE_HS,
        extra: ['host_provider' => 'AWS Frankfurt', 'tax_office' => 'Kadikoy'],
        databaseCountry: 'DE',
    );
    $curr = new ConfigSnapshot(
        storeKey: 'm2:store:1',
        capturedAt: $t1,
        domain: 'magaza.com.tr',
        vknTckn: '1234567890',
        mersis: '0123456789000011',
        kep: 'magaza@hs01.kep.tr',
        role: StoreContext::ROLE_HS,
        extra: ['host_provider' => 'Turkcell DC', 'tax_office' => 'Kadikoy'],
        databaseCountry: 'TR',
    );

    $assertSame('TR', $curr->getDatabaseCountry());
    $events = $detector->detectChanges($prev, $curr, $t1);
    $fields = array_map(static fn ($e): string => $e->field, $events);
    sort($fields);
    $assertSame(['database_country', 'extra.host_provider'], $fields);
    $assertSame('2026-04-09', $events[0]->dueAt->format('Y-m-d'));
    $assertTrue(array_key_exists('database_country', $curr->toArray()));
});

// 13. 249 ISO 3166-1 ulke kodu kontrolu
$runTest('CodeListLoader loads all 249 ISO 3166-1 countries with TR and EN names', static function () use ($assertSame, $assertTrue): void {
    $loader = new CodeListLoader();
    $countries = $loader->getCountryMap();
    $assertSame(249, count($countries), 'Tam 249 ISO 3166-1 ulkesi yuklenmeli');
    $assertTrue(isset($countries['TR']['name_tr'], $countries['TR']['name_en']));
    $assertSame('Türkiye', $countries['TR']['name_tr']);
    $assertSame('Germany', $countries['DE']['name_en']);
    $assertTrue($loader->isKnownCountryCode('ZW'));
});

// 14. Tekil manifest kanal kontrolu ve basarisiz migration hata raporlamasi
$runTest('Updater enforces channel on single-package manifest and MigrationRunner reports failure cleanly', static function () use ($assertSame, $assertTrue): void {
    $betaFeed = new class () implements UpdateFeedClientInterface {
        public function fetchManifest(string $channel = 'stable'): array
        {
            return [
                'package' => 'ebsis/core',
                'platform' => 'core',
                'version' => '0.2.0-beta.1',
                'min_php' => '8.1.0',
                'min_platform_version' => '0.0.0',
                'min_core_version' => '0.1.0',
                'released_at' => '2026-12-20',
                'channel' => 'beta',
                'download_url' => 'https://github.com/ugurulusans/Ebsis/releases/download/v0.2.0-beta.1/ebsis-core-v0.2.0-beta.1.zip',
                'sha256' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
                'changelog_url' => 'https://github.com/ugurulusans/Ebsis/blob/main/CHANGELOG.md',
                'notes' => 'Beta release',
                'requires_migration' => false,
            ];
        }
    };

    $updater = new Updater($betaFeed);
    $channelRejected = false;
    try {
        $updater->checkForUpdate('0.1.0', 'core', 'stable');
    } catch (\RuntimeException) {
        $channelRejected = true;
    }
    $assertTrue($channelRejected, 'Tekil manifestte stable istenirken beta kanali reddedilmeli');

    $betaCheck = $updater->checkForUpdate('0.1.0', 'core', 'beta');
    $assertTrue($betaCheck['update_available'], 'beta kanali istendiginde tekil beta manifesti kabul edilmeli');

    // Basarisiz migration uygulandi olarak isaretlenmemeli
    $storage = new InMemoryConfigStorage();
    $failingMigration = new class () implements MigrationInterface {
        public function getId(): string { return '2026_12_99_fail'; }
        public function getVersion(): string { return '0.2.0'; }
        public function getDescription(): string { return 'Bilerek basarisiz olan migration'; }
        public function up(ConfigStorageInterface $storage): void { throw new \RuntimeException('DB baglanti hatasi'); }
        public function down(ConfigStorageInterface $storage): void {}
    };

    $runner = new MigrationRunner($storage, [$failingMigration]);
    $caughtMessage = '';
    try {
        $runner->migrate();
    } catch (\RuntimeException $e) {
        $caughtMessage = $e->getMessage();
    }
    $assertTrue(str_contains($caughtMessage, '2026_12_99_fail'), 'Hata mesaji basarisiz migration ID icermeli');
    $assertSame([], $runner->getAppliedMigrations(), 'Basarisiz migration uygulandi olarak kaydedilmemeli');
});

echo "\n--- OZET ---\n";
echo "Basarili: {$passed}, Basarisiz: {$failed}\n";
exit($failed > 0 ? 1 : 0);
