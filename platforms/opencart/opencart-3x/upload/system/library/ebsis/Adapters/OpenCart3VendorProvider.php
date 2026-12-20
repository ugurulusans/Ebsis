<?php

declare(strict_types=1);

namespace Ebsis\OpenCart3\Adapters;

use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Contracts\ExchangeRateProviderInterface;
use Ebsis\Core\Contracts\VendorProviderInterface;
use Ebsis\Core\Models\VendorSummaryRecord;

/**
 * OpenCart 3.x vendor provider for AHS (Araci Hizmet Saglayici / Marketplace) role.
 *
 * - Never fabricates a fake '34' province code; resolves real `oc_zone` -> TR 01-81 plate code or leaves empty with warning
 * - Filters by completed order statuses (never blind `order_status_id > 0` when complete statuses are configured)
 * - Converts vendor order amounts to TRY via `ExchangeRateProvider` per order date & currency
 * - Looks up seller/product category when available or leaves empty with warning
 */
final class OpenCart3VendorProvider implements VendorProviderInterface
{
    /** @var array<string, string> Normalized Turkish province name => 2-digit plate code */
    private const TR_PROVINCE_MAP = [
        'adana' => '01', 'adiyaman' => '02', 'afyon' => '03', 'afyonkarahisar' => '03', 'agri' => '04',
        'amasya' => '05', 'ankara' => '06', 'antalya' => '07', 'artvin' => '08', 'aydin' => '09',
        'balikesir' => '10', 'bilecik' => '11', 'bingol' => '12', 'bitlis' => '13', 'bolu' => '14',
        'burdur' => '15', 'bursa' => '16', 'canakkale' => '17', 'cankiri' => '18', 'corum' => '19',
        'denizli' => '20', 'diyarbakir' => '21', 'edirne' => '22', 'elazig' => '23', 'erzincan' => '24',
        'erzurum' => '25', 'eskisehir' => '26', 'gaziantep' => '27', 'giresun' => '28', 'gumushane' => '29',
        'hakkari' => '30', 'hatay' => '31', 'isparta' => '32', 'mersin' => '33', 'icel' => '33',
        'istanbul' => '34', 'izmir' => '35', 'kars' => '36', 'kastamonu' => '37', 'kayseri' => '38',
        'kirklareli' => '39', 'kirsehir' => '40', 'kocaeli' => '41', 'konya' => '42', 'kutahya' => '43',
        'malatya' => '44', 'manisa' => '45', 'kahramanmaras' => '46', 'mardin' => '47', 'mugla' => '48',
        'mus' => '49', 'nevsehir' => '50', 'nigde' => '51', 'ordu' => '52', 'rize' => '53',
        'sakarya' => '54', 'samsun' => '55', 'siirt' => '56', 'sinop' => '57', 'sivas' => '58',
        'tekirdag' => '59', 'tokat' => '60', 'trabzon' => '61', 'tunceli' => '62', 'sanliurfa' => '63',
        'usak' => '64', 'van' => '65', 'yozgat' => '66', 'zonguldak' => '67', 'aksaray' => '68',
        'bayburt' => '69', 'karaman' => '70', 'kirikkale' => '71', 'batman' => '72', 'sirnak' => '73',
        'bartin' => '74', 'ardahan' => '75', 'igdir' => '76', 'yalova' => '77', 'karabuk' => '78',
        'kilis' => '79', 'osmaniye' => '80', 'duzce' => '81',
    ];

    private object $db;
    private string $prefix;
    private ?ConfigStorageInterface $configStorage;
    private ?ExchangeRateProviderInterface $exchangeRateProvider;
    private ?object $config;

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(
        object $db,
        string $prefix = DB_PREFIX,
        ?ConfigStorageInterface $configStorage = null,
        ?ExchangeRateProviderInterface $exchangeRateProvider = null,
        ?object $config = null
    ) {
        $this->db = $db;
        $this->prefix = $prefix;
        $this->configStorage = $configStorage;
        $this->exchangeRateProvider = $exchangeRateProvider;
        $this->config = $config;
    }

    /**
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return array_values(array_unique($this->warnings));
    }

    /**
     * @return list<VendorSummaryRecord>
     */
    public function getVendors(string $storeKey, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->fetchRawVendorSummaries($storeKey, $from, $to);
        $records = [];

        foreach ($rows as $row) {
            $records[] = new VendorSummaryRecord(
                storeKey: (string) $row['store_key'],
                periodYear: (int) $from->format('Y'),
                periodMonth: (int) $from->format('m'),
                vknTckn: (string) ($row['vkn_tckn'] ?? $row['tax_id'] ?? ''),
                tradeName: (string) ($row['trade_name'] ?? $row['name'] ?? ''),
                provinceCode: (string) ($row['province_code'] ?? ''),
                grossVolumeTry: (float) ($row['gross_volume_try'] ?? $row['gross_amount_try'] ?? 0.0),
                orderCount: (int) ($row['order_count'] ?? 0),
                mersisNo: (string) ($row['mersis_no'] ?? $row['mersis'] ?? ''),
                categoryCode: (string) ($row['category_code'] ?? ''),
            );
        }

        return $records;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchRawVendorSummaries(string $storeKey, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $this->warnings = [];
        $storeId = (int) $storeKey;

        // 1. Check for common OpenCart 3 multi-vendor tables (e.g. Purpletree Multivendor)
        if ($this->tableExists($this->prefix . 'purpletree_vendor_stores') && $this->tableExists($this->prefix . 'purpletree_vendor_orders')) {
            return $this->queryPurpletreeVendors($storeKey, $storeId, $from, $to);
        }

        // 2. Fallback to manual AHS vendor entries stored per store in module config (if any)
        $manualVendors = $this->configStorage?->get($storeKey, 'ahs_vendors', []);
        if (!is_array($manualVendors) || $manualVendors === []) {
            return [];
        }

        $summaries = [];
        foreach ($manualVendors as $index => $vendor) {
            if (!is_array($vendor)) {
                continue;
            }
            $vendorId = (string) ($vendor['vendor_id'] ?? ('manual_' . ($index + 1)));
            $name = trim((string) ($vendor['name'] ?? $vendor['trade_name'] ?? ''));

            $provinceCode = $this->resolveProvinceCode(
                isset($vendor['zone_id']) ? (int) $vendor['zone_id'] : 0,
                (string) ($vendor['province_code'] ?? $vendor['province'] ?? $vendor['city'] ?? '')
            );
            if ($provinceCode === '') {
                $this->warnings[] = sprintf(
                    'AHS satıcısı "%s" (#%s) için il plaka kodu (01-81) belirlenemedi; boş bırakıldı (sahte il kodu üretilmedi).',
                    $name !== '' ? $name : $vendorId,
                    $vendorId
                );
            }

            $categoryCode = trim((string) ($vendor['category_code'] ?? ''));
            if ($categoryCode === '') {
                $this->warnings[] = sprintf(
                    'AHS satıcısı "%s" (#%s) için kategori kodu tanımlı değil; boş bırakıldı.',
                    $name !== '' ? $name : $vendorId,
                    $vendorId
                );
            }

            $currency = strtoupper(trim((string) ($vendor['currency_code'] ?? 'TRY')));
            $rawGross = (float) ($vendor['gross_amount_try'] ?? $vendor['gross_volume_try'] ?? 0.0);
            $grossTry = $this->convertToTry($rawGross, $currency, $to, $vendorId);

            $summaries[] = [
                'vendorId' => $vendorId,
                'vendor_id' => $vendorId,
                'storeKey' => (string) $storeId,
                'store_key' => (string) $storeId,
                'name' => $name,
                'trade_name' => $name,
                'taxId' => (string) ($vendor['tax_id'] ?? $vendor['vkn'] ?? $vendor['vkn_tckn'] ?? ''),
                'tax_id' => (string) ($vendor['tax_id'] ?? $vendor['vkn'] ?? $vendor['vkn_tckn'] ?? ''),
                'vkn_tckn' => (string) ($vendor['tax_id'] ?? $vendor['vkn'] ?? $vendor['vkn_tckn'] ?? ''),
                'mersis_no' => (string) ($vendor['mersis'] ?? $vendor['mersis_no'] ?? ''),
                'province_code' => $provinceCode,
                'category_code' => $categoryCode,
                'orderCount' => (int) ($vendor['order_count'] ?? 0),
                'order_count' => (int) ($vendor['order_count'] ?? 0),
                'grossAmountTry' => $grossTry,
                'gross_amount_try' => $grossTry,
                'gross_volume_try' => $grossTry,
                'commissionAmountTry' => round((float) ($vendor['commission_amount_try'] ?? 0.0), 2),
                'commission_amount_try' => round((float) ($vendor['commission_amount_try'] ?? 0.0), 2),
                'periodStart' => $from,
                'periodEnd' => $to,
            ];
        }

        return $summaries;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queryPurpletreeVendors(
        string $storeKey,
        int $storeId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to
    ): array {
        $storeCols = $this->getTableColumns($this->prefix . 'purpletree_vendor_stores');
        $stateSelect = in_array('store_state', $storeCols, true) ? 'vs.`store_state`' : "''";
        $citySelect = in_array('store_city', $storeCols, true) ? 'vs.`store_city`' : "''";
        $tinSelect = in_array('store_tin', $storeCols, true) ? 'COALESCE(vs.`store_tin`, \'\')' : "''";

        $completedStatusIds = $this->resolveCompletedOrderStatusIds($storeKey);
        if ($completedStatusIds !== []) {
            $statusClause = ' AND o.`order_status_id` IN (' . implode(',', array_map('intval', $completedStatusIds)) . ')';
        } else {
            $statusClause = ' AND o.`order_status_id` > 0';
            $this->warnings[] = 'Tamamlanmış sipariş durumları (config_complete_status) bulunamadığı için AHS sorgusunda order_status_id > 0 kullanıldı; sipariş durum ayarlarını kontrol edin.';
        }

        $query = $this->db->query(
            "SELECT
                vs.`seller_id` AS `vendor_id`,
                vs.`store_name` AS `name`,
                {$tinSelect} AS `tax_id`,
                {$stateSelect} AS `store_state`,
                {$citySelect} AS `store_city`,
                vo.`order_id`,
                vo.`total_price`,
                o.`currency_code`,
                o.`date_added`
             FROM `{$this->prefix}purpletree_vendor_stores` vs
             INNER JOIN `{$this->prefix}purpletree_vendor_orders` vo ON vo.`seller_id` = vs.`seller_id`
             INNER JOIN `{$this->prefix}order` o ON o.`order_id` = vo.`order_id`
             WHERE o.`store_id` = " . (int) $storeId . "
               {$statusClause}
               AND o.`date_added` >= '" . $this->db->escape($from->format('Y-m-d H:i:s')) . "'
               AND o.`date_added` <= '" . $this->db->escape($to->format('Y-m-d H:i:s')) . "'
             ORDER BY vs.`seller_id` ASC, vo.`order_id` ASC"
        );

        $baseCurrency = $this->resolveStoreBaseCurrency($storeId);
        $grouped = [];

        foreach ($query->rows as $row) {
            $vendorId = (string) $row['vendor_id'];
            $orderId = (int) $row['order_id'];
            $orderDate = new \DateTimeImmutable((string) $row['date_added']);
            // Purpletree stores `vo.total_price` in the store base currency.
            $amountTry = $this->convertToTry((float) $row['total_price'], $baseCurrency, $orderDate, $vendorId);

            if (!isset($grouped[$vendorId])) {
                $grouped[$vendorId] = [
                    'vendor_id' => $vendorId,
                    'name' => (string) $row['name'],
                    'tax_id' => (string) $row['tax_id'],
                    'store_state' => (string) ($row['store_state'] ?? ''),
                    'store_city' => (string) ($row['store_city'] ?? ''),
                    'order_ids' => [],
                    'gross_volume_try' => 0.0,
                ];
            }

            $grouped[$vendorId]['order_ids'][$orderId] = true;
            $grouped[$vendorId]['gross_volume_try'] = round($grouped[$vendorId]['gross_volume_try'] + $amountTry, 2);
        }

        $rows = [];
        foreach ($grouped as $vendorId => $entry) {
            $orderIds = array_keys($entry['order_ids']);
            $stateVal = trim($entry['store_state']);
            $zoneId = ctype_digit($stateVal) ? (int) $stateVal : 0;
            $provinceCode = $this->resolveProvinceCode($zoneId, $stateVal !== '' ? $stateVal : $entry['store_city']);
            if ($provinceCode === '') {
                $this->warnings[] = sprintf(
                    'AHS satıcısı "%s" (#%s) için oc_zone üzerinden il plaka kodu eşleştirilemedi; boş bırakıldı (sahte "34" atanmadı).',
                    $entry['name'],
                    $vendorId
                );
            }

            $categoryCode = $this->resolveDominantCategoryCode($orderIds);
            if ($categoryCode === '') {
                $this->warnings[] = sprintf(
                    'AHS satıcısı "%s" (#%s) için ürün/satıcı kategori kodu bulunamadı; boş bırakıldı.',
                    $entry['name'],
                    $vendorId
                );
            }

            $rows[] = [
                'vendorId' => $vendorId,
                'vendor_id' => $vendorId,
                'storeKey' => (string) $storeId,
                'store_key' => (string) $storeId,
                'name' => $entry['name'],
                'trade_name' => $entry['name'],
                'taxId' => $entry['tax_id'],
                'tax_id' => $entry['tax_id'],
                'vkn_tckn' => $entry['tax_id'],
                'mersis_no' => '',
                'province_code' => $provinceCode,
                'category_code' => $categoryCode,
                'orderCount' => count($orderIds),
                'order_count' => count($orderIds),
                'grossAmountTry' => $entry['gross_volume_try'],
                'gross_amount_try' => $entry['gross_volume_try'],
                'gross_volume_try' => $entry['gross_volume_try'],
                'commissionAmountTry' => 0.0,
                'commission_amount_try' => 0.0,
                'periodStart' => $from,
                'periodEnd' => $to,
            ];
        }

        return $rows;
    }

    /**
     * Resolves a Turkish 2-digit province plate code (`01`-`81`) from `oc_zone` or province name/code.
     * Never invents `'34'`; returns `''` if unknown.
     */
    private function resolveProvinceCode(int $zoneId, string $rawProvince): string
    {
        $trimmed = trim($rawProvince);
        if (preg_match('/^(0[1-9]|[1-7][0-9]|8[01])$/', $trimmed) === 1) {
            return $trimmed;
        }
        if (preg_match('/^[1-9]$/', $trimmed) === 1) {
            return '0' . $trimmed;
        }

        if ($zoneId > 0) {
            $zoneQuery = $this->db->query(
                "SELECT `name`, `code` FROM `{$this->prefix}zone` WHERE `zone_id` = " . (int) $zoneId . " LIMIT 1"
            );
            if (!empty($zoneQuery->row)) {
                $fromCode = $this->matchProvinceString((string) ($zoneQuery->row['code'] ?? ''));
                if ($fromCode !== '') {
                    return $fromCode;
                }
                $fromName = $this->matchProvinceString((string) ($zoneQuery->row['name'] ?? ''));
                if ($fromName !== '') {
                    return $fromName;
                }
            }
        }

        if ($trimmed !== '') {
            $direct = $this->matchProvinceString($trimmed);
            if ($direct !== '') {
                return $direct;
            }

            // Try matching against `oc_zone` name/code if a zone string was stored directly
            $zoneByName = $this->db->query(
                "SELECT `name`, `code` FROM `{$this->prefix}zone`
                 WHERE LOWER(`name`) = '" . $this->db->escape(mb_strtolower($trimmed, 'UTF-8')) . "'
                    OR LOWER(`code`) = '" . $this->db->escape(mb_strtolower($trimmed, 'UTF-8')) . "'
                 LIMIT 1"
            );
            if (!empty($zoneByName->row)) {
                $fromCode = $this->matchProvinceString((string) ($zoneByName->row['code'] ?? ''));
                if ($fromCode !== '') {
                    return $fromCode;
                }
                return $this->matchProvinceString((string) ($zoneByName->row['name'] ?? ''));
            }
        }

        return '';
    }

    private function matchProvinceString(string $value): string
    {
        $clean = trim($value);
        if ($clean === '') {
            return '';
        }
        if (preg_match('/^(?:TR-)?(0[1-9]|[1-7][0-9]|8[01])$/i', $clean, $m) === 1) {
            return $m[1];
        }

        $normalized = $this->normalizeTurkish($clean);
        return self::TR_PROVINCE_MAP[$normalized] ?? '';
    }

    private function normalizeTurkish(string $text): string
    {
        $map = [
            'İ' => 'i', 'I' => 'i', 'ı' => 'i',
            'Ş' => 's', 'ş' => 's',
            'Ğ' => 'g', 'ğ' => 'g',
            'Ü' => 'u', 'ü' => 'u',
            'Ö' => 'o', 'ö' => 'o',
            'Ç' => 'c', 'ç' => 'c',
        ];
        $replaced = strtr($text, $map);
        $lower = strtolower($replaced);
        return (string) preg_replace('/[^a-z]/', '', $lower);
    }

    /**
     * Looks up the dominant category name/code across a seller's completed orders.
     *
     * @param list<int> $orderIds
     */
    private function resolveDominantCategoryCode(array $orderIds): string
    {
        if ($orderIds === []) {
            return '';
        }

        $idList = implode(',', array_map('intval', $orderIds));
        $languageId = max(1, (int) ($this->config !== null ? ($this->config->get('config_language_id') ?: 1) : 1));

        try {
            $query = $this->db->query(
                "SELECT cd.`name`, p2c.`category_id`, COUNT(*) AS `cnt`
                 FROM `{$this->prefix}order_product` op
                 INNER JOIN `{$this->prefix}product_to_category` p2c ON p2c.`product_id` = op.`product_id`
                 LEFT JOIN `{$this->prefix}category_description` cd
                     ON cd.`category_id` = p2c.`category_id` AND cd.`language_id` = " . (int) $languageId . "
                 WHERE op.`order_id` IN ({$idList})
                 GROUP BY p2c.`category_id`, cd.`name`
                 ORDER BY `cnt` DESC
                 LIMIT 1"
            );
            if (!empty($query->row)) {
                $name = trim((string) ($query->row['name'] ?? ''));
                return $name !== '' ? $name : (string) $query->row['category_id'];
            }
        } catch (\Throwable) {
            return '';
        }

        return '';
    }

    /**
     * @return list<int>
     */
    private function resolveCompletedOrderStatusIds(string $storeKey): array
    {
        $configured = $this->configStorage?->get($storeKey, 'included_order_statuses', []);
        if (is_array($configured) && $configured !== []) {
            return array_values(array_unique(array_filter(array_map('intval', $configured), static fn (int $id): bool => $id > 0)));
        }

        $complete = $this->config !== null ? $this->config->get('config_complete_status') : [];
        return is_array($complete)
            ? array_values(array_unique(array_filter(array_map('intval', $complete), static fn (int $id): bool => $id > 0)))
            : [];
    }

    private function resolveStoreBaseCurrency(int $storeId): string
    {
        $query = $this->db->query(
            "SELECT `value` FROM `{$this->prefix}setting`
             WHERE `store_id` = " . (int) $storeId . " AND `code` = 'config' AND `key` = 'config_currency'
             LIMIT 1"
        );
        if (!empty($query->row['value'])) {
            return strtoupper(trim((string) $query->row['value']));
        }
        if ($this->config !== null && $this->config->get('config_currency')) {
            return strtoupper((string) $this->config->get('config_currency'));
        }
        return 'TRY';
    }

    private function convertToTry(float $amount, string $currencyCode, \DateTimeImmutable $date, string $vendorId): float
    {
        if ($currencyCode === '' || $currencyCode === 'TRY' || $currencyCode === 'TL') {
            return round($amount, 2);
        }

        if ($this->exchangeRateProvider !== null) {
            try {
                return round($this->exchangeRateProvider->convertToTry($amount, $currencyCode, $date), 2);
            } catch (\Throwable $e) {
                $this->warnings[] = sprintf(
                    'AHS satıcısı #%s için %s -> TRY kur çevirisi başarısız: %s',
                    $vendorId,
                    $currencyCode,
                    $e->getMessage()
                );
                return round($amount, 2);
            }
        }

        $this->warnings[] = sprintf(
            'AHS satıcısı #%s için %s tutarı TRY çevirisi yapılamadı (ExchangeRateProvider tanımlı değil).',
            $vendorId,
            $currencyCode
        );

        return round($amount, 2);
    }

    /**
     * @return list<string>
     */
    private function getTableColumns(string $tableName): array
    {
        $query = $this->db->query("SHOW COLUMNS FROM `{$tableName}`");
        $cols = [];
        foreach ($query->rows as $row) {
            if (isset($row['Field'])) {
                $cols[] = (string) $row['Field'];
            }
        }
        return $cols;
    }

    private function tableExists(string $tableName): bool
    {
        $query = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape($tableName) . "'");
        return !empty($query->rows);
    }
}
