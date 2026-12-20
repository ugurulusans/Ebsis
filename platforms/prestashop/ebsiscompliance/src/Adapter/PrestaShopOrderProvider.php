<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Adapter;

use Configuration;
use DateTimeImmutable;
use Db;
use Ebsis\Core\Contracts\OrderProviderInterface;
use Ebsis\Core\Models\OrderRecord;
use Ebsis\PrestaShop\Support\ShopKey;

/**
 * Reads shop orders and subtracts OrderSlip refunds and cancelled orders.
 */
final class PrestaShopOrderProvider implements OrderProviderInterface
{
    public function getOrders(string $storeKey, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $shopId = ShopKey::toShopId($storeKey);
        $fromSql = pSQL($from->format('Y-m-d H:i:s'));
        $toSql = pSQL($to->format('Y-m-d H:i:s'));
        $cancelledState = (int) Configuration::get('PS_OS_CANCELED');

        $sql = 'SELECT o.`id_order`, o.`reference`, o.`id_shop`, o.`id_currency`, o.`payment`, o.`module`,
                       o.`total_paid_tax_incl`, o.`total_shipping_tax_incl`, o.`date_add`, o.`current_state`,
                       o.`valid`, c.`iso_code` AS country_iso, cur.`iso_code` AS currency_iso,
                       osl.`name` AS state_name
                FROM `' . _DB_PREFIX_ . 'orders` o
                LEFT JOIN `' . _DB_PREFIX_ . 'address` a ON a.`id_address` = o.`id_address_delivery`
                LEFT JOIN `' . _DB_PREFIX_ . 'country` c ON c.`id_country` = a.`id_country`
                LEFT JOIN `' . _DB_PREFIX_ . 'currency` cur ON cur.`id_currency` = o.`id_currency`
                LEFT JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl
                    ON osl.`id_order_state` = o.`current_state`
                    AND osl.`id_lang` = ' . (int) Configuration::get('PS_LANG_DEFAULT') . '
                WHERE o.`id_shop` = ' . (int) $shopId . '
                  AND o.`date_add` >= \'' . $fromSql . '\'
                  AND o.`date_add` <= \'' . $toSql . '\'
                ORDER BY o.`date_add` ASC';

        $rows = Db::getInstance()->executeS($sql);
        if (!is_array($rows)) {
            return [];
        }

        $refunds = $this->refundsByOrder($shopId, $fromSql, $toSql);
        $records = [];

        foreach ($rows as $row) {
            $orderId = (int) $row['id_order'];
            $gross = (float) $row['total_paid_tax_incl'];
            $refunded = (float) ($refunds[$orderId] ?? 0.0);
            $cancelled = ((int) $row['current_state'] === $cancelledState) || ((int) $row['valid'] === 0 && $refunded <= 0.0);

            $country = strtoupper((string) ($row['country_iso'] ?: 'TR'));
            $payment = (string) ($row['module'] ?: $row['payment']);
            $currency = strtoupper((string) ($row['currency_iso'] ?: 'TRY'));
            $orderedAt = new DateTimeImmutable((string) $row['date_add']);
            $status = OrderRecord::STATUS_COMPLETED;
            if ($cancelled) {
                $status = OrderRecord::STATUS_CANCELLED;
            } elseif ($refunded > 0.0 && $refunded + 0.00001 >= $gross) {
                $status = OrderRecord::STATUS_REFUNDED;
            } elseif ($refunded > 0.0) {
                $status = OrderRecord::STATUS_PARTIALLY_REFUNDED;
            }

            $records[] = new OrderRecord(
                orderId: (string) $orderId,
                storeKey: $storeKey,
                orderDate: $orderedAt,
                destinationCountryCode: $country,
                paymentMethodCode: $payment !== '' ? $payment : 'OTHER',
                currencyCode: $currency,
                grossAmount: $gross,
                refundedAmount: $refunded,
                status: $status,
                originCountryCode: 'TR',
                carrierCode: null,
            );
        }

        return $records;
    }

    /**
     * @return array<int, float>
     */
    private function refundsByOrder(int $shopId, string $fromSql, string $toSql): array
    {
        $sql = 'SELECT os.`id_order`,
                       SUM(os.`total_products_tax_incl` + os.`total_shipping_tax_incl`) AS refunded
                FROM `' . _DB_PREFIX_ . 'order_slip` os
                INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.`id_order` = os.`id_order`
                WHERE o.`id_shop` = ' . (int) $shopId . '
                  AND os.`date_add` >= \'' . $fromSql . '\'
                  AND os.`date_add` <= \'' . $toSql . '\'
                GROUP BY os.`id_order`';

        $rows = Db::getInstance()->executeS($sql);
        $map = [];
        if (!is_array($rows)) {
            return $map;
        }

        foreach ($rows as $row) {
            $map[(int) $row['id_order']] = (float) $row['refunded'];
        }

        return $map;
    }
}
