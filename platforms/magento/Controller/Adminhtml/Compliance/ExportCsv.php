<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Controller\Adminhtml\Compliance;

use Ebsis\Compliance\Model\ComplianceServiceProvider;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\Response\Http\FileFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultInterface;

/**
 * Generates and streams an ETBIS-compliant CSV report download for a selected store scope and period.
 */
class ExportCsv extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Ebsis_Compliance::export';

    public function __construct(
        Context $context,
        private readonly ComplianceServiceProvider $complianceServiceProvider,
        private readonly FileFactory $fileFactory
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface|\Magento\Framework\App\ResponseInterface
    {
        if (!$this->complianceServiceProvider->isCoreAvailable()) {
            $this->messageManager->addErrorMessage(__($this->complianceServiceProvider->getCoreMissingMessage()));
            return $this->redirectToDashboard();
        }

        $storeKey = trim((string) $this->getRequest()->getParam('store_key', ''));
        $reportType = trim((string) $this->getRequest()->getParam('report_type', 'hs_export'));
        $period = trim((string) $this->getRequest()->getParam('period', ''));

        if ($storeKey === '') {
            $this->messageManager->addErrorMessage(__('Invalid store key requested.'));
            return $this->redirectToDashboard();
        }

        try {
            $export = $this->complianceServiceProvider->get()->exportCsvReport($storeKey, $reportType, $period);

            return $this->fileFactory->create(
                $export['filename'],
                [
                    'type' => 'string',
                    'value' => $export['content'],
                    'rm' => true,
                ],
                DirectoryList::VAR_DIR,
                'text/csv; charset=UTF-8'
            );
        } catch (\Throwable $e) {
            $this->messageManager->addErrorMessage(__($e->getMessage()));
            return $this->redirectToDashboard();
        }
    }

    private function redirectToDashboard(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create();
        return $redirect->setPath('ebsis/compliance/index');
    }
}
