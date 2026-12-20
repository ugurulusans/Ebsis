<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Support;

use Shop;

final class ShopKey
{
    public const GLOBAL_SCOPE = '__global__';

    public static function fromShopId(int $shopId): string
    {
        return 'ps:shop:' . $shopId;
    }

    public static function isGlobal(string $storeKey): bool
    {
        return $storeKey === self::GLOBAL_SCOPE;
    }

    public static function toShopId(string $storeKey): int
    {
        if (self::isGlobal($storeKey)) {
            return 0;
        }

        if (preg_match('/^ps:shop:(\d+)$/', $storeKey, $matches) === 1) {
            return (int) $matches[1];
        }

        if (preg_match('/^shop_(\d+)$/', $storeKey, $matches) === 1) {
            return (int) $matches[1];
        }

        if (ctype_digit($storeKey)) {
            return (int) $storeKey;
        }

        throw new \InvalidArgumentException('Unknown PrestaShop store key: ' . $storeKey);
    }

    /**
     * @return array{id_shop:int,id_shop_group:int}
     */
    public static function scopeFromShopId(int $shopId): array
    {
        $shop = new Shop($shopId);

        return [
            'id_shop' => $shopId,
            'id_shop_group' => (int) $shop->id_shop_group,
        ];
    }

    /**
     * Configuration / snapshot scope. `__global__` maps to PrestaShop global storage.
     *
     * @return array{id_shop:?int,id_shop_group:?int,global:bool}
     */
    public static function storageScope(string $storeKey): array
    {
        if (self::isGlobal($storeKey)) {
            return [
                'id_shop' => null,
                'id_shop_group' => null,
                'global' => true,
            ];
        }

        $scope = self::scopeFromShopId(self::toShopId($storeKey));

        return [
            'id_shop' => $scope['id_shop'],
            'id_shop_group' => $scope['id_shop_group'],
            'global' => false,
        ];
    }

    /**
     * Shop identifiers visible in the current multistore context.
     *
     * @return list<int>
     */
    public static function shopIdsInContext(): array
    {
        $context = Shop::getContext();

        if ($context === Shop::CONTEXT_SHOP) {
            return [(int) Shop::getContextShopID(true)];
        }

        if ($context === Shop::CONTEXT_GROUP) {
            $groupId = (int) Shop::getContextShopGroupID(true);
            $shops = Shop::getShops(true, $groupId, true);

            return array_map('intval', is_array($shops) ? $shops : []);
        }

        $shops = Shop::getShops(true, null, true);

        return array_map('intval', is_array($shops) ? $shops : []);
    }

    public static function contextLabel(): string
    {
        return match (Shop::getContext()) {
            Shop::CONTEXT_SHOP => 'Shop::CONTEXT_SHOP',
            Shop::CONTEXT_GROUP => 'Shop::CONTEXT_GROUP',
            default => 'Shop::CONTEXT_ALL',
        };
    }
}
