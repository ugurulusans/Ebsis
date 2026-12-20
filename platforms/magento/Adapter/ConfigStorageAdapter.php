<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Adapter;

use DateTimeImmutable;
use DateTimeZone;
use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Models\ChangeEvent;
use Ebsis\Core\Models\ConfigSnapshot;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Payment\Api\PaymentMethodListInterface;
use Magento\Shipping\Model\Config as ShippingConfig;
use Magento\Store\Model\ScopeInterface;

/**
 * Persists scoped ETBIS compliance settings via Magento ScopeConfig/Writer
 * and stores compliance snapshots, 30-day change events, and CSV archives
 * in declarative schema tables (`ebsis_config_snapshot`, `ebsis_change_event`, `ebsis_report_archive`).
 */
class ConfigStorageAdapter implements ConfigStorageInterface
{
    private const TABLE_SNAPSHOT = 'ebsis_config_snapshot';
    private const TABLE_CHANGE_EVENT = 'ebsis_change_event';
    private const TABLE_REPORT_ARCHIVE = 'ebsis_report_archive';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly WriterInterface $configWriter,
        private readonly ReinitableConfigInterface $reinitableConfig,
        private readonly ResourceConnection $resourceConnection,
        private readonly StoreContextResolver $storeContextResolver,
        private readonly PaymentMethodListInterface $paymentMethodList,
        private readonly ShippingConfig $shippingConfig
    ) {
    }

    public function get(string $storeKey, string $key, mixed $default = null): mixed
    {
        $scope = $this->storeContextResolver->resolveScope($storeKey);
        $path = $this->normalizeConfigPath($key);

        $value = $this->scopeConfig->getValue($path, $scope['scopeType'], $scope['scopeId']);
        if ($value === null) {
            return $default;
        }

        if (is_string($value) && (str_starts_with($value, '{') || str_starts_with($value, '['))) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }

        return $value;
    }

    public function set(string $storeKey, string $key, mixed $value): void
    {
        $scope = $this->storeContextResolver->resolveScope($storeKey);
        $path = $this->normalizeConfigPath($key);

        $serialized = is_array($value) || is_object($value)
            ? (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (is_bool($value) ? ($value ? '1' : '0') : (string) $value);

        $this->configWriter->save($path, $serialized, $scope['scopeType'], $scope['scopeId']);
        $this->reinitableConfig->reinit();
    }

    public function getLatestSnapshot(string $storeKey): ?ConfigSnapshot
    {
        $scope = $this->storeContextResolver->resolveScope($storeKey);
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE_SNAPSHOT);

        $row = $connection->fetchRow(
            $connection->select()
                ->from($table)
                ->where('store_key = ?', $scope['storeKey'])
                ->order('captured_at DESC')
                ->order('snapshot_id DESC')
                ->limit(1)
        );

        if (!is_array($row) || $row === []) {
            return null;
        }

        return $this->hydrateSnapshot($row);
    }

    public function saveSnapshot(ConfigSnapshot $snapshot): void
    {
        $scope = $this->storeContextResolver->resolveScope($snapshot->storeKey);
        $payloadArray = $snapshot->toArray();
        $payloadJson = (string) json_encode($payloadArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $capturedAt = $snapshot->capturedAt
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');

        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE_SNAPSHOT);

        $connection->insert($table, [
            'website_id' => $scope['websiteId'],
            'store_id' => $scope['storeId'],
            'store_key' => $scope['storeKey'],
            'snapshot_hash' => $snapshot->getFingerprint(),
            'payload_json' => $payloadJson,
            'captured_at' => $capturedAt,
        ]);
    }

    /**
     * @return ConfigSnapshot[]
     */
    public function getAllSnapshots(string $storeKey): array
    {
        $scope = $this->storeContextResolver->resolveScope($storeKey);
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE_SNAPSHOT);

        $rows = $connection->fetchAll(
            $connection->select()
                ->from($table)
                ->where('store_key = ?', $scope['storeKey'])
                ->order('captured_at DESC')
                ->order('snapshot_id DESC')
        );

        $snapshots = [];
        foreach ($rows as $row) {
            $snapshots[] = $this->hydrateSnapshot($row);
        }

        return $snapshots;
    }

    /**
     * Captures the live Magento configuration state for all ETBIS 30-day tracked fields
     * (KEP, MERSIS, VKN/TCKN, domains, active payment gateways, active shipping carriers, role).
     */
    public function buildCurrentSnapshot(string $storeKey): ConfigSnapshot
    {
        $scope = $this->storeContextResolver->resolveScope($storeKey);
        $scopeType = $scope['scopeType'];
        $scopeId = $scope['scopeId'];

        $domains = $this->collectDeclaredDomains($scopeType, $scopeId);
        $primaryDomain = $domains[0] ?? '';
        $paymentProviders = $this->collectActivePaymentProviders($scope['storeId'], $scopeType, $scopeId);
        $carriers = $this->collectActiveShippingProviders($scopeType, $scopeId);
        $mobileApps = $this->collectMobileApps($scopeType, $scopeId);
        $infrastructureProvider = trim((string) ($this->scopeConfig->getValue(
            'ebsis_compliance/registration/infrastructure_provider',
            $scopeType,
            $scopeId
        ) ?? ''));
        if ($infrastructureProvider === '') {
            $infrastructureProvider = 'Magento 2 / Adobe Commerce';
        }
        $databaseCountry = strtoupper(trim((string) ($this->scopeConfig->getValue(
            'ebsis_compliance/registration/database_country',
            $scopeType,
            $scopeId
        ) ?? '')));

        return new ConfigSnapshot(
            storeKey: $scope['storeKey'],
            capturedAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            domain: $primaryDomain,
            vknTckn: trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/tax_number', $scopeType, $scopeId) ?? '')),
            mersis: trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/mersis_number', $scopeType, $scopeId) ?? '')),
            kep: strtolower(trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/kep_address', $scopeType, $scopeId) ?? ''))),
            role: (string) ($this->scopeConfig->getValue('ebsis_compliance/general/role', $scopeType, $scopeId) ?: 'hs'),
            paymentProviders: $paymentProviders,
            carriers: $carriers,
            infrastructureProvider: $infrastructureProvider,
            mobileApps: $mobileApps,
            extra: [
                'declared_domains' => $domains,
                'database_country' => $databaseCountry,
                'trade_registry_number' => trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/trade_registry_number', $scopeType, $scopeId) ?? '')),
                'website_id' => $scope['websiteId'],
                'store_id' => $scope['storeId'],
            ],
            databaseCountry: $databaseCountry !== '' ? $databaseCountry : null
        );
    }

    /**
     * Records detected 30-day compliance change events in `ebsis_change_event`.
     *
     * @param ChangeEvent[] $events
     */
    public function saveChangeEvents(string $storeKey, array $events): int
    {
        if ($events === []) {
            return 0;
        }

        $scope = $this->storeContextResolver->resolveScope($storeKey);
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE_CHANGE_EVENT);
        $inserted = 0;

        foreach ($events as $event) {
            if (!$event instanceof ChangeEvent) {
                continue;
            }

            $connection->insert($table, [
                'website_id' => $scope['websiteId'],
                'store_id' => $scope['storeId'],
                'store_key' => $scope['storeKey'],
                'category' => $this->categorizeField($event->field),
                'field_name' => $event->field,
                'old_value' => $this->stringifyValue($event->previousValue),
                'new_value' => $this->stringifyValue($event->currentValue),
                'severity' => $event->severity,
                'status' => 'pending',
                'detected_at' => $event->detectedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                'due_at' => $event->dueAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ]);
            $inserted++;
        }

        return $inserted;
    }

    /**
     * Returns pending 30-day change notifications, optionally filtered by storeKey.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPendingChangeEvents(?string $storeKey = null, int $limit = 50): array
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE_CHANGE_EVENT);

        $select = $connection->select()
            ->from($table)
            ->where('status = ?', 'pending')
            ->order('due_at ASC')
            ->limit($limit);

        if ($storeKey !== null && $storeKey !== '') {
            $scope = $this->storeContextResolver->resolveScope($storeKey);
            $select->where('store_key = ?', $scope['storeKey']);
        }

        return $connection->fetchAll($select);
    }

    /**
     * Persists metadata of a generated CSV export in `ebsis_report_archive`.
     *
     * @param array<int, string> $validationNotes
     */
    public function archiveReport(
        string $storeKey,
        string $reportType,
        string $periodLabel,
        string $fileName,
        string $csvContent,
        int $rowCount,
        string $validationStatus = 'valid',
        array $validationNotes = []
    ): void {
        $scope = $this->storeContextResolver->resolveScope($storeKey);
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE_REPORT_ARCHIVE);

        $connection->insert($table, [
            'website_id' => $scope['websiteId'],
            'store_id' => $scope['storeId'],
            'store_key' => $scope['storeKey'],
            'report_type' => $reportType,
            'period_label' => $periodLabel,
            'file_name' => $fileName,
            'sha256' => hash('sha256', $csvContent),
            'row_count' => $rowCount,
            'validation_status' => $validationStatus,
            'validation_notes' => $validationNotes !== []
                ? (string) json_encode($validationNotes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null,
            'generated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getRecentArchives(?string $storeKey = null, int $limit = 20): array
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE_REPORT_ARCHIVE);

        $select = $connection->select()
            ->from($table)
            ->order('generated_at DESC')
            ->limit($limit);

        if ($storeKey !== null && $storeKey !== '') {
            $scope = $this->storeContextResolver->resolveScope($storeKey);
            $select->where('store_key = ?', $scope['storeKey']);
        }

        return $connection->fetchAll($select);
    }

    /**
     * @return string[]
     */
    private function collectDeclaredDomains(string $scopeType, int $scopeId): array
    {
        $domains = [];
        foreach (['web/secure/base_url', 'web/unsecure/base_url'] as $path) {
            $url = (string) ($this->scopeConfig->getValue($path, $scopeType, $scopeId) ?? '');
            $host = parse_url($url, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $domains[] = strtolower($host);
            }
        }

        $extra = (string) ($this->scopeConfig->getValue('ebsis_compliance/registration/declared_domains', $scopeType, $scopeId) ?? '');
        foreach (preg_split('/\r\n|\r|\n/', $extra) ?: [] as $line) {
            $clean = strtolower(trim($line));
            if ($clean !== '') {
                $domains[] = $clean;
            }
        }

        $domains = array_values(array_unique($domains));
        sort($domains);
        return $domains;
    }

    /**
     * @return string[]
     */
    private function collectActivePaymentProviders(int $storeId, string $scopeType, int $scopeId): array
    {
        $providers = [];

        try {
            foreach ($this->paymentMethodList->getActiveList($storeId) as $method) {
                $code = strtolower(trim((string) $method->getCode()));
                if ($code !== '') {
                    $providers[] = $code;
                }
            }
        } catch (\Throwable) {
            $paymentConfig = $this->scopeConfig->getValue('payment', $scopeType, $scopeId);
            if (is_array($paymentConfig)) {
                foreach ($paymentConfig as $code => $settings) {
                    if (is_array($settings) && !empty($settings['active'])) {
                        $providers[] = strtolower((string) $code);
                    }
                }
            }
        }

        $overrides = (string) ($this->scopeConfig->getValue('ebsis_compliance/registration/payment_providers_override', $scopeType, $scopeId) ?? '');
        foreach (preg_split('/\r\n|\r|\n/', $overrides) ?: [] as $line) {
            $clean = trim($line);
            if ($clean !== '') {
                $providers[] = $clean;
            }
        }

        $providers = array_values(array_unique($providers));
        sort($providers);
        return $providers;
    }

    /**
     * @return string[]
     */
    private function collectActiveShippingProviders(string $scopeType, int $scopeId): array
    {
        $providers = [];

        try {
            $storeParam = $scopeType === ScopeInterface::SCOPE_STORE ? $scopeId : null;
            foreach (array_keys($this->shippingConfig->getActiveCarriers($storeParam)) as $carrierCode) {
                $providers[] = strtolower((string) $carrierCode);
            }
        } catch (\Throwable) {
            $carriersConfig = $this->scopeConfig->getValue('carriers', $scopeType, $scopeId);
            if (is_array($carriersConfig)) {
                foreach ($carriersConfig as $code => $settings) {
                    if (is_array($settings) && !empty($settings['active'])) {
                        $providers[] = strtolower((string) $code);
                    }
                }
            }
        }

        $overrides = (string) ($this->scopeConfig->getValue('ebsis_compliance/registration/shipping_providers_override', $scopeType, $scopeId) ?? '');
        foreach (preg_split('/\r\n|\r|\n/', $overrides) ?: [] as $line) {
            $clean = trim($line);
            if ($clean !== '') {
                $providers[] = $clean;
            }
        }

        $providers = array_values(array_unique($providers));
        sort($providers);
        return $providers;
    }

    /**
     * @return string[]
     */
    private function collectMobileApps(string $scopeType, int $scopeId): array
    {
        $raw = (string) ($this->scopeConfig->getValue(
            'ebsis_compliance/registration/mobile_apps',
            $scopeType,
            $scopeId
        ) ?? '');

        $apps = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $clean = trim($line);
            if ($clean !== '') {
                $apps[] = $clean;
            }
        }

        $apps = array_values(array_unique($apps));
        sort($apps);
        return $apps;
    }

    private function normalizeConfigPath(string $key): string
    {
        $trimmed = trim($key, '/');
        if (str_starts_with($trimmed, 'ebsis_compliance/')) {
            return $trimmed;
        }
        if (substr_count($trimmed, '/') >= 2) {
            return $trimmed;
        }

        return 'ebsis_compliance/internal/' . str_replace(['.', ' '], '_', $trimmed);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateSnapshot(array $row): ConfigSnapshot
    {
        $payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);
        if (!is_array($payload)) {
            $payload = [];
        }

        $payload['store_key'] = $payload['store_key'] ?? ($row['store_key'] ?? StoreContextResolver::KEY_DEFAULT);
        $payload['captured_at'] = $payload['captured_at'] ?? ($row['captured_at'] ?? 'now');

        return ConfigSnapshot::fromArray($payload);
    }

    private function categorizeField(string $field): string
    {
        return match (true) {
            str_contains($field, 'kep') => 'kep',
            str_contains($field, 'payment') => 'payment',
            str_contains($field, 'carrier') || str_contains($field, 'shipping') => 'shipping',
            str_contains($field, 'domain') => 'domain',
            str_contains($field, 'database') || str_contains($field, 'infrastructure') => 'infrastructure',
            str_contains($field, 'mobile') => 'mobile_app',
            str_contains($field, 'vkn') || str_contains($field, 'mersis') || str_contains($field, 'trade_registry') => 'company',
            str_contains($field, 'role') => 'role',
            default => 'general',
        };
    }

    private function stringifyValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value) || is_object($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return (string) $value;
    }
}
