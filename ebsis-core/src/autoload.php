<?php

declare(strict_types=1);

/**
 * Composer gerektirmeyen bagimsiz PSR-4 autoloader (Ebsis\Core\).
 *
 * WordPress, OpenCart ve PrestaShop gibi Composer olmadan paketlenebilen
 * kurulumlarda `require_once __DIR__ . '/path/to/ebsis-core/src/autoload.php';`
 * seklinde dogrudan kullanilabilir.
 */
if (!defined('EBSIS_CORE_AUTOLOADER_REGISTERED')) {
    define('EBSIS_CORE_AUTOLOADER_REGISTERED', true);
    define('EBSIS_CORE_VERSION', '0.1.0');
    define('EBSIS_CORE_ROOT', dirname(__DIR__));

    spl_autoload_register(static function (string $class): void {
        $prefix = 'Ebsis\\Core\\';
        $prefixLength = strlen($prefix);

        if (strncmp($prefix, $class, $prefixLength) !== 0) {
            return;
        }

        $relativeClass = substr($class, $prefixLength);
        $file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    });
}
