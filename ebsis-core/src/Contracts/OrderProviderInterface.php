<?php

declare(strict_types=1);

namespace Ebsis\Core\Contracts;

use Ebsis\Core\Models\OrderRecord;

interface OrderProviderInterface
{
    /**
     * @return OrderRecord[]
     */
    public function getOrders(string $storeKey, \DateTimeImmutable $from, \DateTimeImmutable $to): array;
}
