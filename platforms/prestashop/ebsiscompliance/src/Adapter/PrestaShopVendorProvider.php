<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Adapter;

if (!interface_exists(\Ebsis\Core\Contracts\VendorProviderInterface::class, false)) {
    return;
}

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
    /** @var list<array<string, string>> */
    private array $warnings = [];

    public function getVendors(string $storeKey, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $this->warnings = [];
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
            $found = $this->detectMarketplaceModules($storeKey);
            if ($found !== []) {
                $this->warnings[] = [
                    'store_key' => $storeKey,
                    'vendor' => implode(', ', $found),
                    'field' => 'vendors',
                    'message' => 'Marketplace module is installed but no vendor totals were provided.',
                ];
            }
        }

        $records = [];
        foreach ($rows as $index => $row) {
            if ($row instanceof VendorSummaryRecord) {
                $records[] = $row;
                continue;
            }
            if (!is_array($row)) {
                $this->warnings[] = [
                    'store_key' => $storeKey,
                    'vendor' => 'row#' . (string) $index,
                    'field' => 'row',
                    'message' => 'Vendor row is not an array or VendorSummaryRecord.',
                ];
                continue;
            }

            $vendorLabel = (string) ($row['tradeName'] ?? $row['trade_name'] ?? $row['vendorName'] ?? $row['vknTckn'] ?? $row['vkn_tckn'] ?? ('row#' . (string) $index));
            $amountRaw = $this->firstPresent($row, ['grossVolumeTry', 'gross_volume_try', 'amount']);
            $countRaw = $this->firstPresent($row, ['orderCount', 'order_count']);
            $vkn = trim((string) ($row['vknTckn'] ?? $row['vkn_tckn'] ?? ''));

            $invalid = false;
            if ($vkn === '') {
                $this->warnings[] = [
                    'store_key' => $storeKey,
                    'vendor' => $vendorLabel,
                    'field' => 'vkn_tckn',
                    'message' => 'Vendor VKN/TCKN is missing.',
                ];
                $invalid = true;
            }
            if ($amountRaw === null || $amountRaw === '' || !is_numeric($amountRaw)) {
                $this->warnings[] = [
                    'store_key' => $storeKey,
                    'vendor' => $vendorLabel,
                    'field' => 'gross_volume_try',
                    'message' => 'Vendor amount is missing or not numeric; the row was not treated as zero.',
                ];
                $invalid = true;
            }
            if ($countRaw === null || $countRaw === '' || !is_numeric($countRaw)) {
                $this->warnings[] = [
                    'store_key' => $storeKey,
                    'vendor' => $vendorLabel,
                    'field' => 'order_count',
                    'message' => 'Vendor order count is missing or not numeric; the row was not treated as zero.',
                ];
                $invalid = true;
            }
            if ($invalid) {
                continue;
            }

            $records[] = new VendorSummaryRecord(
                storeKey: $storeKey,
                periodYear: (int) ($row['periodYear'] ?? $row['period_year'] ?? (int) $from->format('Y')),
                periodMonth: (int) ($row['periodMonth'] ?? $row['period_month'] ?? (int) $from->format('n')),
                vknTckn: $vkn,
                tradeName: (string) ($row['tradeName'] ?? $row['trade_name'] ?? $row['vendorName'] ?? ''),
                provinceCode: (string) ($row['provinceCode'] ?? $row['province_code'] ?? $row['il_kodu'] ?? ''),
                grossVolumeTry: (float) $amountRaw,
                orderCount: (int) $countRaw,
                mersisNo: (string) ($row['mersisNo'] ?? $row['mersis_no'] ?? ''),
                categoryCode: (string) ($row['categoryCode'] ?? $row['category_code'] ?? ''),
            );
        }

        return $records;
    }

    /**
     * @return list<array<string, string>>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $keys
     */
    private function firstPresent(array $row, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row)) {
                return $row[$key];
            }
        }

        return null;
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
