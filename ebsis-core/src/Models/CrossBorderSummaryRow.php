<?php

declare(strict_types=1);

namespace Ebsis\Core\Models;

use Ebsis\Core\Support\MoneyHelper;

final class CrossBorderSummaryRow
{
    public function __construct(
        public readonly int $year,
        public readonly string $scopeKey,
        public readonly string $countryCode,
        public readonly string $paymentMethodCode,
        public readonly int $orderCount,
        public readonly float $grossAmountTry,
        public readonly float $refundedAmountTry,
        public readonly float $netAmountTry,
    ) {
    }

    /**
     * @return array<string, string|int>
     */
    public function toTemplateRow(): array
    {
        return [
            'year' => $this->year,
            'country_code' => strtoupper($this->countryCode),
            'payment_method' => $this->paymentMethodCode,
            'order_count' => $this->orderCount,
            'net_amount_try' => MoneyHelper::formatDecimal($this->netAmountTry),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'year' => $this->year,
            'scope_key' => $this->scopeKey,
            'country_code' => strtoupper($this->countryCode),
            'payment_method' => $this->paymentMethodCode,
            'order_count' => $this->orderCount,
            'gross_amount_try' => MoneyHelper::roundCurrency($this->grossAmountTry),
            'refunded_amount_try' => MoneyHelper::roundCurrency($this->refundedAmountTry),
            'net_amount_try' => MoneyHelper::roundCurrency($this->netAmountTry),
        ];
    }
}
