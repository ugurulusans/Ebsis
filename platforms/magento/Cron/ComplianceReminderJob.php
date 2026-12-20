<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Cron;

use Ebsis\Compliance\Adapter\StoreContextResolver;
use Ebsis\Compliance\Model\ComplianceService;
use Ebsis\Core\Models\ReminderItem;
use Psr\Log\LoggerInterface;

/**
 * Daily cron job (`ebsis_compliance_reminders`) that checks upcoming/overdue
 * March 31 annual export deadlines, monthly AHS/infrastructure deadlines, and
 * 30-day e-Devlet change notification windows.
 */
class ComplianceReminderJob
{
    public function __construct(
        private readonly StoreContextResolver $storeContextResolver,
        private readonly ComplianceService $complianceService,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        try {
            $stores = $this->storeContextResolver->getActiveStores();
            $urgentCount = 0;

            foreach ($stores as $store) {
                $reminders = $this->complianceService->getRemindersForStore($store);
                foreach ($reminders as $reminder) {
                    if ($reminder->status === ReminderItem::STATUS_OVERDUE) {
                        $urgentCount++;
                        $this->logger->error(
                            sprintf(
                                'Ebsis_Compliance [OVERDUE]: Store "%s" - %s (Due: %s)',
                                $store->storeKey,
                                $reminder->title,
                                $reminder->dueAt->format('Y-m-d')
                            )
                        );
                    } elseif ($reminder->status === ReminderItem::STATUS_DUE_SOON) {
                        $urgentCount++;
                        $this->logger->warning(
                            sprintf(
                                'Ebsis_Compliance [DUE SOON]: Store "%s" - %s (Due: %s)',
                                $store->storeKey,
                                $reminder->title,
                                $reminder->dueAt->format('Y-m-d')
                            )
                        );
                    }
                }
            }

            $this->logger->info(
                sprintf(
                    'Ebsis_Compliance: Reminder scan finished across %d active store(s); %d urgent reminder(s) logged.',
                    count($stores),
                    $urgentCount
                )
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'Ebsis_Compliance: ComplianceReminderJob failed: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }
}
