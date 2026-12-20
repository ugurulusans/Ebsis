<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Adapter;

if (!interface_exists(\Ebsis\Core\Contracts\ExchangeRateProviderInterface::class, false)) {
    return;
}

use Currency;
use DateTimeImmutable;
use Ebsis\Core\Contracts\ExchangeRateProviderInterface;

/**
 * Converts amounts to TRY using PrestaShop currency conversion rates.
 * PrestaShop stores the current rate versus the default currency; historical
 * daily rates are not kept, so the date argument is accepted for the contract
 * and the current shop rate is used.
 */
final class PrestaShopExchangeRateProvider implements ExchangeRateProviderInterface
{
    public function convertToTry(float $amount, string $currencyCode, DateTimeImmutable $date): float
    {
        return round($amount * $this->getRate($currencyCode, $date), 2);
    }

    public function getRate(string $currencyCode, DateTimeImmutable $date): float
    {
        $code = strtoupper($currencyCode);
        if ($code === 'TRY' || $code === 'TL') {
            return 1.0;
        }

        $fromId = (int) Currency::getIdByIsoCode($code);
        $tryId = (int) Currency::getIdByIsoCode('TRY');
        if ($fromId <= 0) {
            throw new \RuntimeException('Unknown currency: ' . $code);
        }
        if ($tryId <= 0) {
            throw new \RuntimeException('TRY currency is not installed in this PrestaShop shop.');
        }

        $from = Currency::getCurrencyInstance($fromId);
        $try = Currency::getCurrencyInstance($tryId);
        $fromRate = (float) $from->conversion_rate;
        $tryRate = (float) $try->conversion_rate;

        if ($fromRate <= 0.0 || $tryRate <= 0.0) {
            throw new \RuntimeException('Invalid PrestaShop conversion rate for ' . $code);
        }

        // conversion_rate: units of this currency per 1 unit of the default currency.
        // amount_default = amount / fromRate; amount_try = amount_default * tryRate.
        return $tryRate / $fromRate;
    }
}
