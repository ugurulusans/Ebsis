<?php

declare(strict_types=1);

namespace Ebsis\Core\Contracts;

use Ebsis\Core\Models\StoreContext;

interface StoreRepositoryInterface
{
    /**
     * @return StoreContext[]
     */
    public function getStores(): array;

    public function getStore(string $storeKey): ?StoreContext;

    /**
     * @return StoreContext[]
     */
    public function getActiveStores(): array;
}
