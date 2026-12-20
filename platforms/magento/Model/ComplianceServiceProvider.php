<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Model;

use Magento\Framework\ObjectManagerInterface;

/**
 * Core-safe lazy provider for ComplianceService.
 *
 * Adminhtml controllers inject this lightweight class (which has zero Ebsis\Core\*
 * constructor dependencies) so they can check `isCoreAvailable()` BEFORE Magento DI
 * attempts to instantiate `ComplianceService` or any `ebsis/core` contract adapter.
 */
class ComplianceServiceProvider
{
    public const CORE_MISSING_MESSAGE = 'Eklenti paketi eksik yüklenmiş. Lütfen tam kurulum paketini veya `composer require ebsis/core` adımını tamamlayın.';

    public function __construct(
        private readonly ObjectManagerInterface $objectManager
    ) {
    }

    public function isCoreAvailable(): bool
    {
        if (function_exists('ebsis_compliance_core_available')) {
            return ebsis_compliance_core_available();
        }

        if (defined('EBSIS_MAGENTO_CORE_AVAILABLE')) {
            return (bool) constant('EBSIS_MAGENTO_CORE_AVAILABLE');
        }

        return class_exists('Ebsis\\Core\\Services\\ComplianceCalendar');
    }

    public function getCoreMissingMessage(): string
    {
        if (function_exists('ebsis_compliance_core_missing_message')) {
            return ebsis_compliance_core_missing_message();
        }

        if (defined('EBSIS_MAGENTO_CORE_MISSING_MESSAGE')) {
            return (string) constant('EBSIS_MAGENTO_CORE_MISSING_MESSAGE');
        }

        return self::CORE_MISSING_MESSAGE;
    }

    public function get(): ComplianceService
    {
        if (!$this->isCoreAvailable()) {
            throw new \RuntimeException($this->getCoreMissingMessage());
        }

        $service = $this->objectManager->get(ComplianceService::class);
        if (!$service instanceof ComplianceService) {
            throw new \RuntimeException($this->getCoreMissingMessage());
        }

        return $service;
    }
}
