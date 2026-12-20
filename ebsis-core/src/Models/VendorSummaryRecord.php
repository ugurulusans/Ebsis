<?php

declare(strict_types=1);

namespace Ebsis\Core\Models;

use Ebsis\Core\Support\MoneyHelper;

/**
 * Araci Hizmet Saglayici (AHS / pazaryeri) aylik satici ozet kaydi.
 */
final class VendorSummaryRecord
{
    public function __construct(
        public readonly string $storeKey,
        public readonly int $periodYear,
        public readonly int $periodMonth,
        public readonly string $vknTckn,
        public readonly string $tradeName,
        public readonly string $provinceCode,
        public readonly float $grossVolumeTry,
        public readonly int $orderCount,
        public readonly string $mersisNo = '',
        public readonly string $categoryCode = '',
    ) {
    }

    /**
     * @return array<string, string|int>
     */
    public function toTemplateRow(): array
    {
        return [
            'period_year' => $this->periodYear,
            'period_month' => $this->periodMonth,
            'vkn_tckn' => $this->vknTckn,
            'mersis_no' => $this->mersisNo,
            'trade_name' => $this->tradeName,
            'province_code' => str_pad($this->provinceCode, 2, '0', STR_PAD_LEFT),
            'category_code' => $this->categoryCode,
            'gross_volume_try' => MoneyHelper::formatDecimal($this->grossVolumeTry),
            'order_count' => $this->orderCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'store_key' => $this->storeKey,
            'period_year' => $this->periodYear,
            'period_month' => $this->periodMonth,
            'vkn_tckn' => $this->vknTckn,
            'mersis_no' => $this->mersisNo,
            'trade_name' => $this->tradeName,
            'province_code' => str_pad($this->provinceCode, 2, '0', STR_PAD_LEFT),
            'category_code' => $this->categoryCode,
            'gross_volume_try' => MoneyHelper::roundCurrency($this->grossVolumeTry),
            'order_count' => $this->orderCount,
        ];
    }
}
