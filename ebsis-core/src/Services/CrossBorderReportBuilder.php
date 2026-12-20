<?php

declare(strict_types=1);

namespace Ebsis\Core\Services;

use Ebsis\Core\Contracts\ExchangeRateProviderInterface;
use Ebsis\Core\Contracts\OrderProviderInterface;
use Ebsis\Core\Models\CrossBorderSummaryRow;
use Ebsis\Core\Models\OrderRecord;
use Ebsis\Core\Models\StoreContext;
use Ebsis\Core\Support\MoneyHelper;

/**
 * Sinir otesi e-ticaret (e-ihracat) yillik (1 Ocak - 31 Aralik) hacim raporlayici.
 * Iptal edilen siparisleri dislar, tam/kismi iadeleri duser, dovizleri TRY'ye cevirir
 * ve multistore ortamlarda hem magaza bazli ayri hem de VKN bazli konsolide rapor uretir.
 */
final class CrossBorderReportBuilder
{
    public const MODE_PER_STORE = 'per_store';
    public const MODE_CONSOLIDATED_BY_VKN = 'consolidated_by_vkn';

    public function __construct(
        private readonly OrderProviderInterface $orderProvider,
        private readonly ExchangeRateProviderInterface $exchangeRateProvider,
    ) {
    }

    /**
     * Tek bir magaza icin 1 Ocak - 31 Aralik sinir otesi satis ozeti uretir.
     *
     * @return CrossBorderSummaryRow[]
     */
    public function buildForStore(StoreContext $store, int $year): array
    {
        $from = new \DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year));
        $to = new \DateTimeImmutable(sprintf('%04d-12-31 23:59:59', $year));

        $orders = $this->orderProvider->getOrders($store->storeKey, $from, $to);

        return $this->aggregateOrders($orders, $store, $year, $store->storeKey);
    }

    /**
     * Birden fazla magaza icin magaza bazli ayri raporlar uretir.
     *
     * @param StoreContext[] $stores
     * @return array<string, CrossBorderSummaryRow[]> storeKey => rows
     */
    public function buildPerStore(array $stores, int $year): array
    {
        $result = [];
        foreach ($stores as $store) {
            if (!$store->active) {
                continue;
            }
            $result[$store->storeKey] = $this->buildForStore($store, $year);
        }

        return $result;
    }

    /**
     * Ayni VKN/TCKN altindaki magazalari tek raporda birlestirir; farkli VKN'leri asla karistirmaz.
     *
     * @param StoreContext[] $stores
     * @return array<string, CrossBorderSummaryRow[]> vknTckn => rows
     */
    public function buildConsolidatedByVkn(array $stores, int $year): array
    {
        $from = new \DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year));
        $to = new \DateTimeImmutable(sprintf('%04d-12-31 23:59:59', $year));

        /** @var array<string, array<string, array{country: string, payment: string, count: int, gross: float, refunded: float, net: float}>> $bucketsByVkn */
        $bucketsByVkn = [];

        foreach ($stores as $store) {
            if (!$store->active) {
                continue;
            }

            $vknKey = trim($store->vknTckn) !== '' ? trim($store->vknTckn) : ('UNASSIGNED:' . $store->storeKey);
            if (!isset($bucketsByVkn[$vknKey])) {
                $bucketsByVkn[$vknKey] = [];
            }

            $orders = $this->orderProvider->getOrders($store->storeKey, $from, $to);
            $this->accumulateIntoBuckets($bucketsByVkn[$vknKey], $orders, $store, $year);
        }

        $consolidated = [];
        foreach ($bucketsByVkn as $vknKey => $buckets) {
            $consolidated[$vknKey] = $this->bucketsToRows($buckets, $year, $vknKey);
        }

        ksort($consolidated);

        return $consolidated;
    }

    /**
     * @param CrossBorderSummaryRow[] $rows
     * @return array<int, array<string, string|int>>
     */
    public function toTemplateRows(array $rows): array
    {
        $output = [];
        foreach ($rows as $row) {
            $output[] = $row->toTemplateRow();
        }

        return $output;
    }

    /**
     * @param OrderRecord[] $orders
     * @return CrossBorderSummaryRow[]
     */
    private function aggregateOrders(array $orders, StoreContext $store, int $year, string $scopeKey): array
    {
        $buckets = [];
        $this->accumulateIntoBuckets($buckets, $orders, $store, $year);

        return $this->bucketsToRows($buckets, $year, $scopeKey);
    }

    /**
     * @param array<string, array{country: string, payment: string, count: int, gross: float, refunded: float, net: float}> $buckets
     * @param OrderRecord[] $orders
     */
    private function accumulateIntoBuckets(array &$buckets, array $orders, StoreContext $store, int $year): void
    {
        foreach ($orders as $order) {
            if ($order->storeKey !== $store->storeKey) {
                continue;
            }
            if ((int) $order->orderDate->format('Y') !== $year) {
                continue;
            }
            if (!$order->isCrossBorder()) {
                continue;
            }
            if ($order->isCancelled() || $order->status === OrderRecord::STATUS_REFUNDED) {
                continue;
            }

            $netOriginal = $order->getNetAmount();
            if ($netOriginal <= 0.0) {
                continue;
            }

            $grossTry = $this->exchangeRateProvider->convertToTry(
                $order->grossAmount,
                $order->currencyCode,
                $order->orderDate
            );
            $refundedTry = $order->refundedAmount > 0.0
                ? $this->exchangeRateProvider->convertToTry(
                    min($order->refundedAmount, $order->grossAmount),
                    $order->currencyCode,
                    $order->orderDate
                )
                : 0.0;
            $netTry = MoneyHelper::roundCurrency(max(0.0, $grossTry - $refundedTry));

            if ($netTry <= 0.0) {
                continue;
            }

            $country = strtoupper(trim($order->destinationCountryCode));
            $payment = $store->mapPaymentMethod($order->paymentMethodCode);
            $bucketKey = $country . '|' . $payment;

            if (!isset($buckets[$bucketKey])) {
                $buckets[$bucketKey] = [
                    'country' => $country,
                    'payment' => $payment,
                    'count' => 0,
                    'gross' => 0.0,
                    'refunded' => 0.0,
                    'net' => 0.0,
                ];
            }

            $buckets[$bucketKey]['count']++;
            $buckets[$bucketKey]['gross'] = MoneyHelper::roundCurrency($buckets[$bucketKey]['gross'] + $grossTry);
            $buckets[$bucketKey]['refunded'] = MoneyHelper::roundCurrency($buckets[$bucketKey]['refunded'] + $refundedTry);
            $buckets[$bucketKey]['net'] = MoneyHelper::roundCurrency($buckets[$bucketKey]['net'] + $netTry);
        }
    }

    /**
     * @param array<string, array{country: string, payment: string, count: int, gross: float, refunded: float, net: float}> $buckets
     * @return CrossBorderSummaryRow[]
     */
    private function bucketsToRows(array $buckets, int $year, string $scopeKey): array
    {
        ksort($buckets);
        $rows = [];

        foreach ($buckets as $bucket) {
            $rows[] = new CrossBorderSummaryRow(
                year: $year,
                scopeKey: $scopeKey,
                countryCode: $bucket['country'],
                paymentMethodCode: $bucket['payment'],
                orderCount: $bucket['count'],
                grossAmountTry: $bucket['gross'],
                refundedAmountTry: $bucket['refunded'],
                netAmountTry: $bucket['net'],
            );
        }

        return $rows;
    }
}
