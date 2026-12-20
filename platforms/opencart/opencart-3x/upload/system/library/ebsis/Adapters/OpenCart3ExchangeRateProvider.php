<?php

declare(strict_types=1);

namespace Ebsis\OpenCart3\Adapters;

use Ebsis\Core\Contracts\ExchangeRateProviderInterface;

/**
 * OpenCart 3.x exchange rate provider backed by `{DB_PREFIX}currency` and optional manual TCMB overrides.
 */
final class OpenCart3ExchangeRateProvider implements ExchangeRateProviderInterface
{
    private object $db;
    private string $prefix;

    /** @var array<string, float> Currency code (UPPER) => TRY per 1 unit */
    private array $manualOverrides;

    /** @var array<string, float>|null Cached OpenCart currency table values */
    private ?array $currencyValues = null;

    /**
     * @param array<string, float|int|string> $manualOverrides
     */
    public function __construct(object $db, string $prefix = DB_PREFIX, array $manualOverrides = [])
    {
        $this->db = $db;
        $this->prefix = $prefix;
        $this->manualOverrides = [];

        foreach ($manualOverrides as $code => $rate) {
            $rateFloat = (float) $rate;
            if ($rateFloat > 0.0) {
                $this->manualOverrides[strtoupper(trim((string) $code))] = $rateFloat;
            }
        }
    }

    public function convertToTry(float $amount, string $currencyCode, \DateTimeImmutable $date): float
    {
        $rate = $this->getRate($currencyCode, $date);
        return round($amount * $rate, 2);
    }

    public function getRate(string $currencyCode, \DateTimeImmutable $date): float
    {
        $code = strtoupper(trim($currencyCode));
        if ($code === 'TRY' || $code === 'TL') {
            return 1.0;
        }

        // Check date-specific override first (e.g. "USD:2025-12-31"), then currency-level override ("USD")
        $datedKey = $code . ':' . $date->format('Y-m-d');
        if (isset($this->manualOverrides[$datedKey]) && $this->manualOverrides[$datedKey] > 0.0) {
            return $this->manualOverrides[$datedKey];
        }
        if (isset($this->manualOverrides[$code]) && $this->manualOverrides[$code] > 0.0) {
            return $this->manualOverrides[$code];
        }

        $values = $this->loadCurrencyTable();
        if (!isset($values[$code]) || $values[$code] <= 0.0) {
            throw new \RuntimeException(sprintf('OpenCart currency "%s" is missing or has a non-positive rate.', $code));
        }

        if (!isset($values['TRY']) || $values['TRY'] <= 0.0) {
            throw new \RuntimeException('OpenCart currency "TRY" is missing or has a non-positive rate; cannot convert to TRY.');
        }

        // In OpenCart, `currency.value` is units of that currency per 1 unit of store base currency.
        // Therefore 1 unit of $code = (TRY.value / $code.value) TRY.
        return $values['TRY'] / $values[$code];
    }

    /**
     * @return array<string, float>
     */
    private function loadCurrencyTable(): array
    {
        if ($this->currencyValues !== null) {
            return $this->currencyValues;
        }

        $query = $this->db->query("SELECT `code`, `value` FROM `{$this->prefix}currency`");
        $map = [];

        foreach ($query->rows as $row) {
            $code = strtoupper(trim((string) $row['code']));
            $val = (float) $row['value'];
            if ($code !== '' && $val > 0.0) {
                $map[$code] = $val;
            }
        }

        $this->currencyValues = $map;
        return $map;
    }
}
