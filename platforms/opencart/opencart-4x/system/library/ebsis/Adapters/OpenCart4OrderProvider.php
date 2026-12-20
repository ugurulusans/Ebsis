<?php

declare(strict_types=1);

namespace Ebsis\OpenCart4\Adapters;

use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Contracts\ExchangeRateProviderInterface;
use Ebsis\Core\Contracts\OrderProviderInterface;
use Ebsis\Core\Models\OrderRecord;
use Ebsis\OpenCart4\Bootstrap;

/**
 * OpenCart 4.x order provider scoped by `store_id` and date range.
 *
 * Automatically adapts to:
 * - OC 4.0.2+ / 4.1.x JSON `payment_method` & `shipping_method` vs OC 4.0.0-4.0.1 `payment_code`/`shipping_code`
 * - Store origin country dynamically from `config_country_id` -> `oc_country` (warns on fallback to TR)
 * - Real order statuses (`completed`, `cancelled`, `refunded`, `partially_refunded`) from store status config & names
 * - Refund amounts from full refund status, negative `oc_order_total` refund/credit rows, `oc_return`, and optional partial refund hook/config
 * - Missing/zero `currency_value` via `ExchangeRateProvider` with explicit warning (never silently assumes 1.0 for foreign currencies)
 */
final class OpenCart4OrderProvider implements OrderProviderInterface
{
    private object $db;
    private object $config;
    private string $prefix;
    private ?ExchangeRateProviderInterface $exchangeRateProvider;
    private ?ConfigStorageInterface $configStorage;
    /** @var callable|null */
    private $partialRefundResolver;

    /** @var list<string> */
    private array $warnings = [];
    private ?bool $hasLegacyCodeColumns = null;
    private ?bool $hasReturnTable = null;

    /**
     * @param callable(int, array<string, mixed>, float): float|null $partialRefundResolver
     */
    public function __construct(
        object $db,
        object $config,
        string $prefix = DB_PREFIX,
        ?ExchangeRateProviderInterface $exchangeRateProvider = null,
        ?ConfigStorageInterface $configStorage = null,
        ?callable $partialRefundResolver = null
    ) {
        $this->db = $db;
        $this->config = $config;
        $this->prefix = $prefix;
        $this->exchangeRateProvider = $exchangeRateProvider;
        $this->configStorage = $configStorage;
        $this->partialRefundResolver = $partialRefundResolver;
    }

    /**
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return array_values(array_unique($this->warnings));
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
     * @return list<array<string, mixed>>
     */
    public function fetchRawOrders(string $storeKey, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $this->warnings = [];
        $storeId = (int) $storeKey;
        $languageId = max(1, (int) ($this->config->get('config_language_id') ?: 1));

        $originCountry = $this->resolveStoreOriginCountry($storeId);
        $baseCurrency = $this->resolveStoreBaseCurrency($storeId);

        $completeStatusIds = $this->resolveIncludedOrderStatusIds($storeKey);
        $cancelledStatusIds = $this->resolveCancelledOrderStatusIds($storeKey, $languageId);
        $refundedStatusIds = $this->resolveRefundedOrderStatusIds($storeKey, $languageId);

        $allQueryStatusIds = array_values(array_unique(array_merge(
            $completeStatusIds,
            $cancelledStatusIds,
            $refundedStatusIds
        )));

        $hasCodeCols = $this->hasLegacyPaymentCodeColumn();
        $extraCols = $hasCodeCols
            ? 'o.`payment_code`, o.`shipping_code`,'
            : "'' AS `payment_code`, '' AS `shipping_code`,";

        $sql = "SELECT
                    o.`order_id`,
                    o.`store_id`,
                    o.`order_status_id`,
                    COALESCE(os.`name`, '') AS `order_status_name`,
                    o.`total`,
                    o.`currency_code`,
                    o.`currency_value`,
                    {$extraCols}
                    o.`payment_method`,
                    o.`shipping_method`,
                    o.`date_added`,
                    COALESCE(sc.`iso_code_2`, pc.`iso_code_2`, '') AS `country_iso2`,
                    COALESCE(sc.`name`, pc.`name`, '') AS `country_name`
                FROM `{$this->prefix}order` o
                LEFT JOIN `{$this->prefix}order_status` os
                    ON os.`order_status_id` = o.`order_status_id` AND os.`language_id` = " . (int) $languageId . "
                LEFT JOIN `{$this->prefix}country` sc ON sc.`country_id` = o.`shipping_country_id`
                LEFT JOIN `{$this->prefix}country` pc ON pc.`country_id` = o.`payment_country_id`
                WHERE o.`store_id` = " . (int) $storeId . "
                  AND o.`date_added` >= '" . $this->db->escape($from->format('Y-m-d H:i:s')) . "'
                  AND o.`date_added` <= '" . $this->db->escape($to->format('Y-m-d H:i:s')) . "'";

        if ($allQueryStatusIds !== []) {
            $sql .= ' AND o.`order_status_id` IN (' . implode(',', array_map('intval', $allQueryStatusIds)) . ')';
        } else {
            $sql .= ' AND o.`order_status_id` > 0';
        }

        $sql .= ' ORDER BY o.`date_added` ASC, o.`order_id` ASC';

        $query = $this->db->query($sql);
        $orderIds = array_map(static fn (array $r): int => (int) $r['order_id'], $query->rows);
        $orderTotalRefundsBase = $this->fetchOrderTotalRefunds($orderIds);
        $returnTableRefundsBase = $this->fetchReturnTableRefunds($orderIds);
        $partialRefundOverrides = $this->loadPartialRefundOverrides($storeKey);

        $results = [];

        foreach ($query->rows as $row) {
            $orderId = (int) $row['order_id'];
            $orderDate = new \DateTimeImmutable((string) $row['date_added']);
            $currencyCode = strtoupper(trim((string) ($row['currency_code'] ?: $baseCurrency)));
            $baseTotal = (float) $row['total'];
            $rawCurrencyValue = (float) ($row['currency_value'] ?? 0.0);

            [$orderCurrencyAmount, $effectiveCurrencyCode, $effectiveCurrencyMultiplier] = $this->resolveOrderAmounts(
                $orderId,
                $baseTotal,
                $baseCurrency,
                $currencyCode,
                $rawCurrencyValue,
                $orderDate
            );

            $countryIso2 = strtoupper(trim((string) ($row['country_iso2'] ?? '')));
            if ($countryIso2 === '') {
                $countryIso2 = $originCountry;
                $this->warnings[] = sprintf(
                    'Sipariş #%d için teslimat/fatura ülke bilgisi bulunamadı; mağaza ülkesi (%s) varsayıldı.',
                    $orderId,
                    $originCountry
                );
            }

            $statusId = (int) $row['order_status_id'];
            $statusName = (string) ($row['order_status_name'] ?? '');
            $mappedStatus = $this->mapOrderStatus($statusId, $statusName, $cancelledStatusIds, $refundedStatusIds);

            $refundedAmount = $this->resolveRefundedAmount(
                $orderId,
                $row,
                $mappedStatus,
                $orderCurrencyAmount,
                $effectiveCurrencyMultiplier,
                $orderTotalRefundsBase[$orderId] ?? 0.0,
                $returnTableRefundsBase[$orderId] ?? 0.0,
                $partialRefundOverrides[$orderId] ?? 0.0
            );

            if ($mappedStatus === OrderRecord::STATUS_COMPLETED && $refundedAmount > 0.0) {
                if ($refundedAmount >= $orderCurrencyAmount) {
                    $refundedAmount = $orderCurrencyAmount;
                    $mappedStatus = OrderRecord::STATUS_REFUNDED;
                } else {
                    $mappedStatus = OrderRecord::STATUS_PARTIALLY_REFUNDED;
                }
            }

            $netOrderCurrencyAmount = ($mappedStatus === OrderRecord::STATUS_CANCELLED || $mappedStatus === OrderRecord::STATUS_REFUNDED)
                ? 0.0
                : max(0.0, round($orderCurrencyAmount - $refundedAmount, 2));

            $amountTry = $this->convertAmountToTry($netOrderCurrencyAmount, $effectiveCurrencyCode, $orderDate);
            $isCrossBorder = $countryIso2 !== $originCountry;

            [$payCode, $payLabel] = $this->parseOc4MethodField((string) ($row['payment_method'] ?? ''), (string) ($row['payment_code'] ?? ''));
            [$shipCode, $shipLabel] = $this->parseOc4MethodField((string) ($row['shipping_method'] ?? ''), (string) ($row['shipping_code'] ?? ''));
            $normalizedPayment = $this->normalizePaymentMethod($payCode, $payLabel);

            $results[] = [
                'orderId' => (string) $orderId,
                'order_id' => (string) $orderId,
                'storeKey' => (string) $storeId,
                'store_key' => (string) $storeId,
                'orderDate' => $orderDate,
                'order_date' => $orderDate,
                'destinationCountryCode' => $countryIso2,
                'destination_country_code' => $countryIso2,
                'country_code' => $countryIso2,
                'countryName' => (string) $row['country_name'],
                'paymentMethodCode' => $normalizedPayment,
                'payment_method_code' => $normalizedPayment,
                'payment_method' => $normalizedPayment,
                'paymentMethodLabel' => $payLabel,
                'carrierCode' => $shipCode !== '' ? $shipCode : $shipLabel,
                'carrier_code' => $shipCode !== '' ? $shipCode : $shipLabel,
                'currencyCode' => $effectiveCurrencyCode,
                'currency_code' => $effectiveCurrencyCode,
                'grossAmount' => $orderCurrencyAmount,
                'gross_amount' => $orderCurrencyAmount,
                'refundedAmount' => $refundedAmount,
                'refunded_amount' => $refundedAmount,
                'amount_try' => $amountTry,
                'status' => $mappedStatus,
                'order_status_id' => $statusId,
                'order_status_name' => $statusName,
                'originCountryCode' => $originCountry,
                'origin_country_code' => $originCountry,
                'is_cross_border' => $isCrossBorder,
            ];
        }

        return $results;
    }

    /**
     * Parses OpenCart 4.0.2+ JSON payment/shipping method column or falls back to plain string + legacy code column.
     *
     * @return array{0: string, 1: string} [code, name]
     */
    private function parseOc4MethodField(string $methodValue, string $legacyCode): array
    {
        $trimmed = trim($methodValue);
        if ($trimmed !== '' && $trimmed[0] === '{') {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $code = (string) ($decoded['code'] ?? $legacyCode);
                $name = (string) ($decoded['name'] ?? $decoded['title'] ?? $code);
                return [$code, $name];
            }
        }

        return [$legacyCode, $trimmed];
    }

    private function hasLegacyPaymentCodeColumn(): bool
    {
        if ($this->hasLegacyCodeColumns !== null) {
            return $this->hasLegacyCodeColumns;
        }

        $query = $this->db->query("SHOW COLUMNS FROM `{$this->prefix}order` LIKE 'payment_code'");
        $this->hasLegacyCodeColumns = !empty($query->rows);

        return $this->hasLegacyCodeColumns;
    }

    private function resolveStoreOriginCountry(int $storeId): string
    {
        $countryId = 0;
        $settingQuery = $this->db->query(
            "SELECT `value` FROM `{$this->prefix}setting`
             WHERE `store_id` = " . (int) $storeId . "
               AND `code` = 'config'
               AND `key` = 'config_country_id'
             LIMIT 1"
        );
        if (!empty($settingQuery->row['value'])) {
            $countryId = (int) $settingQuery->row['value'];
        }
        if ($countryId <= 0) {
            $countryId = (int) ($this->config->get('config_country_id') ?: 0);
        }

        if ($countryId > 0) {
            $countryQuery = $this->db->query(
                "SELECT `iso_code_2` FROM `{$this->prefix}country`
                 WHERE `country_id` = " . (int) $countryId . "
                 LIMIT 1"
            );
            $iso2 = strtoupper(trim((string) ($countryQuery->row['iso_code_2'] ?? '')));
            if (preg_match('/^[A-Z]{2}$/', $iso2) === 1) {
                return $iso2;
            }
        }

        $this->warnings[] = sprintf(
            'Mağaza (store_id=%d) için config_country_id üzerinden ülke ISO kodu okunamadı; varsayılan olarak "TR" kullanıldı. Mağaza yerel ayarlarını kontrol edin.',
            $storeId
        );

        return 'TR';
    }

    private function resolveStoreBaseCurrency(int $storeId): string
    {
        $settingQuery = $this->db->query(
            "SELECT `value` FROM `{$this->prefix}setting`
             WHERE `store_id` = " . (int) $storeId . "
               AND `code` = 'config'
               AND `key` = 'config_currency'
             LIMIT 1"
        );
        if (!empty($settingQuery->row['value'])) {
            return strtoupper(trim((string) $settingQuery->row['value']));
        }

        return strtoupper((string) ($this->config->get('config_currency') ?: 'TRY'));
    }

    /**
     * @return array{0: float, 1: string, 2: float} [grossAmountInOrderCurrency, effectiveCurrencyCode, baseToOrderMultiplier]
     */
    private function resolveOrderAmounts(
        int $orderId,
        float $baseTotal,
        string $baseCurrency,
        string $currencyCode,
        float $rawCurrencyValue,
        \DateTimeImmutable $orderDate
    ): array {
        if ($currencyCode === $baseCurrency) {
            return [round($baseTotal, 2), $currencyCode, 1.0];
        }

        if ($rawCurrencyValue > 0.0) {
            return [round($baseTotal * $rawCurrencyValue, 2), $currencyCode, $rawCurrencyValue];
        }

        if ($this->exchangeRateProvider !== null) {
            try {
                $baseToTry = $this->exchangeRateProvider->getRate($baseCurrency, $orderDate);
                $orderToTry = $this->exchangeRateProvider->getRate($currencyCode, $orderDate);
                if ($baseToTry > 0.0 && $orderToTry > 0.0) {
                    $multiplier = $baseToTry / $orderToTry;
                    $this->warnings[] = sprintf(
                        'Sipariş #%d için currency_value değeri boş/0 geldi (%s); tutar ExchangeRateProvider kuruyla hesaplandı.',
                        $orderId,
                        $currencyCode
                    );
                    return [round($baseTotal * $multiplier, 2), $currencyCode, $multiplier];
                }
            } catch (\Throwable $e) {
                $this->warnings[] = sprintf(
                    'Sipariş #%d için currency_value boş/0 ve ExchangeRateProvider kur çevirisi başarısız (%s): %s. Mağaza temel para birimi (%s) kullanıldı.',
                    $orderId,
                    $currencyCode,
                    $e->getMessage(),
                    $baseCurrency
                );
                return [round($baseTotal, 2), $baseCurrency, 1.0];
            }
        }

        $this->warnings[] = sprintf(
            'Sipariş #%d için currency_value değeri boş/0 (%s) ve kur sağlayıcısı mevcut değil; sessiz 1.0 varsayımı yerine mağaza temel para birimi (%s) kullanıldı.',
            $orderId,
            $currencyCode,
            $baseCurrency
        );

        return [round($baseTotal, 2), $baseCurrency, 1.0];
    }

    /**
     * @param list<int> $cancelledStatusIds
     * @param list<int> $refundedStatusIds
     */
    private function mapOrderStatus(
        int $statusId,
        string $statusName,
        array $cancelledStatusIds,
        array $refundedStatusIds
    ): string {
        if (in_array($statusId, $refundedStatusIds, true)) {
            return OrderRecord::STATUS_REFUNDED;
        }
        if (in_array($statusId, $cancelledStatusIds, true)) {
            return OrderRecord::STATUS_CANCELLED;
        }

        $lowerName = mb_strtolower(trim($statusName), 'UTF-8');
        if ($lowerName !== '') {
            if (preg_match('/(refund|iade|reversed|geri\s*odeme|geri\s*ödeme)/u', $lowerName) === 1) {
                return OrderRecord::STATUS_REFUNDED;
            }
            if (preg_match('/(cancel|iptal|void|denied|failed|expired|chargeback)/u', $lowerName) === 1) {
                return OrderRecord::STATUS_CANCELLED;
            }
        }

        return OrderRecord::STATUS_COMPLETED;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function resolveRefundedAmount(
        int $orderId,
        array $row,
        string $mappedStatus,
        float $grossAmount,
        float $currencyMultiplier,
        float $orderTotalRefundBase,
        float $returnTableRefundBase,
        float $manualPartialOverride
    ): float {
        if ($mappedStatus === OrderRecord::STATUS_REFUNDED) {
            return round(max(0.0, $grossAmount), 2);
        }

        $refundAmount = 0.0;

        if ($orderTotalRefundBase > 0.0) {
            $refundAmount = max($refundAmount, round($orderTotalRefundBase * $currencyMultiplier, 2));
        }

        if ($returnTableRefundBase > 0.0) {
            $refundAmount = max($refundAmount, round($returnTableRefundBase * $currencyMultiplier, 2));
        }

        if ($manualPartialOverride > 0.0) {
            $refundAmount = max($refundAmount, round($manualPartialOverride, 2));
        }

        if ($this->partialRefundResolver !== null) {
            $hookRefund = (float) ($this->partialRefundResolver)($orderId, $row, $grossAmount);
            if ($hookRefund > 0.0) {
                $refundAmount = max($refundAmount, round($hookRefund, 2));
            }
        }

        return min(round(max(0.0, $grossAmount), 2), round(max(0.0, $refundAmount), 2));
    }

    /**
     * @param list<int> $orderIds
     * @return array<int, float>
     */
    private function fetchOrderTotalRefunds(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $idList = implode(',', array_map('intval', $orderIds));
        $query = $this->db->query(
            "SELECT `order_id`, SUM(ABS(`value`)) AS `refund_total`
             FROM `{$this->prefix}order_total`
             WHERE `order_id` IN ({$idList})
               AND `code` IN ('refund', 'credit', 'return')
               AND `value` < 0
             GROUP BY `order_id`"
        );

        $map = [];
        foreach ($query->rows as $row) {
            $map[(int) $row['order_id']] = round((float) $row['refund_total'], 2);
        }

        return $map;
    }

    /**
     * @param list<int> $orderIds
     * @return array<int, float>
     */
    private function fetchReturnTableRefunds(array $orderIds): array
    {
        if ($orderIds === [] || !$this->returnTableExists()) {
            return [];
        }

        $idList = implode(',', array_map('intval', $orderIds));
        $completeReturnStatusId = (int) ($this->config->get('config_return_status_id') ?: 0);

        $sql = "SELECT
                    r.`order_id`,
                    SUM(COALESCE(op.`price`, 0) * GREATEST(1, r.`quantity`)) AS `return_total`
                FROM `{$this->prefix}return` r
                LEFT JOIN `{$this->prefix}order_product` op
                    ON op.`order_id` = r.`order_id`
                   AND (op.`product_id` = r.`product_id` OR (op.`model` <> '' AND op.`model` = r.`model`))
                LEFT JOIN `{$this->prefix}return_status` rs
                    ON rs.`return_status_id` = r.`return_status_id`
                   AND rs.`language_id` = " . max(1, (int) ($this->config->get('config_language_id') ?: 1)) . "
                WHERE r.`order_id` IN ({$idList})";

        if ($completeReturnStatusId > 0) {
            $sql .= " AND (r.`return_status_id` = " . (int) $completeReturnStatusId . "
                      OR LOWER(COALESCE(rs.`name`, '')) LIKE '%complete%'
                      OR LOWER(COALESCE(rs.`name`, '')) LIKE '%tamam%'
                      OR LOWER(COALESCE(rs.`name`, '')) LIKE '%iade%')";
        } else {
            $sql .= " AND (LOWER(COALESCE(rs.`name`, '')) LIKE '%complete%'
                      OR LOWER(COALESCE(rs.`name`, '')) LIKE '%tamam%'
                      OR LOWER(COALESCE(rs.`name`, '')) LIKE '%iade%')";
        }

        $sql .= ' GROUP BY r.`order_id`';

        try {
            $query = $this->db->query($sql);
        } catch (\Throwable) {
            return [];
        }

        $map = [];
        foreach ($query->rows as $row) {
            $val = round((float) ($row['return_total'] ?? 0.0), 2);
            if ($val > 0.0) {
                $map[(int) $row['order_id']] = $val;
            }
        }

        return $map;
    }

    /**
     * @return array<int, float>
     */
    private function loadPartialRefundOverrides(string $storeKey): array
    {
        $raw = $this->configStorage?->get($storeKey, 'partial_refund_overrides', []);
        if (!is_array($raw)) {
            return [];
        }

        $map = [];
        foreach ($raw as $orderId => $amount) {
            $id = (int) $orderId;
            $val = (float) $amount;
            if ($id > 0 && $val > 0.0) {
                $map[$id] = round($val, 2);
            }
        }

        return $map;
    }

    private function returnTableExists(): bool
    {
        if ($this->hasReturnTable !== null) {
            return $this->hasReturnTable;
        }

        $query = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape($this->prefix . 'return') . "'");
        $this->hasReturnTable = !empty($query->rows);
        return $this->hasReturnTable;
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

    /**
     * @return list<int>
     */
    private function resolveCancelledOrderStatusIds(string $storeKey, int $languageId): array
    {
        $configured = $this->configStorage?->get($storeKey, 'cancelled_order_statuses', []);
        if (is_array($configured) && $configured !== []) {
            return array_values(array_unique(array_filter(array_map('intval', $configured), static fn (int $id): bool => $id > 0)));
        }

        return $this->detectStatusIdsByPattern($languageId, '/(cancel|iptal|void|denied|failed|expired|chargeback)/u');
    }

    /**
     * @return list<int>
     */
    private function resolveRefundedOrderStatusIds(string $storeKey, int $languageId): array
    {
        $configured = $this->configStorage?->get($storeKey, 'refunded_order_statuses', []);
        if (is_array($configured) && $configured !== []) {
            return array_values(array_unique(array_filter(array_map('intval', $configured), static fn (int $id): bool => $id > 0)));
        }

        return $this->detectStatusIdsByPattern($languageId, '/(refund|iade|reversed|geri\s*odeme|geri\s*ödeme)/u');
    }

    /**
     * @return list<int>
     */
    private function detectStatusIdsByPattern(int $languageId, string $pattern): array
    {
        $query = $this->db->query(
            "SELECT `order_status_id`, `name`
             FROM `{$this->prefix}order_status`
             WHERE `language_id` = " . (int) $languageId
        );

        $ids = [];
        foreach ($query->rows as $row) {
            $name = mb_strtolower((string) ($row['name'] ?? ''), 'UTF-8');
            if ($name !== '' && preg_match($pattern, $name) === 1) {
                $ids[] = (int) $row['order_status_id'];
            }
        }

        return array_values(array_unique($ids));
    }

    private function convertAmountToTry(float $amount, string $currencyCode, \DateTimeImmutable $date): float
    {
        if ($amount <= 0.0) {
            return 0.0;
        }
        if ($currencyCode === 'TRY') {
            return round($amount, 2);
        }

        if ($this->exchangeRateProvider !== null) {
            try {
                return round($this->exchangeRateProvider->convertToTry($amount, $currencyCode, $date), 2);
            } catch (\Throwable $e) {
                $this->warnings[] = sprintf('Kur çevirisi başarısız (%s -> TRY): %s', $currencyCode, $e->getMessage());
            }
        }

        return round($amount, 2);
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
