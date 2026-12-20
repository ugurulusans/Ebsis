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
 * Iptal edilen siparisleri dislar, tam/kismi iadeleri duser, ayni magazada yinelenen
 * siparisleri (storeKey + orderId) tekillestirir, dovizleri TRY'ye cevirir ve multistore
 * ortamlarda hem magaza bazli ayri hem de VKN bazli konsolide rapor uretir.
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

        return $this->aggregateOrders($orders, $store, $year, (string) $store->storeKey);
    }

    /**
     * Birden fazla magaza icin magaza bazli ayri raporlar uretir.
     *
     * Not: PHP 64-bit dizilerde "0", "1" gibi saf sayisal anahtarlari int'e cevirebilir;
     * strict_types=1 ortamlarda dongu anahtarini (string) olarak kullanin veya
     * her satirdaki `$row->scopeKey` (her zaman string) alanini okuyun.
     *
     * @param StoreContext[] $stores
     * @return array<int|string, CrossBorderSummaryRow[]> storeKey => rows
     */
    public function buildPerStore(array $stores, int $year): array
    {
        $result = [];
        foreach ($stores as $store) {
            if (!$store->active) {
                continue;
            }
            $storeKey = (string) $store->storeKey;
            $result[$storeKey] = $this->buildForStore($store, $year);
        }

        return $result;
    }

    /**
     * Ayni VKN/TCKN altindaki magazalari tek raporda birlestirir; farkli VKN'leri asla karistirmaz.
     *
     * PHP 64-bit Dizi Anahtari Notu:
     * - Dahili gruplama "vkn:" onekli string anahtarla yapildigindan ic hesaplamada ve
     *   her `CrossBorderSummaryRow::$scopeKey` alaninda VKN/TCKN her zaman `string` olarak korunur.
     * - Geriye donuk uyumluluk icin dis dizi anahtari ham VKN/TCKN degeridir (`$result['1234567890']`);
     *   ancak 64-bit PHP basinda sifir olmayan sayisal dizi anahtarlarini otomatik `int`'e cevirdigi icin
     *   `strict_types=1` cagiranlar `foreach` anahtarini `(string) $vknKey` seklinde kullanmali,
     *   satirdaki `$row->scopeKey` alanini okumali veya garanti string anahtarli
     *   `buildConsolidatedGroupsByVkn()` metodunu tercih etmelidir.
     *
     * @param StoreContext[] $stores
     * @return array<int|string, CrossBorderSummaryRow[]> vknTckn => rows
     */
    public function buildConsolidatedByVkn(array $stores, int $year): array
    {
        $groups = $this->buildConsolidatedGroupsByVkn($stores, $year);

        $consolidated = [];
        foreach ($groups as $group) {
            $scopeKey = $group['vkn_tckn'];
            $consolidated[$scopeKey] = $group['rows'];
        }

        return $consolidated;
    }

    /**
     * Ayni VKN/TCKN bazli konsolide raporu her zaman `string` kalan `"vkn:<VKN>"` dis anahtarlari
     * ve acik `vkn_tckn` (string) alaniyla dondurur. `strict_types=1` ortamlarda 64-bit PHP'nin
     * sayisal dizi anahtarini `int`'e cevirme riskini tamamen ortadan kaldirir.
     *
     * @param StoreContext[] $stores
     * @return array<string, array{vkn_tckn: string, rows: CrossBorderSummaryRow[]}>
     */
    public function buildConsolidatedGroupsByVkn(array $stores, int $year): array
    {
        $from = new \DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year));
        $to = new \DateTimeImmutable(sprintf('%04d-12-31 23:59:59', $year));

        /**
         * @var array<string, array{
         *   scope_key: string,
         *   buckets: array<string, array{country: string, payment: string, count: int, gross: float, refunded: float, net: float}>,
         *   seen_orders: array<string, bool>
         * }> $groupsByVkn
         */
        $groupsByVkn = [];

        foreach ($stores as $store) {
            if (!$store->active) {
                continue;
            }

            $vknRaw = trim($store->vknTckn);
            $scopeKey = $vknRaw !== '' ? $vknRaw : ('UNASSIGNED:' . $store->storeKey);
            $safeMapKey = 'vkn:' . $scopeKey;

            if (!isset($groupsByVkn[$safeMapKey])) {
                $groupsByVkn[$safeMapKey] = [
                    'scope_key' => $scopeKey,
                    'buckets' => [],
                    'seen_orders' => [],
                ];
            }

            $orders = $this->orderProvider->getOrders($store->storeKey, $from, $to);
            $this->accumulateIntoBuckets(
                $groupsByVkn[$safeMapKey]['buckets'],
                $orders,
                $store,
                $year,
                $groupsByVkn[$safeMapKey]['seen_orders']
            );
        }

        ksort($groupsByVkn, SORT_STRING);

        $result = [];
        foreach ($groupsByVkn as $safeMapKey => $group) {
            $scopeKey = (string) $group['scope_key'];
            $result[(string) $safeMapKey] = [
                'vkn_tckn' => $scopeKey,
                'rows' => $this->bucketsToRows($group['buckets'], $year, $scopeKey),
            ];
        }

        return $result;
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
        $seenOrders = [];
        $this->accumulateIntoBuckets($buckets, $orders, $store, $year, $seenOrders);

        return $this->bucketsToRows($buckets, $year, $scopeKey);
    }

    /**
     * @param array<string, array{country: string, payment: string, count: int, gross: float, refunded: float, net: float}> $buckets
     * @param OrderRecord[]                                                                                                 $orders
     * @param array<string, bool>                                                                                           $seenOrders
     */
    private function accumulateIntoBuckets(
        array &$buckets,
        array $orders,
        StoreContext $store,
        int $year,
        array &$seenOrders = [],
    ): void {
        foreach ($orders as $order) {
            if ($order->storeKey !== $store->storeKey) {
                continue;
            }

            // Ayni magaza + siparis ID kombinasyonu yinelenirse cift sayimi engelle
            $normalizedOrderId = trim($order->orderId);
            if ($normalizedOrderId !== '') {
                $dedupKey = 'order:' . $order->storeKey . '|' . $normalizedOrderId;
                if (isset($seenOrders[$dedupKey])) {
                    continue;
                }
                $seenOrders[$dedupKey] = true;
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
            $bucketKey = 'bucket:' . $country . '|' . $payment;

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
        ksort($buckets, SORT_STRING);
        $rows = [];

        foreach ($buckets as $bucket) {
            $rows[] = new CrossBorderSummaryRow(
                year: $year,
                scopeKey: (string) $scopeKey,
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
