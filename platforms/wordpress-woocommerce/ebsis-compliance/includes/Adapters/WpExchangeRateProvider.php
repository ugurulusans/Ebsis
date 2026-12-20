<?php
namespace Ebsis\Woo\Adapters;

final class WpExchangeRateProvider implements \Ebsis\Core\Contracts\ExchangeRateProviderInterface
{
    public function convertToTry(float $amount, string $currencyCode, \DateTimeImmutable $date): float
    {
        return round($amount * $this->getRate($currencyCode,$date),2);
    }

    public function getRate(string $currencyCode, \DateTimeImmutable $date): float
    {
        $code = strtoupper($currencyCode);
        if ($code === 'TRY') return 1;
        $rate = apply_filters('ebsis_exchange_rate',null,$code,$date);
        if (!is_numeric($rate) || !is_finite((float)$rate) || $rate <= 0) {
            throw new \RuntimeException("Geçerli TRY kuru bulunamadı: $code");
        }
        return (float)$rate;
    }
}
