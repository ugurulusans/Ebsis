<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Observer;

use Ebsis\Compliance\Adapter\StoreContextResolver;
use Ebsis\Compliance\Model\ComplianceService;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Observes changes to `payment`, `carriers`, `web`, and `ebsis_compliance` system config sections.
 * Immediately triggers snapshot diffing and warns the admin about the statutory 30-day ETBIS
 * e-Devlet notification deadline.
 */
class ConfigChangedObserver implements ObserverInterface
{
    public function __construct(
        private readonly ComplianceService $complianceService,
        private readonly StoreContextResolver $storeContextResolver,
        private readonly StoreManagerInterface $storeManager,
        private readonly ManagerInterface $messageManager,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        try {
            $websiteId = (int) ($observer->getData('website') ?? 0);
            $storeId = (int) ($observer->getData('store') ?? 0);

            $targetStoreKeys = $this->resolveAffectedStoreKeys($websiteId, $storeId);
            $totalEvents = 0;

            foreach ($targetStoreKeys as $storeKey) {
                $events = $this->complianceService->detectChangesForStore($storeKey);
                $totalEvents += count($events);
            }

            if ($totalEvents > 0) {
                $this->messageManager->addWarningMessage(
                    __(
                        'Configuration change detected affecting ETBIS fields. Please report via e-Devlet within 30 days.'
                    )
                );
                $this->logger->warning(
                    sprintf(
                        'Ebsis_Compliance: Admin config save triggered %d ETBIS 30-day change event(s) for scopes: %s.',
                        $totalEvents,
                        implode(', ', $targetStoreKeys)
                    )
                );
            }
        } catch (\Throwable $e) {
            $this->logger->error(
                'Ebsis_Compliance: ConfigChangedObserver error: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }

    /**
     * @return string[]
     */
    private function resolveAffectedStoreKeys(int $websiteId, int $storeId): array
    {
        if ($storeId > 0) {
            try {
                $store = $this->storeManager->getStore($storeId);
                return [StoreContextResolver::PREFIX_STORE . $store->getCode()];
            } catch (\Throwable) {
                return [StoreContextResolver::PREFIX_STORE . $storeId];
            }
        }

        if ($websiteId > 0) {
            try {
                $website = $this->storeManager->getWebsite($websiteId);
                $keys = [StoreContextResolver::PREFIX_WEBSITE . $website->getCode()];
                foreach ($this->storeManager->getStores(false) as $store) {
                    if ((int) $store->getWebsiteId() === $websiteId) {
                        $keys[] = StoreContextResolver::PREFIX_STORE . $store->getCode();
                    }
                }
                return array_values(array_unique($keys));
            } catch (\Throwable) {
                return [StoreContextResolver::PREFIX_WEBSITE . $websiteId];
            }
        }

        $activeKeys = [];
        foreach ($this->storeContextResolver->getActiveStores() as $store) {
            $activeKeys[] = $store->storeKey;
        }

        return $activeKeys !== [] ? $activeKeys : [StoreContextResolver::KEY_DEFAULT];
    }
}
