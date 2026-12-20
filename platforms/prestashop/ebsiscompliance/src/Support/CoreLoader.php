<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Support;

final class CoreLoader
{
    public static function boot(): bool
    {
        $autoload = dirname(__DIR__, 2) . '/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }

        return self::isAvailable();
    }

    public static function isAvailable(): bool
    {
        return interface_exists(\Ebsis\Core\Contracts\StoreRepositoryInterface::class)
            && interface_exists(\Ebsis\Core\Contracts\OrderProviderInterface::class)
            && interface_exists(\Ebsis\Core\Contracts\ConfigStorageInterface::class);
    }
}
