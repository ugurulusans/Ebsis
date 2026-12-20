<?php

declare(strict_types=1);

namespace Ebsis\OpenCart3\Adapters;

use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Contracts\VendorProviderInterface;
use Ebsis\Core\Models\VendorSummaryRecord;

/**
 * OpenCart 3.x vendor provider for AHS (Araci Hizmet Saglayici / Marketplace) role.
 *
 * Standard OpenCart installations are single-merchant (HS) and return an empty list unless
 * marketplace vendor tables or manual AHS vendor summary records are configured.
 */
final class OpenCart3VendorProvider implements VendorProviderInterface
{
    private object $db;
    private string $prefix;
    private ?ConfigStorageInterface $configStorage;

    public function __construct(
        object $db,
        string $prefix = DB_PREFIX,
        ?ConfigStorageInterface $configStorage = null
    ) {
        $this->db = $db;
        $this->prefix = $prefix;
        $this->configStorage = $configStorage;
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
                provinceCode: (string) ($row['province_code'] ?? '34'),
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
        $storeId = (int) $storeKey;

        // 1. Check for common OpenCart 3 multi-vendor table (e.g. Purpletree Multivendor)
        if ($this->tableExists($this->prefix . 'purpletree_vendor_stores') && $this->tableExists($this->prefix . 'purpletree_vendor_orders')) {
            return $this->queryPurpletreeVendors($storeId, $from, $to);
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
            $summaries[] = [
                'vendorId' => (string) ($vendor['vendor_id'] ?? ('manual_' . ($index + 1))),
                'vendor_id' => (string) ($vendor['vendor_id'] ?? ('manual_' . ($index + 1))),
                'storeKey' => (string) $storeId,
                'store_key' => (string) $storeId,
                'name' => (string) ($vendor['name'] ?? ''),
                'taxId' => (string) ($vendor['tax_id'] ?? $vendor['vkn'] ?? ''),
                'tax_id' => (string) ($vendor['tax_id'] ?? $vendor['vkn'] ?? ''),
                'vkn' => (string) ($vendor['tax_id'] ?? $vendor['vkn'] ?? ''),
                'mersis' => (string) ($vendor['mersis'] ?? ''),
                'orderCount' => (int) ($vendor['order_count'] ?? 0),
                'order_count' => (int) ($vendor['order_count'] ?? 0),
                'grossAmountTry' => round((float) ($vendor['gross_amount_try'] ?? 0.0), 2),
                'gross_amount_try' => round((float) ($vendor['gross_amount_try'] ?? 0.0), 2),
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
    private function queryPurpletreeVendors(int $storeId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $query = $this->db->query(
            "SELECT
                vs.`seller_id` AS `vendor_id`,
                vs.`store_name` AS `name`,
                COALESCE(vs.`store_tin`, '') AS `tax_id`,
                COUNT(DISTINCT vo.`order_id`) AS `order_count`,
                COALESCE(SUM(vo.`total_price`), 0) AS `gross_amount_try`
             FROM `{$this->prefix}purpletree_vendor_stores` vs
             INNER JOIN `{$this->prefix}purpletree_vendor_orders` vo ON vo.`seller_id` = vs.`seller_id`
             INNER JOIN `{$this->prefix}order` o ON o.`order_id` = vo.`order_id`
             WHERE o.`store_id` = " . (int) $storeId . "
               AND o.`order_status_id` > 0
               AND o.`date_added` >= '" . $this->db->escape($from->format('Y-m-d H:i:s')) . "'
               AND o.`date_added` <= '" . $this->db->escape($to->format('Y-m-d H:i:s')) . "'
             GROUP BY vs.`seller_id`, vs.`store_name`, vs.`store_tin`
             ORDER BY vs.`seller_id` ASC"
        );

        $rows = [];
        foreach ($query->rows as $row) {
            $rows[] = [
                'vendorId' => (string) $row['vendor_id'],
                'vendor_id' => (string) $row['vendor_id'],
                'storeKey' => (string) $storeId,
                'store_key' => (string) $storeId,
                'name' => (string) $row['name'],
                'taxId' => (string) $row['tax_id'],
                'tax_id' => (string) $row['tax_id'],
                'vkn' => (string) $row['tax_id'],
                'orderCount' => (int) $row['order_count'],
                'order_count' => (int) $row['order_count'],
                'grossAmountTry' => round((float) $row['gross_amount_try'], 2),
                'gross_amount_try' => round((float) $row['gross_amount_try'], 2),
                'commissionAmountTry' => 0.0,
                'commission_amount_try' => 0.0,
                'periodStart' => $from,
                'periodEnd' => $to,
            ];
        }

        return $rows;
    }

    private function tableExists(string $tableName): bool
    {
        $query = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape($tableName) . "'");
        return !empty($query->rows);
    }
}
