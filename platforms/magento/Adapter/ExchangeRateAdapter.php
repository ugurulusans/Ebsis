<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Adapter;

use DateTimeImmutable;
use Ebsis\Core\Contracts\ExchangeRateProviderInterface;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Resolves currency-to-TRY exchange rates via Magento Directory Currency Rates
 * (`directory_currency_rate`) with a configurable JSON fallback map.
 */
class ExchangeRateAdapter implements ExchangeRateProviderInterface
{
    private const TARGET_CURRENCY = 'TRY';
    private const TRY_CODES = ['TRY', 'TL'];

    /** @var array<string, float> */
    private array $rateCache = [];

    public function __construct(
        private readonly CurrencyFactory $currencyFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    public function convertToTry(float $amount, string $currencyCode, DateTimeImmutable $date): float
    {
        $normalizedCode = $this->normalizeCurrencyCode($currencyCode);
        if (in_array($normalizedCode, self::TRY_CODES, true)) {
            return round($amount, 2);
        }

        $rate = $this->getRate($normalizedCode, $date);
        return round($amount * $rate, 2);
    }

    public function getRate(string $currencyCode, DateTimeImmutable $date): float
    {
        $normalizedCode = $this->normalizeCurrencyCode($currencyCode);
        if (in_array($normalizedCode, self::TRY_CODES, true)) {
            return 1.0;
        }

        $cacheKey = $normalizedCode . ':' . $date->format('Y-m-d');
        if (isset($this->rateCache[$cacheKey])) {
            return $this->rateCache[$cacheKey];
        }

        $rate = $this->resolveMagentoCurrencyRate($normalizedCode);
        if ($rate !== null && $rate > 0.0) {
            $this->rateCache[$cacheKey] = $rate;
            return $rate;
        }

        $fallbackRate = $this->resolveFallbackRate($normalizedCode);
        if ($fallbackRate !== null && $fallbackRate > 0.0) {
            $this->logger->warning(
                sprintf(
                    'Ebsis_Compliance: Using fallback TRY rate (%F) for %s on %s. Configure Magento Stores > Currency > Currency Rates for live rates.',
                    $fallbackRate,
                    $normalizedCode,
                    $date->format('Y-m-d')
                )
            );
            $this->rateCache[$cacheKey] = $fallbackRate;
            return $fallbackRate;
        }

        throw new \RuntimeException(
            sprintf(
                'Unable to resolve exchange rate from %s to TRY for date %s.',
                $normalizedCode,
                $date->format('Y-m-d')
            )
        );
    }

    private function normalizeCurrencyCode(string $currencyCode): string
    {
        $normalized = strtoupper(trim($currencyCode));
        if ($normalized === '') {
            $this->logger->warning(
                'Ebsis_Compliance: Empty currency code passed to ExchangeRateAdapter. Refusing silent 1.0 conversion.'
            );
            throw new \InvalidArgumentException(
                'Para birimi kodu boş olamaz. TRY dönüşümü için geçerli bir ISO para birimi kodu (ör. TRY, USD, EUR) gereklidir.'
            );
        }

        return $normalized;
    }

    private function resolveMagentoCurrencyRate(string $currencyCode): ?float
    {
        try {
            // 1. Direct rate: currencyCode -> TRY
            $sourceCurrency = $this->currencyFactory->create()->load($currencyCode);
            $directRate = $sourceCurrency->getAnyRate(self::TARGET_CURRENCY);
            if (is_numeric($directRate) && (float) $directRate > 0.0) {
                return (float) $directRate;
            }

            // 2. Inverse rate: 1 / (TRY -> currencyCode)
            $tryCurrency = $this->currencyFactory->create()->load(self::TARGET_CURRENCY);
            $inverseRate = $tryCurrency->getAnyRate($currencyCode);
            if (is_numeric($inverseRate) && (float) $inverseRate > 0.0) {
                return 1.0 / (float) $inverseRate;
            }

            // 3. Cross rate through Magento base currency (base -> currencyCode and base -> TRY)
            $baseCode = strtoupper((string) $this->storeManager->getStore()->getBaseCurrencyCode());
            if ($baseCode !== '' && $baseCode !== $currencyCode && $baseCode !== self::TARGET_CURRENCY) {
                $baseCurrency = $this->currencyFactory->create()->load($baseCode);
                $baseToSource = $baseCurrency->getAnyRate($currencyCode);
                $baseToTry = $baseCurrency->getAnyRate(self::TARGET_CURRENCY);

                if (
                    is_numeric($baseToSource) && (float) $baseToSource > 0.0
                    && is_numeric($baseToTry) && (float) $baseToTry > 0.0
                ) {
                    return (float) $baseToTry / (float) $baseToSource;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->debug(
                sprintf(
                    'Ebsis_Compliance: Magento currency lookup error for %s: %s',
                    $currencyCode,
                    $e->getMessage()
                )
            );
        }

        return null;
    }

    private function resolveFallbackRate(string $currencyCode): ?float
    {
        $rawJson = (string) ($this->scopeConfig->getValue(
            'ebsis_compliance/reporting/fallback_try_rates_json',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        ) ?? '');

        if ($rawJson === '') {
            return null;
        }

        $rates = json_decode($rawJson, true);
        if (!is_array($rates)) {
            return null;
        }

        foreach ($rates as $code => $value) {
            if (strtoupper((string) $code) === $currencyCode && is_numeric($value) && (float) $value > 0.0) {
                return (float) $value;
            }
        }

        return null;
    }
}
