<?php

declare(strict_types=1);

namespace Ebsis\Core\Config;

use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Models\ConfigSnapshot;

/**
 * Testler ve gecici calisma ortamlari icin bellek ici yapilandirma deposu.
 */
final class InMemoryConfigStorage implements ConfigStorageInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $values = [];

    /** @var array<string, ConfigSnapshot[]> */
    private array $snapshots = [];

    public function get(string $storeKey, string $key, mixed $default = null): mixed
    {
        return $this->values[$storeKey][$key] ?? $default;
    }

    public function set(string $storeKey, string $key, mixed $value): void
    {
        if (!isset($this->values[$storeKey])) {
            $this->values[$storeKey] = [];
        }

        $this->values[$storeKey][$key] = $value;
    }

    public function getLatestSnapshot(string $storeKey): ?ConfigSnapshot
    {
        $list = $this->snapshots[$storeKey] ?? [];
        if ($list === []) {
            return null;
        }

        return $list[count($list) - 1];
    }

    public function saveSnapshot(ConfigSnapshot $snapshot): void
    {
        if (!isset($this->snapshots[$snapshot->storeKey])) {
            $this->snapshots[$snapshot->storeKey] = [];
        }

        $this->snapshots[$snapshot->storeKey][] = $snapshot;
    }

    /**
     * @return ConfigSnapshot[]
     */
    public function getAllSnapshots(string $storeKey): array
    {
        return $this->snapshots[$storeKey] ?? [];
    }
}
