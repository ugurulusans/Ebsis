<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Adapter;

if (!interface_exists(\Ebsis\Core\Contracts\ConfigStorageInterface::class, false)) {
    return;
}

use Configuration;
use DateTimeImmutable;
use Db;
use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Models\ConfigSnapshot;
use Ebsis\PrestaShop\Support\ShopKey;

/**
 * Shop/group aware Configuration storage plus DB snapshots.
 * Accepts storeKey `__global__` for TemplateRegistry and MigrationRunner.
 */
final class PrestaShopConfigStorage implements ConfigStorageInterface
{
    public function get(string $storeKey, string $key, mixed $default = null): mixed
    {
        $configKey = $this->configKey($key);

        if (ShopKey::isGlobal($storeKey)) {
            $value = Configuration::getGlobalValue($configKey);
        } else {
            $scope = ShopKey::storageScope($storeKey);
            $value = Configuration::get(
                $configKey,
                null,
                $scope['id_shop_group'],
                $scope['id_shop']
            );
        }

        if ($value === false || $value === null || $value === '') {
            return $default;
        }

        $decoded = json_decode((string) $value, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        return $value;
    }

    public function set(string $storeKey, string $key, mixed $value): void
    {
        $configKey = $this->configKey($key);
        $stored = $value === null
            ? ''
            : (is_array($value) || is_object($value)
                ? json_encode($value, JSON_UNESCAPED_UNICODE)
                : (string) $value);

        if (ShopKey::isGlobal($storeKey)) {
            Configuration::updateGlobalValue($configKey, $stored);

            return;
        }

        $scope = ShopKey::storageScope($storeKey);
        Configuration::updateValue(
            $configKey,
            $stored,
            false,
            $scope['id_shop_group'],
            $scope['id_shop']
        );
    }

    public function getLatestSnapshot(string $storeKey): ?ConfigSnapshot
    {
        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'ebsis_config_snapshot`
             WHERE `store_key` = \'' . pSQL($storeKey) . '\'
             ORDER BY `captured_at` DESC, `id_ebsis_config_snapshot` DESC'
        );

        if (!is_array($row) || $row === []) {
            return null;
        }

        return $this->rowToSnapshot($row);
    }

    public function saveSnapshot(ConfigSnapshot $snapshot): void
    {
        $storeKey = (string) $snapshot->storeKey;
        if ($storeKey === '') {
            throw new \InvalidArgumentException('ConfigSnapshot is missing storeKey.');
        }

        $scope = ShopKey::storageScope($storeKey);
        $capturedAt = $snapshot->capturedAt->format('Y-m-d H:i:s');
        $payload = $snapshot->toArray();

        Db::getInstance()->insert('ebsis_config_snapshot', [
            'id_shop' => (int) ($scope['id_shop'] ?? 0),
            'id_shop_group' => (int) ($scope['id_shop_group'] ?? 0),
            'store_key' => pSQL($storeKey),
            'payload' => pSQL(json_encode($payload, JSON_UNESCAPED_UNICODE), true),
            'captured_at' => pSQL($capturedAt),
        ]);
    }

    public function getAllSnapshots(string $storeKey): array
    {
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'ebsis_config_snapshot`
             WHERE `store_key` = \'' . pSQL($storeKey) . '\'
             ORDER BY `captured_at` ASC, `id_ebsis_config_snapshot` ASC'
        );

        if (!is_array($rows)) {
            return [];
        }

        $snapshots = [];
        foreach ($rows as $row) {
            $snapshots[] = $this->rowToSnapshot($row);
        }

        return $snapshots;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowToSnapshot(array $row): ConfigSnapshot
    {
        $payload = json_decode((string) $row['payload'], true);
        if (!is_array($payload)) {
            $payload = [];
        }

        $data = array_merge($payload, [
            'storeKey' => (string) $row['store_key'],
            'store_key' => (string) $row['store_key'],
            'capturedAt' => (string) $row['captured_at'],
            'captured_at' => (string) $row['captured_at'],
            'idShop' => (int) $row['id_shop'],
            'id_shop' => (int) $row['id_shop'],
            'idShopGroup' => (int) $row['id_shop_group'],
            'id_shop_group' => (int) $row['id_shop_group'],
        ]);

        return ConfigSnapshot::fromArray($data);
    }

    private function configKey(string $key): string
    {
        $normalized = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '_', $key) ?? $key);
        if (str_starts_with($normalized, 'EBSIS_')) {
            return $normalized;
        }

        return 'EBSIS_' . $normalized;
    }
}
