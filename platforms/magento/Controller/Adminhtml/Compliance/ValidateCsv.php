<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Controller\Adminhtml\Compliance;

use Ebsis\Compliance\Model\ComplianceService;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * Validates pasted or uploaded ETBIS CSV content against header, dot-decimal, and empty-period rules.
 */
class ValidateCsv extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Ebsis_Compliance::validate';

    public function __construct(
        Context $context,
        private readonly ComplianceService $complianceService,
        private readonly JsonFactory $resultJsonFactory
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $resultJson = $this->resultJsonFactory->create();

        try {
            $reportType = trim((string) $this->getRequest()->getParam('report_type', ComplianceService::REPORT_CROSS_BORDER));
            $csvContent = (string) $this->getRequest()->getParam('csv_content', '');

            $uploadedFile = $this->getRequest()->getFiles('csv_file');
            if ($csvContent === '' && is_array($uploadedFile) && !empty($uploadedFile['tmp_name']) && is_uploaded_file((string) $uploadedFile['tmp_name'])) {
                $csvContent = (string) file_get_contents((string) $uploadedFile['tmp_name']);
            }

            $validation = $this->complianceService->validateCsvContent($csvContent, $reportType);

            return $resultJson->setData([
                'success' => true,
                'report_type' => $reportType,
                'valid' => $validation['valid'],
                'row_count' => $validation['row_count'],
                'errors' => $validation['errors'],
                'warnings' => $validation['warnings'],
                'message' => $validation['valid']
                    ? (string) __('CSV validation completed successfully with no errors.')
                    : (string) __('CSV validation detected formatting issues.'),
            ]);
        } catch (\Throwable $e) {
            return $resultJson->setHttpResponseCode(400)->setData([
                'success' => false,
                'valid' => false,
                'errors' => [$e->getMessage()],
                'warnings' => [],
            ]);
        }
    }
}
