<?php
namespace Ebsis\Woo\Adapters;

use Ebsis\Core\Models\OrderRecord;

final class WcOrderProvider implements \Ebsis\Core\Contracts\OrderProviderInterface
{
    public function __construct(private readonly bool $siteCalendar = false) {}

    public function getOrders(string $storeKey, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return WpStoreRepository::within($storeKey,function ($slug) use ($storeKey,$from,$to) {
            // The core annual builder supplies wall-clock year boundaries in PHP's default zone.
            if ($this->siteCalendar) {
                $from = new \DateTimeImmutable($from->format('Y-m-d H:i:s'),wp_timezone());
                $to = new \DateTimeImmutable($to->format('Y-m-d H:i:s'),wp_timezone());
            }
            $rows = [];
            $origin = strtoupper(trim(wc_get_base_location()['country'] ?? '')) ?: 'TR';
            $shipping = get_option('ebsis_config',[])[$slug]['settings']['shipping'] ?? '';
            $carriers = WpStoreRepository::mappings($shipping);
            $page = 1;
            do {
                $batch = wc_get_orders([
                    'type'=>'shop_order','limit'=>100,'page'=>$page++,'paginate'=>true,
                    'orderby'=>'ID','order'=>'ASC','status'=>['processing','completed','cancelled','refunded'],
                    'date_created'=>$from->getTimestamp().'...'.$to->getTimestamp()
                ]);
                foreach ($batch->orders as $order) {
                    $profile = $order->get_meta('_ebsis_profile') ?: 'default';
                    if (apply_filters('ebsis_order_profile',$profile,$order) !== $slug) continue;
                    $refund = (float)$order->get_total_refunded();
                    $status = match (true) {
                        $order->has_status('cancelled') => OrderRecord::STATUS_CANCELLED,
                        $order->has_status('refunded') => OrderRecord::STATUS_REFUNDED,
                        $refund > 0 => OrderRecord::STATUS_PARTIALLY_REFUNDED,
                        default => OrderRecord::STATUS_COMPLETED
                    };
                    $created = $order->get_date_created() ?? $order->get_date_paid();
                    if (!$created) continue;
                    $carrier = $order->get_meta('_ebsis_carrier_code') ?: $order->get_meta('_carrier_code');
                    foreach ($order->get_shipping_methods() as $method) {
                        if ($carrier) break;
                        $carrier = $method->get_meta('carrier_code') ?: $method->get_method_id();
                    }
                    $carrier = is_string($carrier) ? trim($carrier) : '';
                    $rows[] = new OrderRecord(
                        (string)$order->get_id(),$storeKey,\DateTimeImmutable::createFromInterface($created)->setTimezone(wp_timezone()),
                        $order->get_shipping_country() ?: $order->get_billing_country(),
                        apply_filters('ebsis_payment_code',$order->get_payment_method(),$order),
                        $order->get_currency(),(float)$order->get_total(),$refund,$status,$origin,
                        $carrier === '' ? null : ($carriers[$carrier] ?? $carrier)
                    );
                }
            } while ($page <= $batch->max_num_pages);
            return $rows;
        });
    }
}
