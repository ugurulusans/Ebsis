<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Block\Adminhtml\Compliance;

use Ebsis\Compliance\Model\ComplianceServiceProvider;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

/**
 * ViewModel/Block providing Quick Start checklist, multi-store summaries, deadlines,
 * pending 30-day changes, AHS vendor provider status, template overrides, report archives,
 * and update status to `view/adminhtml/templates/dashboard.phtml`.
 *
 * Uses ComplianceServiceProvider so missing `ebsis/core` never triggers a DI fatal error.
 */
class Dashboard extends Template
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly ComplianceServiceProvider $complianceServiceProvider,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function isCoreAvailable(): bool
    {
        return $this->complianceServiceProvider->isCoreAvailable();
    }

    public function getCoreMissingMessage(): string
    {
        return $this->complianceServiceProvider->getCoreMissingMessage();
    }

    /**
     * @return array<int, array{key: string, status: string, icon: string, title: string, detail: string, action_label: ?string}>
     */
    public function getComplianceChecklist(): array
    {
        if (!$this->isCoreAvailable()) {
            return [[
                'key' => 'core_package',
                'status' => 'error',
                'icon' => '❌',
                'title' => 'Eklenti Çekirdek Paketi (ebsis-core)',
                'detail' => $this->getCoreMissingMessage(),
                'action_label' => null,
            ]];
        }

        return $this->complianceServiceProvider->get()->buildComplianceChecklist();
    }

    /**
     * @return array<string, mixed>
     */
    public function getVendorProviderStatus(): array
    {
        if (!$this->isCoreAvailable()) {
            return [];
        }

        return $this->complianceServiceProvider->get()->getVendorProviderStatus();
    }

    public function hasAhsStore(): bool
    {
        foreach ($this->getStoreHierarchy() as $store) {
            if (($store['role'] ?? '') === 'ahs' && !empty($store['enabled'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getTemplateOverview(): array
    {
        if (!$this->isCoreAvailable()) {
            return [];
        }

        return $this->complianceServiceProvider->get()->getTemplateOverview();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getStoreHierarchy(): array
    {
        if (!$this->isCoreAvailable()) {
            return [];
        }

        return $this->complianceServiceProvider->get()->getStoreHierarchySummary();
    }

    public function getScopeMode(): string
    {
        if (!$this->isCoreAvailable()) {
            return 'store_view';
        }

        return $this->complianceServiceProvider->get()->getGlobalScopeMode();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getPendingChangeEvents(): array
    {
        if (!$this->isCoreAvailable()) {
            return [];
        }

        return $this->complianceServiceProvider->get()->getPendingChangeEvents(null, 50);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getUpcomingReminders(): array
    {
        if (!$this->isCoreAvailable()) {
            return [];
        }

        return $this->complianceServiceProvider->get()->getAllUpcomingReminders();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getRecentArchives(): array
    {
        if (!$this->isCoreAvailable()) {
            return [];
        }

        return $this->complianceServiceProvider->get()->getRecentArchives(null, 15);
    }

    /**
     * @return array<string, mixed>
     */
    public function getInstalledPackageMeta(): array
    {
        if (!$this->isCoreAvailable()) {
            return ['package' => 'ebsis/magento2-compliance', 'version' => '0.1.0'];
        }

        return $this->complianceServiceProvider->get()->getInstalledPackageMeta();
    }

    /**
     * @return array<string, mixed>
     */
    public function getLastUpdateCheck(): array
    {
        if (!$this->isCoreAvailable()) {
            return [];
        }

        return $this->complianceServiceProvider->get()->getLastUpdateCheck();
    }

    public function getExportUrl(): string
    {
        return $this->getUrl('ebsis/compliance/exportcsv');
    }

    public function getValidateUrl(): string
    {
        return $this->getUrl('ebsis/compliance/validatecsv');
    }

    public function getUploadTemplateUrl(): string
    {
        return $this->getUrl('ebsis/compliance/uploadtemplate');
    }

    public function getScanQrUrl(): string
    {
        return $this->getUrl('ebsis/compliance/scanqr');
    }

    public function getConfigUrl(): string
    {
        return $this->getUrl('adminhtml/system_config/edit', ['section' => 'ebsis_compliance']);
    }

    public function getDefaultExportYear(): string
    {
        return (string) ((int) date('Y') - 1);
    }
}
