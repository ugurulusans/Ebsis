<?php

declare(strict_types=1);

namespace Ebsis\OpenCart3\Adapters;

use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Models\ConfigSnapshot;

/**
 * OpenCart 3.x per-store configuration and compliance snapshot storage.
 *
 * Key/value settings live in `{DB_PREFIX}setting` scoped by `store_id`.
 * Global scope (`__global__`) is strictly isolated from default store `store_id = 0`
 * using `store_id = -1` and dedicated code/key prefix `module_ebsis_compliance_global`.
 * Snapshots live in `{DB_PREFIX}ebsis_snapshot` (scoped by `store_id`).
 */
final class OpenCart3ConfigStorage implements ConfigStorageInterface
{
    public const GLOBAL_SCOPE = '__global__';
    public const GLOBAL_STORE_ID = -1;
    public const SETTING_CODE = 'module_ebsis_compliance';
    public const GLOBAL_SETTING_CODE = 'module_ebsis_compliance_global';

    private const KEY_PREFIX = 'module_ebsis_compliance_';
    private const GLOBAL_KEY_PREFIX = 'module_ebsis_compliance_global_';

    private object $db;
    private string $prefix;

    public function __construct(object $db, string $prefix = DB_PREFIX)
    {
        $this->db = $db;
        $this->prefix = $prefix;
    }

    public function get(string $storeKey, string $key, mixed $default = null): mixed
    {
        [$storeId, $settingCode, $fullKey] = $this->resolveSettingScope($storeKey, $key);

        $query = $this->db->query(
            "SELECT `value`, `serialized`
             FROM `{$this->prefix}setting`
             WHERE `store_id` = " . (int) $storeId . "
               AND `code` = '" . $this->db->escape($settingCode) . "'
               AND `key` = '" . $this->db->escape($fullKey) . "'
             LIMIT 1"
        );

        if (empty($query->row)) {
            return $default;
        }

        if (!empty($query->row['serialized'])) {
            $decoded = json_decode((string) $query->row['value'], true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : $default;
        }

        return $query->row['value'];
    }

    public function set(string $storeKey, string $key, mixed $value): void
    {
        [$storeId, $settingCode, $fullKey] = $this->resolveSettingScope($storeKey, $key);

        $this->db->query(
            "DELETE FROM `{$this->prefix}setting`
             WHERE `store_id` = " . (int) $storeId . "
               AND `code` = '" . $this->db->escape($settingCode) . "'
               AND `key` = '" . $this->db->escape($fullKey) . "'"
        );

        if ($value === null) {
            return;
        }

        $serialized = is_array($value) || is_object($value) ? 1 : 0;
        $storedValue = $serialized === 1
            ? (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (is_bool($value) ? ($value ? '1' : '0') : (string) $value);

        $this->db->query(
            "INSERT INTO `{$this->prefix}setting`
                (`store_id`, `code`, `key`, `value`, `serialized`)
             VALUES (
                " . (int) $storeId . ",
                '" . $this->db->escape($settingCode) . "',
                '" . $this->db->escape($fullKey) . "',
                '" . $this->db->escape($storedValue) . "',
                " . (int) $serialized . "
             )"
        );
    }

    public function getLatestSnapshot(string $storeKey): ?ConfigSnapshot
    {
        $storeId = $this->resolveStoreId($storeKey);
        $query = $this->db->query(
            "SELECT * FROM `{$this->prefix}ebsis_snapshot`
             WHERE `store_id` = " . (int) $storeId . "
             ORDER BY `captured_at` DESC, `snapshot_id` DESC
             LIMIT 1"
        );

        if (empty($query->row)) {
            return null;
        }

        return $this->rowToSnapshot($query->row);
    }

    public function saveSnapshot(ConfigSnapshot $snapshot): void
    {
        $payload = $snapshot->toArray();
        $storeId = $this->resolveStoreId($snapshot->storeKey);
        $role = $snapshot->role;
        $payloadJson = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hash = $snapshot->getFingerprint();
        $capturedAt = $snapshot->capturedAt->format('Y-m-d H:i:s');
        $createdBy = (string) ($snapshot->extra['created_by'] ?? 'admin');

        $this->db->query(
            "INSERT INTO `{$this->prefix}ebsis_snapshot`
                (`store_id`, `role`, `snapshot_hash`, `payload_json`, `captured_at`, `created_by`)
             VALUES (
                " . (int) $storeId . ",
                '" . $this->db->escape($role) . "',
                '" . $this->db->escape($hash) . "',
                '" . $this->db->escape($payloadJson) . "',
                '" . $this->db->escape($capturedAt) . "',
                '" . $this->db->escape($createdBy) . "'
             )"
        );
    }

    /**
     * @return list<ConfigSnapshot>
     */
    public function getAllSnapshots(string $storeKey): array
    {
        $storeId = $this->resolveStoreId($storeKey);
        $query = $this->db->query(
            "SELECT * FROM `{$this->prefix}ebsis_snapshot`
             WHERE `store_id` = " . (int) $storeId . "
             ORDER BY `captured_at` DESC, `snapshot_id` DESC"
        );

        $snapshots = [];
        foreach ($query->rows as $row) {
            $snapshots[] = $this->rowToSnapshot($row);
        }

        return $snapshots;
    }

    /**
     * Returns all module settings for a store (or `__global__`) without the internal key prefix.
     *
     * @return array<string, mixed>
     */
    public function getAllSettings(string $storeKey): array
    {
        $isGlobal = $this->isGlobalScope($storeKey);
        $storeId = $isGlobal ? self::GLOBAL_STORE_ID : (int) $storeKey;
        $settingCode = $isGlobal ? self::GLOBAL_SETTING_CODE : self::SETTING_CODE;
        $keyPrefix = $isGlobal ? self::GLOBAL_KEY_PREFIX : self::KEY_PREFIX;

        $query = $this->db->query(
            "SELECT `key`, `value`, `serialized`
             FROM `{$this->prefix}setting`
             WHERE `store_id` = " . (int) $storeId . "
               AND `code` = '" . $this->db->escape($settingCode) . "'"
        );

        $result = [];
        foreach ($query->rows as $row) {
            $rawKey = (string) $row['key'];
            $shortKey = str_starts_with($rawKey, $keyPrefix)
                ? substr($rawKey, strlen($keyPrefix))
                : $rawKey;

            if (!empty($row['serialized'])) {
                $decoded = json_decode((string) $row['value'], true);
                $result[$shortKey] = json_last_error() === JSON_ERROR_NONE ? $decoded : [];
            } else {
                $result[$shortKey] = (string) $row['value'];
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowToSnapshot(array $row): ConfigSnapshot
    {
        $payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);
        if (!is_array($payload)) {
            $payload = [];
        }

        $rowStoreId = (int) ($row['store_id'] ?? 0);
        $fallbackStoreKey = $rowStoreId === self::GLOBAL_STORE_ID ? self::GLOBAL_SCOPE : (string) $rowStoreId;

        $payload['store_key'] = (string) ($payload['store_key'] ?? $fallbackStoreKey);
        $payload['role'] = (string) ($payload['role'] ?? $row['role'] ?? 'hs');
        $payload['captured_at'] = (string) ($payload['captured_at'] ?? $row['captured_at'] ?? 'now');

        return ConfigSnapshot::fromArray($payload);
    }

    private function isGlobalScope(string $storeKey): bool
    {
        return trim($storeKey) === self::GLOBAL_SCOPE;
    }

    private function resolveStoreId(string $storeKey): int
    {
        if ($this->isGlobalScope($storeKey)) {
            return self::GLOBAL_STORE_ID;
        }

        return max(0, (int) $storeKey);
    }

    /**
     * @return array{0: int, 1: string, 2: string} [storeId, settingCode, fullKey]
     */
    private function resolveSettingScope(string $storeKey, string $key): array
    {
        if ($this->isGlobalScope($storeKey)) {
            $fullKey = str_starts_with($key, self::GLOBAL_KEY_PREFIX) ? $key : self::GLOBAL_KEY_PREFIX . $key;
            return [self::GLOBAL_STORE_ID, self::GLOBAL_SETTING_CODE, $fullKey];
        }

        $fullKey = str_starts_with($key, self::KEY_PREFIX) ? $key : self::KEY_PREFIX . $key;
        return [max(0, (int) $storeKey), self::SETTING_CODE, $fullKey];
    }
}
