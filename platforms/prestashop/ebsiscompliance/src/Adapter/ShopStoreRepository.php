<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Adapter;

if (!interface_exists(\Ebsis\Core\Contracts\StoreRepositoryInterface::class, false)) {
    return;
}

use Configuration;
use Ebsis\Core\Contracts\StoreRepositoryInterface;
use Ebsis\Core\Models\StoreContext;
use Ebsis\PrestaShop\Support\ShopIdentity;
use Ebsis\PrestaShop\Support\ShopKey;
use Shop;

/**
 * Maps PrestaShop shops to StoreContext records.
 * Honours Shop::CONTEXT_SHOP, Shop::CONTEXT_GROUP and Shop::CONTEXT_ALL.
 */
final class ShopStoreRepository implements StoreRepositoryInterface
{
    public function getStores(): array
    {
        return $this->mapShops(Shop::getShops(false));
    }

    public function getStore(string $storeKey): ?StoreContext
    {
        try {
            $shopId = ShopKey::toShopId($storeKey);
        } catch (\InvalidArgumentException) {
            return null;
        }

        $shop = new Shop($shopId);
        if (!\Validate::isLoadedObject($shop)) {
            return null;
        }

        return $this->toContext($shop);
    }

    public function getActiveStores(): array
    {
        $ids = ShopKey::shopIdsInContext();
        $stores = [];
        foreach ($ids as $shopId) {
            $shop = new Shop($shopId);
            if (\Validate::isLoadedObject($shop) && (int) $shop->active === 1) {
                $stores[] = $this->toContext($shop);
            }
        }

        return $stores;
    }

    /**
     * @param array<int, array<string, mixed>>|false $shops
     * @return list<StoreContext>
     */
    private function mapShops(array|false $shops): array
    {
        if (!is_array($shops)) {
            return [];
        }

        $allowed = ShopKey::shopIdsInContext();
        $context = Shop::getContext();
        $stores = [];

        foreach ($shops as $row) {
            $shopId = (int) ($row['id_shop'] ?? 0);
            if ($shopId <= 0) {
                continue;
            }
            if ($context !== Shop::CONTEXT_ALL && $allowed !== [] && !in_array($shopId, $allowed, true)) {
                continue;
            }
            $shop = new Shop($shopId);
            if (\Validate::isLoadedObject($shop)) {
                $stores[] = $this->toContext($shop);
            }
        }

        return $stores;
    }

    private function toContext(Shop $shop): StoreContext
    {
        $shopId = (int) $shop->id;
        $groupId = (int) $shop->id_shop_group;
        $domain = (string) Configuration::get('PS_SHOP_DOMAIN', null, $groupId, $shopId);
        if ($domain === '') {
            $domain = (string) $shop->domain;
        }
        $sslDomain = (string) Configuration::get('PS_SHOP_DOMAIN_SSL', null, $groupId, $shopId);
        $currencyId = (int) Configuration::get('PS_CURRENCY_DEFAULT', null, $groupId, $shopId);
        $currency = new \Currency($currencyId);
        $identity = ShopIdentity::forShop($shopId);
        $langId = (int) Configuration::get('PS_LANG_DEFAULT', null, $groupId, $shopId);
        $databaseCountry = (string) Configuration::get('EBSIS_DATABASE_COUNTRY', null, $groupId, $shopId);
        if ($databaseCountry === '') {
            $databaseCountry = $identity['database_country'];
        }

        $storeKey = ShopKey::fromShopId($shopId);
        $role = (string) Configuration::get('EBSIS_ROLE', null, $groupId, $shopId);
        if ($role === '' || !in_array($role, StoreContext::VALID_ROLES, true)) {
            $role = StoreContext::ROLE_HS;
        }

        $paymentMappings = Configuration::get('EBSIS_PAYMENT_MAPPINGS', null, $groupId, $shopId);
        $carrierMappings = Configuration::get('EBSIS_CARRIER_MAPPINGS', null, $groupId, $shopId);
        $mobileApps = Configuration::get('EBSIS_MOBILE_APPS', null, $groupId, $shopId);

        return StoreContext::fromArray([
            'storeKey' => $storeKey,
            'name' => $identity['shop_name'] !== '' ? $identity['shop_name'] : (string) $shop->name,
            'domain' => $domain !== '' ? $domain : (string) $shop->domain,
            'vknTckn' => (string) Configuration::get('EBSIS_VKN_TCKN', null, $groupId, $shopId),
            'mersis' => (string) Configuration::get('EBSIS_MERSIS', null, $groupId, $shopId),
            'kep' => (string) Configuration::get('EBSIS_KEP', null, $groupId, $shopId),
            'role' => $role,
            'baseCurrency' => \Validate::isLoadedObject($currency) ? (string) $currency->iso_code : 'TRY',
            'paymentMappings' => $this->decodeMap($paymentMappings),
            'carrierMappings' => $this->decodeMap($carrierMappings),
            'infrastructureProvider' => (string) Configuration::get('EBSIS_INFRASTRUCTURE_PROVIDER', null, $groupId, $shopId),
            'mobileApps' => $this->decodeList($mobileApps),
            'active' => (int) $shop->active === 1,
            'parentScopeKey' => 'ps:group:' . $groupId,
            'metadata' => [
                'id_shop' => $shopId,
                'id_shop_group' => $groupId,
                'ssl_domain' => $sslDomain !== '' ? $sslDomain : $identity['ssl_domain'],
                'country' => $identity['database_country'] !== '' ? $identity['database_country'] : 'TR',
                'database_country' => $databaseCountry !== '' ? strtoupper($databaseCountry) : $identity['database_country'],
                'shop_name' => $identity['shop_name'],
                'shop_email' => $identity['shop_email'],
                'shop_details' => $identity['shop_details'],
                'shop_phone' => $identity['shop_phone'],
                'shop_address' => $identity['shop_address'],
                'locale' => (string) \Language::getIsoById($langId),
                'theme' => (string) $shop->theme_name,
                'platform' => 'prestashop',
            ],
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function decodeMap(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return list<string>
     */
    private function decodeList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_map('strval', $value));
        }
        if (!is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
    }
}
