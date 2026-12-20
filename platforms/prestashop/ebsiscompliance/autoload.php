<?php
/**
 * Fallback autoloader for the PrestaShop module when Composer vendor/ is absent.
 * Loads Ebsis\PrestaShop\ from src/ and ebsis-core via Composer, packaged vendor, or monorepo paths.
 */
declare(strict_types=1);

if (!defined('_PS_VERSION_') && PHP_SAPI !== 'cli') {
    exit;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Ebsis\\PrestaShop\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    $path = __DIR__ . '/src/' . $relative;
    if (is_file($path)) {
        require_once $path;
    }
});

if (!interface_exists(\Ebsis\Core\Contracts\StoreRepositoryInterface::class, false)) {
    $candidates = [
        __DIR__ . '/vendor/autoload.php',
        __DIR__ . '/vendor/ebsis/core/src/autoload.php',
        __DIR__ . '/ebsis-core/src/autoload.php',
        dirname(__DIR__, 2) . '/ebsis-core/src/autoload.php',
        dirname(__DIR__, 3) . '/ebsis-core/src/autoload.php',
        dirname(__DIR__, 4) . '/ebsis-core/src/autoload.php',
    ];

    if (defined('_PS_ROOT_DIR_')) {
        $candidates[] = _PS_ROOT_DIR_ . '/modules/ebsiscompliance/vendor/autoload.php';
        $candidates[] = _PS_ROOT_DIR_ . '/modules/ebsiscompliance/vendor/ebsis/core/src/autoload.php';
        $candidates[] = _PS_ROOT_DIR_ . '/ebsis-core/src/autoload.php';
        $candidates[] = _PS_ROOT_DIR_ . '/vendor/autoload.php';
        $candidates[] = _PS_ROOT_DIR_ . '/vendor/ebsis/core/src/autoload.php';
        $candidates[] = dirname(_PS_ROOT_DIR_) . '/ebsis-core/src/autoload.php';
    }

    foreach ($candidates as $loader) {
        if (interface_exists(\Ebsis\Core\Contracts\StoreRepositoryInterface::class, false)) {
            break;
        }
        if (is_file($loader)) {
            require_once $loader;
        }
    }
}
