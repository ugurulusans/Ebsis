<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Adapter;

use ArrayObject;
use DateTimeImmutable;
use Ebsis\Core\Contracts\VendorProviderInterface;
use Ebsis\Core\Models\VendorSummaryRecord;
use Ebsis\PrestaShop\Support\ShopKey;
use Hook;
use Module;

/**
 * Marketplace connector stub. Third-party PrestaShop marketplace modules can
 * fill vendor rows through the actionEbsisCollectVendors hook.
 */
final class PrestaShopVendorProvider implements VendorProviderInterface
{
    public function getVendors(string $storeKey, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $shopId = ShopKey::toShopId($storeKey);
        $vendors = new ArrayObject();
        $payload = [
            'storeKey' => $storeKey,
            'id_shop' => $shopId,
            'from' => $from,
            'to' => $to,
            'vendors' => $vendors,
        ];

        Hook::exec('actionEbsisCollectVendors', $payload);

        $rows = [];
        if ($payload['vendors'] instanceof ArrayObject) {
            $rows = $payload['vendors']->getArrayCopy();
        } elseif (is_array($payload['vendors'])) {
            $rows = $payload['vendors'];
        } elseif ($vendors->count() > 0) {
            $rows = $vendors->getArrayCopy();
        }

        if ($rows === []) {
            $this->detectMarketplaceModules($storeKey);
        }

        $records = [];
        foreach ($rows as $row) {
            if ($row instanceof VendorSummaryRecord) {
                $records[] = $row;
                continue;
            }
            if (!is_array($row)) {
                continue;
            }
            $records[] = new VendorSummaryRecord(
                storeKey: $storeKey,
                periodYear: (int) ($row['periodYear'] ?? $row['period_year'] ?? (int) $from->format('Y')),
                periodMonth: (int) ($row['periodMonth'] ?? $row['period_month'] ?? (int) $from->format('n')),
                vknTckn: (string) ($row['vknTckn'] ?? $row['vkn_tckn'] ?? ''),
                tradeName: (string) ($row['tradeName'] ?? $row['trade_name'] ?? $row['vendorName'] ?? ''),
                provinceCode: (string) ($row['provinceCode'] ?? $row['province_code'] ?? $row['il_kodu'] ?? ''),
                grossVolumeTry: (float) ($row['grossVolumeTry'] ?? $row['gross_volume_try'] ?? $row['amount'] ?? 0),
                orderCount: (int) ($row['orderCount'] ?? $row['order_count'] ?? 0),
                mersisNo: (string) ($row['mersisNo'] ?? $row['mersis_no'] ?? ''),
                categoryCode: (string) ($row['categoryCode'] ?? $row['category_code'] ?? ''),
            );
        }

        return $records;
    }

    /**
     * Stub discovery: known marketplace modules are detected, but vendor totals
     * stay empty until a connector fills actionEbsisCollectVendors.
     *
     * @return list<string>
     */
    private function detectMarketplaceModules(string $storeKey): array
    {
        $known = [
            'marketplace',
            'kbmarketplace',
            'ets_marketplace',
            'jmarketplace',
            'advancedmarketplace',
        ];

        $found = [];
        foreach ($known as $name) {
            if (Module::isInstalled($name) && Module::isEnabled($name)) {
                $found[] = $name;
            }
        }

        return $found;
    }
}
