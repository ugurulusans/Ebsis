<?php

declare(strict_types=1);

namespace Ebsis\Core\Models;

/**
 * PII icermeyen, platformdan bagimsiz siparis ozeti.
 */
final class OrderRecord
{
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_REFUNDED = 'refunded';
    public const STATUS_PARTIALLY_REFUNDED = 'partially_refunded';

    public function __construct(
        public readonly string $orderId,
        public readonly string $storeKey,
        public readonly \DateTimeImmutable $orderDate,
        public readonly string $destinationCountryCode,
        public readonly string $paymentMethodCode,
        public readonly string $currencyCode,
        public readonly float $grossAmount,
        public readonly float $refundedAmount = 0.0,
        public readonly string $status = self::STATUS_COMPLETED,
        public readonly string $originCountryCode = 'TR',
        public readonly ?string $carrierCode = null,
    ) {
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function isCrossBorder(): bool
    {
        $dest = strtoupper(trim($this->destinationCountryCode));
        $origin = strtoupper(trim($this->originCountryCode));

        return $dest !== '' && $dest !== $origin;
    }

    public function getNetAmount(): float
    {
        if ($this->isCancelled() || $this->status === self::STATUS_REFUNDED) {
            return 0.0;
        }

        $net = $this->grossAmount - max(0.0, $this->refundedAmount);

        return $net > 0.0 ? $net : 0.0;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $dateRaw = $data['orderDate'] ?? $data['order_date'] ?? 'now';
        $orderDate = $dateRaw instanceof \DateTimeImmutable
            ? $dateRaw
            : new \DateTimeImmutable((string) $dateRaw);

        return new self(
            orderId: (string) ($data['orderId'] ?? $data['order_id'] ?? ''),
            storeKey: (string) ($data['storeKey'] ?? $data['store_key'] ?? 'default'),
            orderDate: $orderDate,
            destinationCountryCode: strtoupper((string) ($data['destinationCountryCode'] ?? $data['destination_country_code'] ?? 'TR')),
            paymentMethodCode: (string) ($data['paymentMethodCode'] ?? $data['payment_method_code'] ?? 'OTHER'),
            currencyCode: strtoupper((string) ($data['currencyCode'] ?? $data['currency_code'] ?? 'TRY')),
            grossAmount: (float) ($data['grossAmount'] ?? $data['gross_amount'] ?? 0.0),
            refundedAmount: (float) ($data['refundedAmount'] ?? $data['refunded_amount'] ?? 0.0),
            status: (string) ($data['status'] ?? self::STATUS_COMPLETED),
            originCountryCode: strtoupper((string) ($data['originCountryCode'] ?? $data['origin_country_code'] ?? 'TR')),
            carrierCode: isset($data['carrierCode']) ? (string) $data['carrierCode'] : (isset($data['carrier_code']) ? (string) $data['carrier_code'] : null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'order_id' => $this->orderId,
            'store_key' => $this->storeKey,
            'order_date' => $this->orderDate->format('Y-m-d H:i:s'),
            'destination_country_code' => strtoupper($this->destinationCountryCode),
            'payment_method_code' => $this->paymentMethodCode,
            'currency_code' => strtoupper($this->currencyCode),
            'gross_amount' => $this->grossAmount,
            'refunded_amount' => $this->refundedAmount,
            'net_amount' => $this->getNetAmount(),
            'status' => $this->status,
            'origin_country_code' => strtoupper($this->originCountryCode),
            'carrier_code' => $this->carrierCode,
        ];
    }
}
