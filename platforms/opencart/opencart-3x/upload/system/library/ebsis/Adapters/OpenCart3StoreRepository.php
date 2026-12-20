<?php

declare(strict_types=1);

namespace Ebsis\OpenCart3\Adapters;

use Ebsis\Core\Contracts\StoreRepositoryInterface;
use Ebsis\Core\Models\StoreContext;
use Ebsis\OpenCart3\Bootstrap;

/**
 * OpenCart 3.x multistore repository (`store_id = 0` default + `oc_store` secondary stores).
 */
final class OpenCart3StoreRepository implements StoreRepositoryInterface
{
    private object $db;
    private object $config;
    private string $prefix;

    public function __construct(object $db, object $config, string $prefix = DB_PREFIX)
    {
        $this->db = $db;
        $this->config = $config;
        $this->prefix = $prefix;
    }

    /**
     * @return list<StoreContext>
     */
    public function getStores(): array
    {
        $stores = [$this->buildDefaultStore()];

        $query = $this->db->query(
            "SELECT `store_id`, `name`, `url`, `ssl` FROM `{$this->prefix}store` ORDER BY `store_id` ASC"
        );

        foreach ($query->rows as $row) {
            $storeId = (int) $row['store_id'];
            $settings = $this->loadStoreSettings($storeId);
            $url = (string) ($row['ssl'] ?: $row['url'] ?: '');
            $domain = $this->extractHost($url);

            $mobileAppsRaw = (string) ($settings['module_ebsis_compliance_mobile_apps'] ?? '');
            $mobileApps = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $mobileAppsRaw) ?: [])));

            $stores[] = $this->hydrateStoreContext([
                'storeKey' => (string) $storeId,
                'name' => (string) $row['name'],
                'domain' => $domain,
                'vknTckn' => (string) ($settings['module_ebsis_compliance_vkn_tckn'] ?? ''),
                'mersis' => (string) ($settings['module_ebsis_compliance_mersis_no'] ?? ''),
                'kep' => (string) ($settings['module_ebsis_compliance_kep_address'] ?? ''),
                'role' => (string) ($settings['module_ebsis_compliance_role'] ?? StoreContext::ROLE_HS),
                'baseCurrency' => strtoupper((string) ($settings['config_currency'] ?? $this->config->get('config_currency') ?? 'TRY')),
                'infrastructureProvider' => (string) ($settings['module_ebsis_compliance_infrastructure_provider'] ?? 'OpenCart (Self-Hosted)'),
                'mobileApps' => $mobileApps,
                'active' => (bool) ($settings['module_ebsis_compliance_status'] ?? true),
                'metadata' => [
                    'store_id' => $storeId,
                    'url' => $url,
                    'is_default' => false,
                    'platform' => 'opencart-3x',
                    'database_country' => strtoupper((string) ($settings['module_ebsis_compliance_database_country'] ?? 'TR')),
                    'ssl' => (string) ($row['ssl'] ?? ''),
                ],
            ]);
        }

        return $stores;
    }

    public function getStore(string $storeKey): ?StoreContext
    {
        foreach ($this->getStores() as $store) {
            $data = Bootstrap::extractModelData($store);
            $key = (string) ($data['storeKey'] ?? $data['store_key'] ?? $data['id'] ?? '');
            if ($key === $storeKey) {
                return $store;
            }
        }

        return null;
    }

    /**
     * @return list<StoreContext>
     */
    public function getActiveStores(): array
    {
        $active = [];
        foreach ($this->getStores() as $store) {
            $data = Bootstrap::extractModelData($store);
            $isActive = (bool) ($data['isActive'] ?? $data['active'] ?? true);
            if ($isActive) {
                $active[] = $store;
            }
        }

        return $active;
    }

    /**
     * Convenience array representation for admin templates.
     *
     * @return list<array{store_id: int, store_key: string, name: string, url: string, domain: string, currency: string, role: string, active: bool}>
     */
    public function getStoresAsArray(): array
    {
        $defaultSettings = $this->loadStoreSettings(0);
        $defaultUrl = $this->resolveDefaultStoreUrl();
        $list = [[
            'store_id' => 0,
            'store_key' => '0',
            'name' => (string) ($this->config->get('config_name') ?: 'Default Store'),
            'url' => $defaultUrl,
            'domain' => $this->extractHost($defaultUrl),
            'currency' => (string) ($defaultSettings['config_currency'] ?? $this->config->get('config_currency') ?? 'TRY'),
            'role' => (string) ($defaultSettings['module_ebsis_compliance_role'] ?? 'hs'),
            'active' => (bool) ($defaultSettings['module_ebsis_compliance_status'] ?? true),
        ]];

        $query = $this->db->query(
            "SELECT `store_id`, `name`, `url`, `ssl` FROM `{$this->prefix}store` ORDER BY `store_id` ASC"
        );

        foreach ($query->rows as $row) {
            $storeId = (int) $row['store_id'];
            $settings = $this->loadStoreSettings($storeId);
            $url = (string) ($row['ssl'] ?: $row['url'] ?: '');
            $list[] = [
                'store_id' => $storeId,
                'store_key' => (string) $storeId,
                'name' => (string) $row['name'],
                'url' => $url,
                'domain' => $this->extractHost($url),
                'currency' => (string) ($settings['config_currency'] ?? $this->config->get('config_currency') ?? 'TRY'),
                'role' => (string) ($settings['module_ebsis_compliance_role'] ?? 'hs'),
                'active' => (bool) ($settings['module_ebsis_compliance_status'] ?? true),
            ];
        }

        return $list;
    }

    private function buildDefaultStore(): StoreContext
    {
        $settings = $this->loadStoreSettings(0);
        $url = $this->resolveDefaultStoreUrl();
        $domain = $this->extractHost($url);

        $mobileAppsRaw = (string) ($settings['module_ebsis_compliance_mobile_apps'] ?? '');
        $mobileApps = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $mobileAppsRaw) ?: [])));

        return $this->hydrateStoreContext([
            'storeKey' => '0',
            'name' => (string) ($this->config->get('config_name') ?: 'Default Store'),
            'domain' => $domain,
            'vknTckn' => (string) ($settings['module_ebsis_compliance_vkn_tckn'] ?? ''),
            'mersis' => (string) ($settings['module_ebsis_compliance_mersis_no'] ?? ''),
            'kep' => (string) ($settings['module_ebsis_compliance_kep_address'] ?? ''),
            'role' => (string) ($settings['module_ebsis_compliance_role'] ?? StoreContext::ROLE_HS),
            'baseCurrency' => strtoupper((string) ($settings['config_currency'] ?? $this->config->get('config_currency') ?? 'TRY')),
            'infrastructureProvider' => (string) ($settings['module_ebsis_compliance_infrastructure_provider'] ?? 'OpenCart (Self-Hosted)'),
            'mobileApps' => $mobileApps,
            'active' => (bool) ($settings['module_ebsis_compliance_status'] ?? true),
            'metadata' => [
                'store_id' => 0,
                'url' => $url,
                'is_default' => true,
                'platform' => 'opencart-3x',
                'database_country' => strtoupper((string) ($settings['module_ebsis_compliance_database_country'] ?? 'TR')),
            ],
        ]);
    }

    private function resolveDefaultStoreUrl(): string
    {
        if (defined('HTTPS_CATALOG') && HTTPS_CATALOG !== '') {
            return (string) HTTPS_CATALOG;
        }
        if (defined('HTTP_CATALOG') && HTTP_CATALOG !== '') {
            return (string) HTTP_CATALOG;
        }
        return (string) ($this->config->get('config_ssl') ?: $this->config->get('config_url') ?: '');
    }

    /**
     * @return array<string, mixed>
     */
    private function loadStoreSettings(int $storeId): array
    {
        $query = $this->db->query(
            "SELECT `key`, `value`, `serialized`
             FROM `{$this->prefix}setting`
             WHERE `store_id` = " . (int) $storeId . "
               AND `code` IN ('config', 'module_ebsis_compliance')"
        );

        $settings = [];
        foreach ($query->rows as $row) {
            $value = (string) $row['value'];
            if (!empty($row['serialized'])) {
                $decoded = json_decode($value, true);
                $settings[(string) $row['key']] = json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
            } else {
                $settings[(string) $row['key']] = $value;
            }
        }

        return $settings;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function hydrateStoreContext(array $data): StoreContext
    {
        /** @var StoreContext $context */
        $context = Bootstrap::hydrateModel(StoreContext::class, $data);
        return $context;
    }

    private function extractHost(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? strtolower($host) : '';
    }
}
