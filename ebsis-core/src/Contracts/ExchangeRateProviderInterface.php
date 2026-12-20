<?php

declare(strict_types=1);

namespace Ebsis\Core\Contracts;

interface ExchangeRateProviderInterface
{
    public function convertToTry(float $amount, string $currencyCode, \DateTimeImmutable $date): float;

    public function getRate(string $currencyCode, \DateTimeImmutable $date): float;
}
