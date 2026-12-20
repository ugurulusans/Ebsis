<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Adapter;

use DateTimeImmutable;
use DateTimeZone;
use Ebsis\Core\Contracts\OrderProviderInterface;
use Ebsis\Core\Models\OrderRecord;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;

/**
 * Queries Magento Sales orders via Service Contracts (OrderRepositoryInterface + SearchCriteriaBuilder)
 * and maps canceled, fully refunded, partially refunded, and completed orders into PII-free OrderRecord DTOs.
 */
class OrderRepositoryAdapter implements OrderProviderInterface
{
    private const PAGE_SIZE = 250;

    /**
     * Maps common Magento payment method codes to ebsis-core payment_methods.json categories.
     */
    private const PAYMENT_CATEGORY_MAP = [
        'banktransfer' => 'BANK_TRANSFER',
        'checkmo' => 'BANK_TRANSFER',
        'purchaseorder' => 'BANK_TRANSFER',
        'cashondelivery' => 'CASH_ON_DELIVERY',
        'paypal_express' => 'INTERNATIONAL_WALLET',
        'paypal_standard' => 'INTERNATIONAL_WALLET',
        'stripe_payments' => 'INTERNATIONAL_WALLET',
        'applepay' => 'INTERNATIONAL_WALLET',
        'googlepay' => 'INTERNATIONAL_WALLET',
        'iyzico' => 'PAYMENT_INSTITUTION',
        'paytr' => 'PAYMENT_INSTITUTION',
        'param' => 'PAYMENT_INSTITUTION',
        'sipay' => 'PAYMENT_INSTITUTION',
        'paratika' => 'PAYMENT_INSTITUTION',
        'hepsipay' => 'PAYMENT_INSTITUTION',
        'garantipay' => 'CREDIT_CARD',
        'braintree' => 'CREDIT_CARD',
        'adyen_cc' => 'CREDIT_CARD',
        'authorizenet_acceptjs' => 'CREDIT_CARD',
        'free' => 'OTHER',
    ];

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly SortOrderBuilder $sortOrderBuilder,
        private readonly StoreContextResolver $storeContextResolver,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * @return OrderRecord[]
     */
    public function getOrders(string $storeKey, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $scope = $this->storeContextResolver->resolveScope($storeKey);
        if ($scope['storeIds'] === []) {
            return [];
        }

        $includeCanceled = $this->scopeConfig->isSetFlag(
            'ebsis_compliance/reporting/include_canceled_orders',
            $scope['scopeType'],
            $scope['scopeId']
        );
        $deductRefunds = $this->scopeConfig->isSetFlag(
            'ebsis_compliance/reporting/include_refunded_orders',
            $scope['scopeType'],
            $scope['scopeId']
        );
        $originCountry = strtoupper((string) (
            $this->scopeConfig->getValue(
                'ebsis_compliance/general/origin_country',
                $scope['scopeType'],
                $scope['scopeId']
            ) ?: 'TR'
        ));

        $utcFrom = $from->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $utcTo = $to->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        $records = [];
        $currentPage = 1;

        do {
            $sortOrder = $this->sortOrderBuilder
                ->setField(OrderInterface::CREATED_AT)
                ->setAscendingDirection()
                ->create();

            $searchCriteria = $this->searchCriteriaBuilder
                ->addFilter(OrderInterface::STORE_ID, $scope['storeIds'], 'in')
                ->addFilter(OrderInterface::CREATED_AT, $utcFrom, 'gteq')
                ->addFilter(OrderInterface::CREATED_AT, $utcTo, 'lteq')
                ->addSortOrder($sortOrder)
                ->setPageSize(self::PAGE_SIZE)
                ->setCurrentPage($currentPage)
                ->create();

            $searchResult = $this->orderRepository->getList($searchCriteria);
            $items = $searchResult->getItems();

            foreach ($items as $order) {
                $record = $this->mapOrderToRecord(
                    $order,
                    $scope['storeKey'],
                    $originCountry,
                    $includeCanceled,
                    $deductRefunds
                );
                if ($record !== null) {
                    $records[] = $record;
                }
            }

            $totalCount = $searchResult->getTotalCount();
            $fetchedSoFar = $currentPage * self::PAGE_SIZE;
            $currentPage++;
        } while ($items !== [] && $fetchedSoFar < $totalCount);

        return $records;
    }

    private function mapOrderToRecord(
        OrderInterface $order,
        string $storeKey,
        string $originCountry,
        bool $includeCanceled,
        bool $deductRefunds
    ): ?OrderRecord {
        $state = strtolower((string) $order->getState());
        $status = strtolower((string) $order->getStatus());
        $currencyCode = strtoupper((string) ($order->getOrderCurrencyCode() ?: $order->getBaseCurrencyCode() ?: 'TRY'));

        $grossAmount = round((float) $order->getGrandTotal(), 2);
        $refundedAmount = round((float) $order->getTotalRefunded(), 2);
        $canceledAmount = round((float) $order->getTotalCanceled(), 2);

        $isCanceled = $state === Order::STATE_CANCELED
            || $status === 'canceled'
            || ($grossAmount > 0.0 && $canceledAmount >= ($grossAmount - 0.01));

        $isFullRefund = !$isCanceled && (
            ($grossAmount > 0.0 && $refundedAmount >= ($grossAmount - 0.01))
            || ($state === Order::STATE_CLOSED && $refundedAmount > 0.0 && $refundedAmount >= ($grossAmount - 0.01))
        );

        $isPartialRefund = !$isCanceled && !$isFullRefund && $refundedAmount > 0.0;

        if ($isCanceled && !$includeCanceled) {
            return null;
        }

        $recordStatus = OrderRecord::STATUS_COMPLETED;
        if ($isCanceled) {
            $recordStatus = OrderRecord::STATUS_CANCELLED;
        } elseif ($isFullRefund) {
            $recordStatus = OrderRecord::STATUS_REFUNDED;
        } elseif ($isPartialRefund) {
            $recordStatus = OrderRecord::STATUS_PARTIALLY_REFUNDED;
        }

        $effectiveRefunded = $deductRefunds ? $refundedAmount : 0.0;

        $createdAtRaw = (string) ($order->getCreatedAt() ?: 'now');
        try {
            $orderDate = new DateTimeImmutable($createdAtRaw, new DateTimeZone('UTC'));
        } catch (\Throwable) {
            $orderDate = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }

        $destinationCountry = $this->resolveDestinationCountry($order, $originCountry);
        $paymentCode = $this->resolvePaymentMethodCode($order);
        $paymentMethodCode = $this->normalizePaymentMethod($paymentCode);
        $carrierCode = $this->resolveCarrierCode($order);

        return new OrderRecord(
            orderId: (string) ($order->getIncrementId() ?: $order->getEntityId()),
            storeKey: $storeKey,
            orderDate: $orderDate,
            destinationCountryCode: $destinationCountry,
            paymentMethodCode: $paymentMethodCode,
            currencyCode: $currencyCode,
            grossAmount: $grossAmount,
            refundedAmount: $effectiveRefunded,
            status: $recordStatus,
            originCountryCode: $originCountry,
            carrierCode: $carrierCode
        );
    }

    private function resolveDestinationCountry(OrderInterface $order, string $fallbackCountry): string
    {
        if ($order instanceof Order) {
            $shippingAddress = $order->getShippingAddress();
            if ($shippingAddress !== null && $shippingAddress->getCountryId()) {
                return strtoupper((string) $shippingAddress->getCountryId());
            }
        }

        $billingAddress = $order->getBillingAddress();
        if ($billingAddress !== null && $billingAddress->getCountryId()) {
            return strtoupper((string) $billingAddress->getCountryId());
        }

        return $fallbackCountry;
    }

    private function resolvePaymentMethodCode(OrderInterface $order): string
    {
        $payment = $order->getPayment();
        if ($payment === null) {
            return 'other';
        }

        return strtolower((string) ($payment->getMethod() ?: 'other'));
    }

    private function normalizePaymentMethod(string $rawCode): string
    {
        if (isset(self::PAYMENT_CATEGORY_MAP[$rawCode])) {
            return self::PAYMENT_CATEGORY_MAP[$rawCode];
        }

        if (str_contains($rawCode, 'card') || str_contains($rawCode, 'cc') || str_contains($rawCode, 'pos')) {
            return 'CREDIT_CARD';
        }
        if (str_contains($rawCode, 'bank') || str_contains($rawCode, 'wire') || str_contains($rawCode, 'eft') || str_contains($rawCode, 'havale')) {
            return 'BANK_TRANSFER';
        }
        if (str_contains($rawCode, 'cod') || str_contains($rawCode, 'cash')) {
            return 'CASH_ON_DELIVERY';
        }
        if (str_contains($rawCode, 'paypal') || str_contains($rawCode, 'stripe') || str_contains($rawCode, 'wallet')) {
            return 'INTERNATIONAL_WALLET';
        }

        return 'OTHER';
    }

    private function resolveCarrierCode(OrderInterface $order): ?string
    {
        $shippingMethod = trim((string) ($order->getShippingMethod() ?? ''));
        if ($shippingMethod === '') {
            return null;
        }

        $parts = explode('_', $shippingMethod, 2);
        return strtoupper($parts[0]);
    }
}
