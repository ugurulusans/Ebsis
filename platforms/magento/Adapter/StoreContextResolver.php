<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Adapter;

use Ebsis\Compliance\Model\Config\Source\Role;
use Ebsis\Compliance\Model\Config\Source\ScopeMode;
use Ebsis\Core\Contracts\StoreRepositoryInterface;
use Ebsis\Core\Models\StoreContext;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Payment\Api\PaymentMethodListInterface;
use Magento\Shipping\Model\Config as ShippingConfig;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Resolves Magento 2 Website / Store Group / Store View hierarchy into
 * ebsis-core StoreContext instances and Magento configuration scopes.
 */
class StoreContextResolver implements StoreRepositoryInterface
{
    public const PREFIX_STORE = 'store:';
    public const PREFIX_WEBSITE = 'website:';
    public const KEY_DEFAULT = 'default';

    private const DEFAULT_PAYMENT_MAP = [
        'banktransfer' => 'BANK_TRANSFER',
        'checkmo' => 'BANK_TRANSFER',
        'purchaseorder' => 'BANK_TRANSFER',
        'cashondelivery' => 'CASH_ON_DELIVERY',
        'paypal_express' => 'INTERNATIONAL_WALLET',
        'paypal_standard' => 'INTERNATIONAL_WALLET',
        'stripe_payments' => 'INTERNATIONAL_WALLET',
        'iyzico' => 'PAYMENT_INSTITUTION',
        'paytr' => 'PAYMENT_INSTITUTION',
        'param' => 'PAYMENT_INSTITUTION',
        'sipay' => 'PAYMENT_INSTITUTION',
        'paratika' => 'PAYMENT_INSTITUTION',
        'garantipay' => 'CREDIT_CARD',
        'braintree' => 'CREDIT_CARD',
        'adyen_cc' => 'CREDIT_CARD',
        'free' => 'OTHER',
    ];

    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly PaymentMethodListInterface $paymentMethodList,
        private readonly ShippingConfig $shippingConfig
    ) {
    }

    /**
     * @return StoreContext[]
     */
    public function getStores(): array
    {
        if ($this->getGlobalScopeMode() === ScopeMode::MODE_WEBSITE) {
            return $this->buildWebsiteContexts(false);
        }

        return $this->buildStoreViewContexts(false);
    }

    /**
     * @return StoreContext[]
     */
    public function getActiveStores(): array
    {
        if ($this->getGlobalScopeMode() === ScopeMode::MODE_WEBSITE) {
            return $this->buildWebsiteContexts(true);
        }

        return $this->buildStoreViewContexts(true);
    }

    public function getStore(string $storeKey): ?StoreContext
    {
        $normalizedKey = trim($storeKey);
        if ($normalizedKey === '') {
            return null;
        }

        if (str_starts_with($normalizedKey, self::PREFIX_WEBSITE)) {
            $websiteCode = substr($normalizedKey, strlen(self::PREFIX_WEBSITE));
            foreach ($this->storeManager->getWebsites(false) as $website) {
                if ($website->getCode() === $websiteCode || (string) $website->getId() === $websiteCode) {
                    return $this->createContextFromWebsite($website);
                }
            }
            return null;
        }

        if (str_starts_with($normalizedKey, self::PREFIX_STORE)) {
            $storeCode = substr($normalizedKey, strlen(self::PREFIX_STORE));
            return $this->findStoreContextByCodeOrId($storeCode);
        }

        $storeContext = $this->findStoreContextByCodeOrId($normalizedKey);
        if ($storeContext !== null) {
            return $storeContext;
        }

        foreach ($this->storeManager->getWebsites(false) as $website) {
            if ($website->getCode() === $normalizedKey) {
                return $this->createContextFromWebsite($website);
            }
        }

        return null;
    }

    /**
     * Resolves a normalized storeKey into Magento scope metadata (website_id, store_id, store_ids, scopeType).
     *
     * @return array{
     *     storeKey: string,
     *     scopeType: string,
     *     scopeId: int,
     *     websiteId: int,
     *     storeId: int,
     *     storeIds: int[]
     * }
     */
    public function resolveScope(string $storeKey): array
    {
        $normalizedKey = trim($storeKey);

        if ($normalizedKey === '' || $normalizedKey === self::KEY_DEFAULT || $normalizedKey === 'admin') {
            $allStoreIds = [];
            foreach ($this->storeManager->getStores(false) as $store) {
                $allStoreIds[] = (int) $store->getId();
            }

            return [
                'storeKey' => self::KEY_DEFAULT,
                'scopeType' => ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                'scopeId' => 0,
                'websiteId' => 0,
                'storeId' => 0,
                'storeIds' => $allStoreIds,
            ];
        }

        if (str_starts_with($normalizedKey, self::PREFIX_WEBSITE)) {
            $code = substr($normalizedKey, strlen(self::PREFIX_WEBSITE));
            foreach ($this->storeManager->getWebsites(false) as $website) {
                if ($website->getCode() === $code || (string) $website->getId() === $code) {
                    $websiteId = (int) $website->getId();
                    $storeIds = $this->getWebsiteStoreIds($websiteId);

                    return [
                        'storeKey' => self::PREFIX_WEBSITE . $website->getCode(),
                        'scopeType' => ScopeInterface::SCOPE_WEBSITE,
                        'scopeId' => $websiteId,
                        'websiteId' => $websiteId,
                        'storeId' => $storeIds[0] ?? 0,
                        'storeIds' => $storeIds,
                    ];
                }
            }
        }

        $storeIdentifier = str_starts_with($normalizedKey, self::PREFIX_STORE)
            ? substr($normalizedKey, strlen(self::PREFIX_STORE))
            : $normalizedKey;

        try {
            $store = $this->storeManager->getStore($storeIdentifier);
            $storeId = (int) $store->getId();
            $websiteId = (int) $store->getWebsiteId();

            return [
                'storeKey' => self::PREFIX_STORE . $store->getCode(),
                'scopeType' => ScopeInterface::SCOPE_STORE,
                'scopeId' => $storeId,
                'websiteId' => $websiteId,
                'storeId' => $storeId,
                'storeIds' => [$storeId],
            ];
        } catch (NoSuchEntityException) {
            foreach ($this->storeManager->getWebsites(false) as $website) {
                if ($website->getCode() === $normalizedKey) {
                    $websiteId = (int) $website->getId();
                    $storeIds = $this->getWebsiteStoreIds($websiteId);

                    return [
                        'storeKey' => self::PREFIX_WEBSITE . $website->getCode(),
                        'scopeType' => ScopeInterface::SCOPE_WEBSITE,
                        'scopeId' => $websiteId,
                        'websiteId' => $websiteId,
                        'storeId' => $storeIds[0] ?? 0,
                        'storeIds' => $storeIds,
                    ];
                }
            }
        }

        return [
            'storeKey' => $normalizedKey,
            'scopeType' => ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            'scopeId' => 0,
            'websiteId' => 0,
            'storeId' => 0,
            'storeIds' => [],
        ];
    }

    /**
     * Returns detailed multi-store hierarchy rows for Adminhtml Dashboard and CLI status output.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getStoreHierarchySummary(): array
    {
        $rows = [];
        $scopeMode = $this->getGlobalScopeMode();

        foreach ($this->storeManager->getWebsites(false) as $website) {
            $websiteId = (int) $website->getId();
            $websiteCode = (string) $website->getCode();
            $websiteName = (string) $website->getName();

            if ($scopeMode === ScopeMode::MODE_WEBSITE) {
                $storeIds = $this->getWebsiteStoreIds($websiteId);
                $rows[] = [
                    'store_key' => self::PREFIX_WEBSITE . $websiteCode,
                    'scope_type' => ScopeInterface::SCOPE_WEBSITE,
                    'website_id' => $websiteId,
                    'website_code' => $websiteCode,
                    'website_name' => $websiteName,
                    'group_name' => '-',
                    'store_id' => $storeIds[0] ?? 0,
                    'store_code' => '*',
                    'store_name' => sprintf('%s (%d store views)', $websiteName, count($storeIds)),
                    'role' => $this->getRoleForScope(ScopeInterface::SCOPE_WEBSITE, $websiteId),
                    'enabled' => $this->isEnabledForScope(ScopeInterface::SCOPE_WEBSITE, $websiteId),
                    'domain' => $this->extractDomain(
                        (string) $this->scopeConfig->getValue('web/secure/base_url', ScopeInterface::SCOPE_WEBSITE, $websiteId)
                    ),
                    'currency' => strtoupper((string) ($this->scopeConfig->getValue('currency/options/default', ScopeInterface::SCOPE_WEBSITE, $websiteId) ?: 'TRY')),
                    'origin_country' => $this->getOriginCountry(ScopeInterface::SCOPE_WEBSITE, $websiteId),
                    'database_country' => $this->getDatabaseCountry(ScopeInterface::SCOPE_WEBSITE, $websiteId),
                    'infrastructure_provider' => $this->getInfrastructureProvider(ScopeInterface::SCOPE_WEBSITE, $websiteId),
                    'mobile_apps' => $this->collectMobileApps(ScopeInterface::SCOPE_WEBSITE, $websiteId),
                    'vkn_tckn' => trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/tax_number', ScopeInterface::SCOPE_WEBSITE, $websiteId) ?? '')),
                    'mersis' => trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/mersis_number', ScopeInterface::SCOPE_WEBSITE, $websiteId) ?? '')),
                    'kep' => trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/kep_address', ScopeInterface::SCOPE_WEBSITE, $websiteId) ?? '')),
                ];
                continue;
            }

            foreach ($this->storeManager->getStores(false) as $store) {
                if ((int) $store->getWebsiteId() !== $websiteId) {
                    continue;
                }

                $storeId = (int) $store->getId();
                $groupName = '';
                try {
                    $groupName = (string) $this->storeManager->getGroup($store->getStoreGroupId())->getName();
                } catch (NoSuchEntityException) {
                    $groupName = (string) $store->getStoreGroupId();
                }

                $rows[] = [
                    'store_key' => self::PREFIX_STORE . $store->getCode(),
                    'scope_type' => ScopeInterface::SCOPE_STORE,
                    'website_id' => $websiteId,
                    'website_code' => $websiteCode,
                    'website_name' => $websiteName,
                    'group_name' => $groupName,
                    'store_id' => $storeId,
                    'store_code' => (string) $store->getCode(),
                    'store_name' => (string) $store->getName(),
                    'role' => $this->getRoleForScope(ScopeInterface::SCOPE_STORE, $storeId),
                    'enabled' => (bool) $store->getIsActive() && $this->isEnabledForScope(ScopeInterface::SCOPE_STORE, $storeId),
                    'domain' => $this->resolveStoreDomain($store),
                    'currency' => $this->resolveStoreCurrency($store),
                    'origin_country' => $this->getOriginCountry(ScopeInterface::SCOPE_STORE, $storeId),
                    'database_country' => $this->getDatabaseCountry(ScopeInterface::SCOPE_STORE, $storeId),
                    'infrastructure_provider' => $this->getInfrastructureProvider(ScopeInterface::SCOPE_STORE, $storeId),
                    'mobile_apps' => $this->collectMobileApps(ScopeInterface::SCOPE_STORE, $storeId),
                    'vkn_tckn' => trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/tax_number', ScopeInterface::SCOPE_STORE, $storeId) ?? '')),
                    'mersis' => trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/mersis_number', ScopeInterface::SCOPE_STORE, $storeId) ?? '')),
                    'kep' => trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/kep_address', ScopeInterface::SCOPE_STORE, $storeId) ?? '')),
                ];
            }
        }

        return $rows;
    }

    public function getGlobalScopeMode(): string
    {
        $mode = (string) $this->scopeConfig->getValue(
            'ebsis_compliance/general/scope_mode',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );

        return $mode === ScopeMode::MODE_WEBSITE
            ? ScopeMode::MODE_WEBSITE
            : ScopeMode::MODE_STORE_VIEW;
    }

    /**
     * @return StoreContext[]
     */
    private function buildStoreViewContexts(bool $onlyActive): array
    {
        $contexts = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            if ($onlyActive && !$this->isStoreActiveAndEnabled($store)) {
                continue;
            }
            $contexts[] = $this->createContextFromStore($store);
        }

        return $contexts;
    }

    /**
     * @return StoreContext[]
     */
    private function buildWebsiteContexts(bool $onlyActive): array
    {
        $contexts = [];
        foreach ($this->storeManager->getWebsites(false) as $website) {
            $websiteId = (int) $website->getId();
            if ($onlyActive && !$this->isEnabledForScope(ScopeInterface::SCOPE_WEBSITE, $websiteId)) {
                continue;
            }
            $contexts[] = $this->createContextFromWebsite($website);
        }

        return $contexts;
    }

    private function findStoreContextByCodeOrId(string $identifier): ?StoreContext
    {
        try {
            $store = $this->storeManager->getStore($identifier);
            if ((int) $store->getId() === 0) {
                return null;
            }
            return $this->createContextFromStore($store);
        } catch (NoSuchEntityException) {
            return null;
        }
    }

    private function createContextFromStore(StoreInterface $store): StoreContext
    {
        $storeId = (int) $store->getId();
        $websiteId = (int) $store->getWebsiteId();
        $websiteCode = '';
        $websiteName = '';
        $groupName = '';

        try {
            $website = $this->storeManager->getWebsite($websiteId);
            $websiteCode = (string) $website->getCode();
            $websiteName = (string) $website->getName();
        } catch (NoSuchEntityException) {
            $websiteCode = (string) $websiteId;
        }

        try {
            $group = $this->storeManager->getGroup($store->getStoreGroupId());
            $groupName = (string) $group->getName();
        } catch (NoSuchEntityException) {
            $groupName = (string) $store->getStoreGroupId();
        }

        $storeKey = self::PREFIX_STORE . $store->getCode();
        $scopeType = ScopeInterface::SCOPE_STORE;

        return new StoreContext(
            storeKey: $storeKey,
            name: sprintf('%s / %s', $websiteName ?: $websiteCode, (string) $store->getName()),
            domain: $this->resolveStoreDomain($store),
            vknTckn: trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/tax_number', $scopeType, $storeId) ?? '')),
            mersis: trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/mersis_number', $scopeType, $storeId) ?? '')),
            kep: trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/kep_address', $scopeType, $storeId) ?? '')),
            role: $this->getRoleForScope($scopeType, $storeId),
            baseCurrency: $this->resolveStoreCurrency($store),
            paymentMappings: $this->collectPaymentMappings($storeId, $scopeType, $storeId),
            carrierMappings: $this->collectCarrierMappings($scopeType, $storeId),
            infrastructureProvider: $this->getInfrastructureProvider($scopeType, $storeId),
            mobileApps: $this->collectMobileApps($scopeType, $storeId),
            active: $this->isStoreActiveAndEnabled($store),
            parentScopeKey: $websiteCode !== '' ? self::PREFIX_WEBSITE . $websiteCode : null,
            metadata: [
                'platform' => 'magento2',
                'scope_type' => $scopeType,
                'scope_id' => $storeId,
                'website_id' => $websiteId,
                'website_code' => $websiteCode,
                'website_name' => $websiteName,
                'group_id' => (int) $store->getStoreGroupId(),
                'group_name' => $groupName,
                'store_id' => $storeId,
                'store_code' => (string) $store->getCode(),
                'store_name' => (string) $store->getName(),
                'store_ids' => [$storeId],
                'origin_country' => $this->getOriginCountry($scopeType, $storeId),
                'database_country' => $this->getDatabaseCountry($scopeType, $storeId),
                'trade_registry_number' => trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/trade_registry_number', $scopeType, $storeId) ?? '')),
                'base_url' => $this->resolveStoreBaseUrl($store),
            ]
        );
    }

    private function createContextFromWebsite(WebsiteInterface $website): StoreContext
    {
        $websiteId = (int) $website->getId();
        $websiteCode = (string) $website->getCode();
        $storeIds = $this->getWebsiteStoreIds($websiteId);
        $scopeType = ScopeInterface::SCOPE_WEBSITE;
        $baseUrl = (string) ($this->scopeConfig->getValue('web/secure/base_url', $scopeType, $websiteId)
            ?: $this->scopeConfig->getValue('web/unsecure/base_url', $scopeType, $websiteId)
            ?: '');
        $currency = strtoupper((string) ($this->scopeConfig->getValue('currency/options/default', $scopeType, $websiteId)
            ?: $this->scopeConfig->getValue('currency/options/base', $scopeType, $websiteId)
            ?: 'TRY'));

        return new StoreContext(
            storeKey: self::PREFIX_WEBSITE . $websiteCode,
            name: (string) $website->getName(),
            domain: $this->extractDomain($baseUrl),
            vknTckn: trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/tax_number', $scopeType, $websiteId) ?? '')),
            mersis: trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/mersis_number', $scopeType, $websiteId) ?? '')),
            kep: trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/kep_address', $scopeType, $websiteId) ?? '')),
            role: $this->getRoleForScope($scopeType, $websiteId),
            baseCurrency: $currency,
            paymentMappings: $this->collectPaymentMappings($storeIds[0] ?? 0, $scopeType, $websiteId),
            carrierMappings: $this->collectCarrierMappings($scopeType, $websiteId),
            infrastructureProvider: $this->getInfrastructureProvider($scopeType, $websiteId),
            mobileApps: $this->collectMobileApps($scopeType, $websiteId),
            active: $this->isEnabledForScope($scopeType, $websiteId),
            parentScopeKey: self::KEY_DEFAULT,
            metadata: [
                'platform' => 'magento2',
                'scope_type' => $scopeType,
                'scope_id' => $websiteId,
                'website_id' => $websiteId,
                'website_code' => $websiteCode,
                'website_name' => (string) $website->getName(),
                'store_id' => $storeIds[0] ?? 0,
                'store_ids' => $storeIds,
                'origin_country' => $this->getOriginCountry($scopeType, $websiteId),
                'database_country' => $this->getDatabaseCountry($scopeType, $websiteId),
                'trade_registry_number' => trim((string) ($this->scopeConfig->getValue('ebsis_compliance/registration/trade_registry_number', $scopeType, $websiteId) ?? '')),
                'base_url' => $baseUrl,
            ]
        );
    }

    /**
     * @return array<string, string>
     */
    private function collectPaymentMappings(int $storeId, string $scopeType, int $scopeId): array
    {
        $mappings = [];
        try {
            foreach ($this->paymentMethodList->getActiveList($storeId) as $method) {
                $code = strtolower(trim((string) $method->getCode()));
                if ($code !== '') {
                    $mappings[$code] = self::DEFAULT_PAYMENT_MAP[$code] ?? 'CREDIT_CARD';
                }
            }
        } catch (\Throwable) {
            $paymentConfig = $this->scopeConfig->getValue('payment', $scopeType, $scopeId);
            if (is_array($paymentConfig)) {
                foreach ($paymentConfig as $code => $settings) {
                    if (is_array($settings) && !empty($settings['active'])) {
                        $lower = strtolower((string) $code);
                        $mappings[$lower] = self::DEFAULT_PAYMENT_MAP[$lower] ?? 'CREDIT_CARD';
                    }
                }
            }
        }

        $overrides = (string) ($this->scopeConfig->getValue('ebsis_compliance/registration/payment_providers_override', $scopeType, $scopeId) ?? '');
        foreach (preg_split('/\r\n|\r|\n/', $overrides) ?: [] as $line) {
            $clean = trim($line);
            if ($clean !== '') {
                $mappings[strtolower($clean)] = $clean;
            }
        }

        return $mappings;
    }

    /**
     * @return array<string, string>
     */
    private function collectCarrierMappings(string $scopeType, int $scopeId): array
    {
        $mappings = [];
        try {
            $storeParam = $scopeType === ScopeInterface::SCOPE_STORE ? $scopeId : null;
            foreach (array_keys($this->shippingConfig->getActiveCarriers($storeParam)) as $carrierCode) {
                $code = strtolower((string) $carrierCode);
                $mappings[$code] = strtoupper($code);
            }
        } catch (\Throwable) {
            $carriersConfig = $this->scopeConfig->getValue('carriers', $scopeType, $scopeId);
            if (is_array($carriersConfig)) {
                foreach ($carriersConfig as $code => $settings) {
                    if (is_array($settings) && !empty($settings['active'])) {
                        $lower = strtolower((string) $code);
                        $mappings[$lower] = strtoupper($lower);
                    }
                }
            }
        }

        $overrides = (string) ($this->scopeConfig->getValue('ebsis_compliance/registration/shipping_providers_override', $scopeType, $scopeId) ?? '');
        foreach (preg_split('/\r\n|\r|\n/', $overrides) ?: [] as $line) {
            $clean = trim($line);
            if ($clean !== '') {
                $mappings[strtolower($clean)] = $clean;
            }
        }

        return $mappings;
    }

    /**
     * @return int[]
     */
    private function getWebsiteStoreIds(int $websiteId): array
    {
        $ids = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            if ((int) $store->getWebsiteId() === $websiteId) {
                $ids[] = (int) $store->getId();
            }
        }
        return $ids;
    }

    private function isStoreActiveAndEnabled(StoreInterface $store): bool
    {
        return (bool) $store->getIsActive()
            && $this->isEnabledForScope(ScopeInterface::SCOPE_STORE, (int) $store->getId());
    }

    private function isEnabledForScope(string $scopeType, int $scopeId): bool
    {
        return $this->scopeConfig->isSetFlag(
            'ebsis_compliance/general/enabled',
            $scopeType,
            $scopeId
        );
    }

    private function getRoleForScope(string $scopeType, int $scopeId): string
    {
        $role = (string) $this->scopeConfig->getValue(
            'ebsis_compliance/general/role',
            $scopeType,
            $scopeId
        );

        return in_array($role, StoreContext::VALID_ROLES, true)
            ? $role
            : Role::ROLE_HS;
    }

    private function getOriginCountry(string $scopeType, int $scopeId): string
    {
        $country = (string) ($this->scopeConfig->getValue(
            'ebsis_compliance/general/origin_country',
            $scopeType,
            $scopeId
        ) ?: $this->scopeConfig->getValue(
            'general/country/default',
            $scopeType,
            $scopeId
        ) ?: 'TR');

        return strtoupper(trim($country));
    }

    private function getDatabaseCountry(string $scopeType, int $scopeId): string
    {
        $country = (string) ($this->scopeConfig->getValue(
            'ebsis_compliance/registration/database_country',
            $scopeType,
            $scopeId
        ) ?? '');

        return strtoupper(trim($country));
    }

    private function getInfrastructureProvider(string $scopeType, int $scopeId): string
    {
        $provider = trim((string) ($this->scopeConfig->getValue(
            'ebsis_compliance/registration/infrastructure_provider',
            $scopeType,
            $scopeId
        ) ?? ''));

        return $provider !== '' ? $provider : 'Magento 2 / Adobe Commerce';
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

    private function resolveStoreBaseUrl(StoreInterface $store): string
    {
        if ($store instanceof Store) {
            try {
                return (string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, true);
            } catch (\Throwable) {
                // Fall back to ScopeConfig
            }
        }

        $storeId = (int) $store->getId();
        return (string) ($this->scopeConfig->getValue('web/secure/base_url', ScopeInterface::SCOPE_STORE, $storeId)
            ?: $this->scopeConfig->getValue('web/unsecure/base_url', ScopeInterface::SCOPE_STORE, $storeId)
            ?: '');
    }

    private function resolveStoreDomain(StoreInterface $store): string
    {
        return $this->extractDomain($this->resolveStoreBaseUrl($store));
    }

    private function resolveStoreCurrency(StoreInterface $store): string
    {
        $storeId = (int) $store->getId();
        return strtoupper((string) (
            $this->scopeConfig->getValue('currency/options/default', ScopeInterface::SCOPE_STORE, $storeId)
            ?: $this->scopeConfig->getValue('currency/options/base', ScopeInterface::SCOPE_STORE, $storeId)
            ?: 'TRY'
        ));
    }

    private function extractDomain(string $url): string
    {
        if ($url === '') {
            return '';
        }

        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? strtolower($host) : '';
    }
}
