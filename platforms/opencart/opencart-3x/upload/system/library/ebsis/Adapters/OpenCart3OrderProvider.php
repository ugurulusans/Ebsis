<?php

declare(strict_types=1);

namespace Ebsis\OpenCart3\Adapters;

use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Contracts\ExchangeRateProviderInterface;
use Ebsis\Core\Contracts\OrderProviderInterface;
use Ebsis\Core\Models\OrderRecord;
use Ebsis\OpenCart3\Bootstrap;

/**
 * OpenCart 3.x order provider scoped by `store_id` and date range.
 */
final class OpenCart3OrderProvider implements OrderProviderInterface
{
    private object $db;
    private object $config;
    private string $prefix;
    private ?ExchangeRateProviderInterface $exchangeRateProvider;
    private ?ConfigStorageInterface $configStorage;

    public function __construct(
        object $db,
        object $config,
        string $prefix = DB_PREFIX,
        ?ExchangeRateProviderInterface $exchangeRateProvider = null,
        ?ConfigStorageInterface $configStorage = null
    ) {
        $this->db = $db;
        $this->config = $config;
        $this->prefix = $prefix;
        $this->exchangeRateProvider = $exchangeRateProvider;
        $this->configStorage = $configStorage;
    }

    /**
     * @return list<OrderRecord>
     */
    public function getOrders(string $storeKey, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->fetchRawOrders($storeKey, $from, $to);
        $records = [];

        foreach ($rows as $row) {
            /** @var OrderRecord $record */
            $record = Bootstrap::hydrateModel(OrderRecord::class, $row);
            $records[] = $record;
        }

        return $records;
    }

    /**
     * Fetches normalized order rows (also usable when summarizing directly in admin views).
     *
     * @return list<array<string, mixed>>
     */
    public function fetchRawOrders(string $storeKey, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $storeId = (int) $storeKey;
        $statusIds = $this->resolveIncludedOrderStatusIds($storeKey);

        $sql = "SELECT
                    o.`order_id`,
                    o.`store_id`,
                    o.`order_status_id`,
                    o.`total`,
                    o.`currency_code`,
                    o.`currency_value`,
                    o.`payment_code`,
                    o.`payment_method`,
                    o.`shipping_code`,
                    o.`shipping_method`,
                    o.`date_added`,
                    COALESCE(sc.`iso_code_2`, pc.`iso_code_2`, 'TR') AS `country_iso2`,
                    COALESCE(sc.`name`, pc.`name`, 'Turkey') AS `country_name`
                FROM `{$this->prefix}order` o
                LEFT JOIN `{$this->prefix}country` sc ON sc.`country_id` = o.`shipping_country_id`
                LEFT JOIN `{$this->prefix}country` pc ON pc.`country_id` = o.`payment_country_id`
                WHERE o.`store_id` = " . (int) $storeId . "
                  AND o.`date_added` >= '" . $this->db->escape($from->format('Y-m-d H:i:s')) . "'
                  AND o.`date_added` <= '" . $this->db->escape($to->format('Y-m-d H:i:s')) . "'";

        if ($statusIds !== []) {
            $sql .= ' AND o.`order_status_id` IN (' . implode(',', array_map('intval', $statusIds)) . ')';
        } else {
            $sql .= ' AND o.`order_status_id` > 0';
        }

        $sql .= ' ORDER BY o.`date_added` ASC, o.`order_id` ASC';

        $query = $this->db->query($sql);
        $baseCurrency = strtoupper((string) ($this->config->get('config_currency') ?: 'TRY'));
        $results = [];

        foreach ($query->rows as $row) {
            $orderDate = new \DateTimeImmutable((string) $row['date_added']);
            $currencyCode = strtoupper((string) ($row['currency_code'] ?: $baseCurrency));
            $baseTotal = (float) $row['total'];
            $currencyValue = (float) ($row['currency_value'] ?: 1.0);

            // OpenCart stores `order.total` in the store's default base currency; `total * currency_value` is in `currency_code`.
            $orderCurrencyAmount = $currencyValue > 0.0 ? round($baseTotal * $currencyValue, 2) : round($baseTotal, 2);
            $amountTry = $this->convertBaseAmountToTry($baseTotal, $baseCurrency, $orderDate);

            $countryIso2 = strtoupper((string) ($row['country_iso2'] ?: 'TR'));
            $isCrossBorder = $countryIso2 !== 'TR';
            $paymentCode = $this->normalizePaymentMethod((string) ($row['payment_code'] ?? ''), (string) ($row['payment_method'] ?? ''));

            $results[] = [
                'orderId' => (string) $row['order_id'],
                'order_id' => (string) $row['order_id'],
                'storeKey' => (string) $storeId,
                'store_key' => (string) $storeId,
                'orderDate' => $orderDate,
                'order_date' => $orderDate,
                'destinationCountryCode' => $countryIso2,
                'destination_country_code' => $countryIso2,
                'country_code' => $countryIso2,
                'countryName' => (string) $row['country_name'],
                'paymentMethodCode' => $paymentCode,
                'payment_method_code' => $paymentCode,
                'payment_method' => $paymentCode,
                'paymentMethodLabel' => (string) $row['payment_method'],
                'carrierCode' => (string) ($row['shipping_code'] ?: $row['shipping_method'] ?: ''),
                'carrier_code' => (string) ($row['shipping_code'] ?: $row['shipping_method'] ?: ''),
                'currencyCode' => $currencyCode,
                'currency_code' => $currencyCode,
                'grossAmount' => $orderCurrencyAmount,
                'gross_amount' => $orderCurrencyAmount,
                'refundedAmount' => 0.0,
                'refunded_amount' => 0.0,
                'amount_try' => $amountTry,
                'status' => 'completed',
                'originCountryCode' => 'TR',
                'origin_country_code' => 'TR',
                'order_status_id' => (int) $row['order_status_id'],
                'is_cross_border' => $isCrossBorder,
            ];
        }

        return $results;
    }

    /**
     * @return list<int>
     */
    private function resolveIncludedOrderStatusIds(string $storeKey): array
    {
        $configured = $this->configStorage?->get($storeKey, 'included_order_statuses', []);
        if (is_array($configured) && $configured !== []) {
            return array_values(array_unique(array_filter(array_map('intval', $configured), static fn (int $id): bool => $id > 0)));
        }

        $complete = $this->config->get('config_complete_status');
        $processing = $this->config->get('config_processing_status');
        $merged = array_merge(
            is_array($complete) ? $complete : [],
            is_array($processing) ? $processing : []
        );

        return array_values(array_unique(array_filter(array_map('intval', $merged), static fn (int $id): bool => $id > 0)));
    }

    private function convertBaseAmountToTry(float $baseAmount, string $baseCurrency, \DateTimeImmutable $date): float
    {
        if ($baseCurrency === 'TRY') {
            return round($baseAmount, 2);
        }

        if ($this->exchangeRateProvider !== null) {
            return round($this->exchangeRateProvider->convertToTry($baseAmount, $baseCurrency, $date), 2);
        }

        return round($baseAmount, 2);
    }

    private function normalizePaymentMethod(string $code, string $label): string
    {
        $raw = strtolower(trim($code !== '' ? $code : $label));
        if ($raw === '') {
            return 'other';
        }

        if (str_contains($raw, 'cod') || str_contains($raw, 'kapida') || str_contains($raw, 'cash')) {
            return 'cash_on_delivery';
        }
        if (str_contains($raw, 'bank') || str_contains($raw, 'havale') || str_contains($raw, 'eft') || str_contains($raw, 'wire')) {
            return 'bank_transfer';
        }
        if (str_contains($raw, 'paypal') || str_contains($raw, 'wallet') || str_contains($raw, 'apple') || str_contains($raw, 'google')) {
            return 'digital_wallet';
        }
        if (
            str_contains($raw, 'card') || str_contains($raw, 'iyzico') || str_contains($raw, 'paytr')
            || str_contains($raw, 'stripe') || str_contains($raw, 'pos') || str_contains($raw, 'credit')
            || str_contains($raw, 'param') || str_contains($raw, 'garanti') || str_contains($raw, 'akbank')
        ) {
            return 'credit_card';
        }

        return preg_replace('/[^a-z0-9_]+/', '_', $raw) ?: 'other';
    }
}
