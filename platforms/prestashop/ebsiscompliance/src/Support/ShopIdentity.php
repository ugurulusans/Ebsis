<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Support;

use Configuration;
use Country;
use Shop;
use Validate;

/**
 * Reads PrestaShop shop settings used to prefill ETBİS identity fields.
 */
final class ShopIdentity
{
    /**
     * @return array{
     *   shop_name: string,
     *   domain: string,
     *   ssl_domain: string,
     *   shop_email: string,
     *   shop_details: string,
     *   database_country: string,
     *   shop_phone: string,
     *   shop_address: string
     * }
     */
    public static function forShop(int $shopId): array
    {
        $scope = ShopKey::scopeFromShopId($shopId);
        $groupId = $scope['id_shop_group'];
        $shop = new Shop($shopId);

        $domain = (string) Configuration::get('PS_SHOP_DOMAIN', null, $groupId, $shopId);
        if ($domain === '' && Validate::isLoadedObject($shop)) {
            $domain = (string) $shop->domain;
        }

        $details = self::decodeShopDetails(
            Configuration::get('PS_SHOP_DETAILS', null, $groupId, $shopId)
        );
        $addressParts = array_filter([
            (string) Configuration::get('PS_SHOP_ADDR1', null, $groupId, $shopId),
            (string) Configuration::get('PS_SHOP_ADDR2', null, $groupId, $shopId),
            (string) Configuration::get('PS_SHOP_CODE', null, $groupId, $shopId),
            (string) Configuration::get('PS_SHOP_CITY', null, $groupId, $shopId),
        ], static fn (string $part): bool => trim($part) !== '');

        return [
            'shop_name' => Validate::isLoadedObject($shop)
                ? (string) $shop->name
                : (string) Configuration::get('PS_SHOP_NAME', null, $groupId, $shopId),
            'domain' => $domain,
            'ssl_domain' => (string) Configuration::get('PS_SHOP_DOMAIN_SSL', null, $groupId, $shopId),
            'shop_email' => (string) Configuration::get('PS_SHOP_EMAIL', null, $groupId, $shopId),
            'shop_details' => $details !== '' ? $details : implode(', ', $addressParts),
            'database_country' => self::countryIso($shopId),
            'shop_phone' => (string) Configuration::get('PS_SHOP_PHONE', null, $groupId, $shopId),
            'shop_address' => implode(', ', $addressParts),
        ];
    }

    public static function countryIso(int $shopId): string
    {
        $scope = ShopKey::scopeFromShopId($shopId);
        $countryId = (int) Configuration::get(
            'PS_COUNTRY_DEFAULT',
            null,
            $scope['id_shop_group'],
            $scope['id_shop']
        );
        if ($countryId <= 0) {
            return '';
        }

        $country = new Country($countryId);
        if (!Validate::isLoadedObject($country)) {
            return '';
        }

        return strtoupper(substr(trim((string) $country->iso_code), 0, 2));
    }

    public static function prefillDatabaseCountry(int $shopId): void
    {
        $scope = ShopKey::scopeFromShopId($shopId);
        $existing = (string) Configuration::get(
            'EBSIS_DATABASE_COUNTRY',
            null,
            $scope['id_shop_group'],
            $scope['id_shop']
        );
        if ($existing !== '') {
            return;
        }

        $iso = self::countryIso($shopId);
        if ($iso === '') {
            return;
        }

        Configuration::updateValue(
            'EBSIS_DATABASE_COUNTRY',
            $iso,
            false,
            $scope['id_shop_group'],
            $scope['id_shop']
        );
    }

    private static function decodeShopDetails(mixed $raw): string
    {
        if (is_array($raw)) {
            return self::flattenDetails($raw);
        }
        if (!is_string($raw) || trim($raw) === '') {
            return '';
        }

        $json = json_decode($raw, true);
        if (is_array($json)) {
            return self::flattenDetails($json);
        }

        $unserialized = @unserialize($raw, ['allowed_classes' => false]);
        if (is_array($unserialized)) {
            return self::flattenDetails($unserialized);
        }

        return trim($raw);
    }

    /**
     * @param array<mixed> $details
     */
    private static function flattenDetails(array $details): string
    {
        $parts = [];
        foreach ($details as $value) {
            if (is_array($value)) {
                $nested = self::flattenDetails($value);
                if ($nested !== '') {
                    $parts[] = $nested;
                }
                continue;
            }
            $text = trim((string) $value);
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return implode(', ', $parts);
    }
}
