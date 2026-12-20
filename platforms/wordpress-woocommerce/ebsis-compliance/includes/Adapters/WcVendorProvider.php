<?php
namespace Ebsis\Woo\Adapters;

final class WcVendorProvider implements \Ebsis\Core\Contracts\VendorProviderInterface
{
    public function getVendors(string $storeKey, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return WpStoreRepository::within($storeKey, static function () use ($storeKey,$from,$to) {
            $rows = apply_filters('ebsis_vendors',null,$storeKey,$from,$to);
            if (!is_array($rows)) throw new \RuntimeException('Satıcı bağlayıcısı gerekli.');
            foreach ($rows as $row) {
                if (!$row instanceof \Ebsis\Core\Models\VendorSummaryRecord) {
                    throw new \UnexpectedValueException('Satıcı kaydı geçersiz.');
                }
            }
            return $rows;
        });
    }
}
