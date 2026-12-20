<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Cron;

use Ebsis\Compliance\Model\ComplianceService;
use Psr\Log\LoggerInterface;

/**
 * Daily cron job (`ebsis_compliance_check_changes`) that captures configuration snapshots
 * across all active Magento Websites / Store Views and logs 30-day ETBIS change events.
 */
class CheckChangesJob
{
    public function __construct(
        private readonly ComplianceService $complianceService,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        try {
            $summary = $this->complianceService->detectChangesForAllActiveStores();
            $totalDetected = array_sum($summary);

            if ($totalDetected > 0) {
                $this->logger->warning(
                    sprintf(
                        'Ebsis_Compliance: Detected %d ETBIS-reportable configuration change(s) across %d store scope(s). Report via e-Devlet within 30 days.',
                        $totalDetected,
                        count($summary)
                    ),
                    ['stores' => $summary]
                );
            } else {
                $this->logger->info(
                    sprintf(
                        'Ebsis_Compliance: Daily configuration snapshot check completed across %d active store scope(s) with no pending diffs.',
                        count($summary)
                    )
                );
            }
        } catch (\Throwable $e) {
            $this->logger->error(
                'Ebsis_Compliance: CheckChangesJob failed: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }
}
