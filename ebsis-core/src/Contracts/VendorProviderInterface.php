<?php

declare(strict_types=1);

namespace Ebsis\Core\Contracts;

use Ebsis\Core\Models\VendorSummaryRecord;

interface VendorProviderInterface
{
    /**
     * @return VendorSummaryRecord[]
     */
    public function getVendors(string $storeKey, \DateTimeImmutable $from, \DateTimeImmutable $to): array;
}
