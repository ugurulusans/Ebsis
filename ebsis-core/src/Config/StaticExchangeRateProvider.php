<?php

declare(strict_types=1);

namespace Ebsis\Core\Config;

use Ebsis\Core\Contracts\ExchangeRateProviderInterface;
use Ebsis\Core\Support\MoneyHelper;

/**
 * Yapilandirilabilir sabit/fallback doviz kuru saglayicisi (TRY = 1.0).
 * Platform adaptorleri bunu TCMB veya kendi kur tablosuyla degistirebilir.
 */
final class StaticExchangeRateProvider implements ExchangeRateProviderInterface
{
    /** @var array<string, float> */
    private array $ratesToTry;

    /**
     * @param array<string, float> $ratesToTry Ornek: ['USD' => 36.50, 'EUR' => 39.20]
     */
    public function __construct(array $ratesToTry = [])
    {
        $normalized = ['TRY' => 1.0];
        foreach ($ratesToTry as $code => $rate) {
            $normalized[strtoupper(trim($code))] = (float) $rate;
        }
        $this->ratesToTry = $normalized;
    }

    public function getRate(string $currencyCode, \DateTimeImmutable $date): float
    {
        $upper = strtoupper(trim($currencyCode));
        if ($upper === 'TRY' || $upper === 'TL') {
            return 1.0;
        }

        if (!isset($this->ratesToTry[$upper]) || $this->ratesToTry[$upper] <= 0.0) {
            throw new \RuntimeException(
                sprintf('"%s" para birimi icin TRY cevrim kuru bulunamadi (%s).', $upper, $date->format('Y-m-d'))
            );
        }

        return $this->ratesToTry[$upper];
    }

    public function convertToTry(float $amount, string $currencyCode, \DateTimeImmutable $date): float
    {
        $rate = $this->getRate($currencyCode, $date);

        return MoneyHelper::roundCurrency($amount * $rate);
    }
}
