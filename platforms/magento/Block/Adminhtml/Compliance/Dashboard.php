<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Block\Adminhtml\Compliance;

use Ebsis\Compliance\Adapter\ConfigStorageAdapter;
use Ebsis\Compliance\Adapter\StoreContextResolver;
use Ebsis\Compliance\Model\ComplianceService;
use Ebsis\Core\Models\ReminderItem;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

/**
 * ViewModel/Block providing multi-store summaries, deadlines, pending 30-day changes,
 * report archives, and update status to `view/adminhtml/templates/dashboard.phtml`.
 */
class Dashboard extends Template
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly StoreContextResolver $storeContextResolver,
        private readonly ConfigStorageAdapter $configStorageAdapter,
        private readonly ComplianceService $complianceService,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getStoreHierarchy(): array
    {
        return $this->storeContextResolver->getStoreHierarchySummary();
    }

    public function getScopeMode(): string
    {
        return $this->storeContextResolver->getGlobalScopeMode();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getPendingChangeEvents(): array
    {
        return $this->configStorageAdapter->getPendingChangeEvents(null, 50);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getUpcomingReminders(): array
    {
        $items = [];
        foreach ($this->storeContextResolver->getActiveStores() as $store) {
            foreach ($this->complianceService->getRemindersForStore($store) as $reminder) {
                if ($reminder instanceof ReminderItem) {
                    $items[] = $reminder->toArray();
                }
            }
        }

        usort(
            $items,
            static fn (array $a, array $b): int => strcmp((string) ($a['due_at'] ?? ''), (string) ($b['due_at'] ?? ''))
        );

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getRecentArchives(): array
    {
        return $this->configStorageAdapter->getRecentArchives(null, 15);
    }

    /**
     * @return array<string, mixed>
     */
    public function getInstalledPackageMeta(): array
    {
        return $this->complianceService->getInstalledPackageMeta();
    }

    /**
     * @return array<string, mixed>
     */
    public function getLastUpdateCheck(): array
    {
        return $this->complianceService->getLastUpdateCheck();
    }

    public function getExportUrl(): string
    {
        return $this->getUrl('ebsis/compliance/exportcsv');
    }

    public function getValidateUrl(): string
    {
        return $this->getUrl('ebsis/compliance/validatecsv');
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
