<?php

declare(strict_types=1);

namespace Ebsis\Core\Contracts;

use Ebsis\Core\Models\ConfigSnapshot;

interface ConfigStorageInterface
{
    public function get(string $storeKey, string $key, mixed $default = null): mixed;

    public function set(string $storeKey, string $key, mixed $value): void;

    public function getLatestSnapshot(string $storeKey): ?ConfigSnapshot;

    public function saveSnapshot(ConfigSnapshot $snapshot): void;

    /**
     * @return ConfigSnapshot[]
     */
    public function getAllSnapshots(string $storeKey): array;
}
