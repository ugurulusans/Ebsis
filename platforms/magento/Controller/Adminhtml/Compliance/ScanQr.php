<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Controller\Adminhtml\Compliance;

use Ebsis\Compliance\Model\ComplianceServiceProvider;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * Scans CMS blocks, CMS pages, and theme design config for deprecated ETBIS QR code remnants
 * (ETBIS QR program ended in August/September 2025).
 */
class ScanQr extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Ebsis_Compliance::qr_scan';

    public function __construct(
        Context $context,
        private readonly ComplianceServiceProvider $complianceServiceProvider,
        private readonly JsonFactory $resultJsonFactory
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $resultJson = $this->resultJsonFactory->create();

        if (!$this->complianceServiceProvider->isCoreAvailable()) {
            return $resultJson->setHttpResponseCode(500)->setData([
                'success' => false,
                'count' => 0,
                'findings' => [],
                'error' => $this->complianceServiceProvider->getCoreMissingMessage(),
            ]);
        }

        try {
            $storeKey = trim((string) $this->getRequest()->getParam('store_key', ''));
            $findings = $this->complianceServiceProvider->get()->scanLegacyQrRemnants($storeKey !== '' ? $storeKey : null);

            $serialized = [];
            foreach ($findings as $finding) {
                $serialized[] = $finding->toArray();
            }

            return $resultJson->setData([
                'success' => true,
                'count' => count($serialized),
                'findings' => $serialized,
                'message' => (string) __('Legacy QR scan completed.'),
            ]);
        } catch (\Throwable $e) {
            return $resultJson->setHttpResponseCode(500)->setData([
                'success' => false,
                'count' => 0,
                'findings' => [],
                'error' => $e->getMessage(),
            ]);
        }
    }
}
