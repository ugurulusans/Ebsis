<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Cron;

use Ebsis\Compliance\Model\ComplianceService;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Psr\Log\LoggerInterface;

/**
 * Daily cron job (`ebsis_compliance_check_updates`) that queries the signed EBSIS release
 * manifest for regulatory template or module updates. Updates are never self-installed;
 * administrators upgrade via Composer and `bin/magento setup:upgrade`.
 */
class CheckUpdatesJob
{
    public function __construct(
        private readonly ComplianceService $complianceService,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $enabled = $this->scopeConfig->isSetFlag(
            'ebsis_compliance/updates/auto_check_enabled',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            0
        );

        if (!$enabled) {
            return;
        }

        try {
            $result = $this->complianceService->checkForUpdates();

            if (!empty($result['update_available'])) {
                $this->logger->warning(
                    sprintf(
                        'Ebsis_Compliance: New version %s available on "%s" channel (installed: %s). Run composer update ebsis/magento2-compliance && bin/magento setup:upgrade.',
                        (string) ($result['latest_version'] ?? ''),
                        (string) ($result['channel'] ?? 'stable'),
                        (string) ($result['installed_version'] ?? '0.1.0')
                    ),
                    ['update' => $result]
                );
            }
        } catch (\Throwable $e) {
            $this->logger->error(
                'Ebsis_Compliance: CheckUpdatesJob failed: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }
}
