<?php

declare(strict_types=1);

use Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(
    ComponentRegistrar::MODULE,
    'Ebsis_Compliance',
    __DIR__
);

if (!defined('EBSIS_MAGENTO_CORE_MISSING_MESSAGE')) {
    define(
        'EBSIS_MAGENTO_CORE_MISSING_MESSAGE',
        'Eklenti paketi eksik yüklenmiş. Lütfen tam kurulum paketini veya `composer require ebsis/core` adımını tamamlayın.'
    );
}

// Fallback autoloader when installed outside Composer (bundled lib/ or monorepo sibling)
if (!class_exists(\Ebsis\Core\Services\ComplianceCalendar::class)) {
    $fallbackPaths = [
        __DIR__ . '/lib/ebsis-core/src/autoload.php',
        dirname(__DIR__, 2) . '/ebsis-core/src/autoload.php',
    ];
    foreach ($fallbackPaths as $autoloadPath) {
        if (is_file($autoloadPath)) {
            require_once $autoloadPath;
            break;
        }
    }
}

if (!defined('EBSIS_MAGENTO_CORE_AVAILABLE')) {
    define(
        'EBSIS_MAGENTO_CORE_AVAILABLE',
        class_exists(\Ebsis\Core\Services\ComplianceCalendar::class)
    );
}

if (!function_exists('ebsis_compliance_core_available')) {
    function ebsis_compliance_core_available(): bool
    {
        if (defined('EBSIS_MAGENTO_CORE_AVAILABLE')) {
            return (bool) constant('EBSIS_MAGENTO_CORE_AVAILABLE');
        }

        return class_exists('Ebsis\\Core\\Services\\ComplianceCalendar');
    }
}

if (!function_exists('ebsis_compliance_core_missing_message')) {
    function ebsis_compliance_core_missing_message(): string
    {
        if (defined('EBSIS_MAGENTO_CORE_MISSING_MESSAGE')) {
            return (string) constant('EBSIS_MAGENTO_CORE_MISSING_MESSAGE');
        }

        return 'Eklenti paketi eksik yüklenmiş. Lütfen tam kurulum paketini veya `composer require ebsis/core` adımını tamamlayın.';
    }
}
