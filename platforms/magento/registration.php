<?php

declare(strict_types=1);

use Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(
    ComponentRegistrar::MODULE,
    'Ebsis_Compliance',
    __DIR__
);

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
