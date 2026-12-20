<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Adapter;

use DateTimeImmutable;
use Ebsis\Core\Contracts\VendorProviderInterface;
use Ebsis\Core\Models\VendorSummaryRecord;
use Psr\Log\LoggerInterface;

/**
 * Extensible multi-vendor adapter for AHS (Araci Hizmet Saglayici / Marketplace) reporting.
 *
 * Magento 2 Core does not ship a native multi-vendor seller ledger. Third-party marketplace
 * integrations (e.g., Webkul, CedCommerce, Mirakl, custom ERP bridges) can inject one or more
 * custom VendorProviderInterface implementations into the `$delegates` pool via `etc/di.xml`.
 */
class VendorProviderAdapter implements VendorProviderInterface
{
    /**
     * @param array<string, VendorProviderInterface> $delegates Optional DI-injected marketplace provider delegates
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly array $delegates = []
    ) {
    }

    /**
     * @return VendorSummaryRecord[]
     */
    public function getVendors(string $storeKey, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if ($this->delegates === []) {
            $this->logger->info(
                sprintf(
                    'Ebsis_Compliance: No multi-vendor delegate configured for store "%s". Returning empty vendor list (header-only CSV for AHS periods without vendor records).',
                    $storeKey
                )
            );
            return [];
        }

        $aggregated = [];
        foreach ($this->delegates as $delegateName => $delegate) {
            if (!$delegate instanceof VendorProviderInterface) {
                continue;
            }

            try {
                foreach ($delegate->getVendors($storeKey, $from, $to) as $record) {
                    if ($record instanceof VendorSummaryRecord) {
                        $aggregated[] = $record;
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->error(
                    sprintf(
                        'Ebsis_Compliance: Vendor delegate "%s" failed for store "%s": %s',
                        (string) $delegateName,
                        $storeKey,
                        $e->getMessage()
                    )
                );
            }
        }

        return $aggregated;
    }
}
