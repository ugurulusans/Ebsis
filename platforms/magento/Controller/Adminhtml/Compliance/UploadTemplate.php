<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Controller\Adminhtml\Compliance;

use Ebsis\Compliance\Model\ComplianceServiceProvider;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;

/**
 * Accepts a blank sample CSV downloaded from the e-Devlet ETBIS portal, parses its
 * header row and delimiter via TemplateRegistry::importCustomCsvHeader(), stores a
 * store-scoped (or global) override, and returns a plain Turkish summary of matched columns.
 *
 * Uses ComplianceServiceProvider for core-safe lazy loading so missing `ebsis/core`
 * produces a friendly Turkish error instead of a DI Class-not-found fatal error.
 */
class UploadTemplate extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Ebsis_Compliance::upload_template';

    public function __construct(
        Context $context,
        private readonly ComplianceServiceProvider $complianceServiceProvider,
        private readonly JsonFactory $resultJsonFactory,
        private readonly FormKeyValidator $formKeyValidator
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $resultJson = $this->resultJsonFactory->create();

        if (!$this->complianceServiceProvider->isCoreAvailable()) {
            return $resultJson->setHttpResponseCode(500)->setData([
                'success' => false,
                'message' => $this->complianceServiceProvider->getCoreMissingMessage(),
            ]);
        }

        if (!$this->formKeyValidator->validate($this->getRequest())) {
            return $resultJson->setHttpResponseCode(403)->setData([
                'success' => false,
                'message' => (string) __('Güvenlik anahtarı (form_key) doğrulanamadı. Lütfen sayfayı yenileyip tekrar deneyin.'),
            ]);
        }

        try {
            $complianceService = $this->complianceServiceProvider->get();
            $reportType = trim((string) $this->getRequest()->getParam('report_type', 'hs_export'));
            $storeKey = trim((string) $this->getRequest()->getParam('store_key', ''));
            $actionMode = strtolower(trim((string) $this->getRequest()->getParam('action_mode', 'import')));

            if ($actionMode === 'reset') {
                $summaryTr = $complianceService->resetCustomTemplate(
                    $reportType,
                    $storeKey !== '' ? $storeKey : null
                );

                return $resultJson->setData([
                    'success' => true,
                    'action' => 'reset',
                    'report_type' => $reportType,
                    'store_key' => $storeKey !== '' ? $storeKey : 'global',
                    'summary_tr' => $summaryTr,
                    'message' => $summaryTr,
                ]);
            }

            $csvContent = (string) $this->getRequest()->getParam('csv_content', '');
            $uploadedFile = $this->getRequest()->getFiles('template_file');

            if (is_array($uploadedFile) && !empty($uploadedFile['tmp_name'])) {
                $originalName = (string) ($uploadedFile['name'] ?? '');
                $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
                if ($extension !== '' && $extension !== 'csv') {
                    return $resultJson->setHttpResponseCode(400)->setData([
                        'success' => false,
                        'message' => (string) __('Yalnızca .csv uzantılı e-Devlet şablon dosyaları yüklenebilir.'),
                    ]);
                }

                $tmpPath = (string) $uploadedFile['tmp_name'];
                if (is_uploaded_file($tmpPath) && is_readable($tmpPath)) {
                    $csvContent = (string) file_get_contents($tmpPath);
                }
            }

            if (trim($csvContent) === '') {
                return $resultJson->setHttpResponseCode(400)->setData([
                    'success' => false,
                    'message' => (string) __('Lütfen e-Devlet portalından indirdiğiniz boş .csv dosyasını seçin veya başlık satırını metin kutusuna yapıştırın.'),
                ]);
            }

            $result = $complianceService->importCustomTemplate(
                $reportType,
                $csvContent,
                $storeKey !== '' ? $storeKey : null
            );

            return $resultJson->setData([
                'success' => true,
                'action' => 'import',
                'template_id' => $result['template_id'],
                'schema_version' => $result['schema_version'],
                'store_key' => $result['store_key'],
                'delimiter' => $result['delimiter'],
                'column_count' => $result['column_count'],
                'columns' => $result['columns'],
                'summary_tr' => $result['summary_tr'],
                'message' => $result['summary_tr'],
            ]);
        } catch (\Throwable $e) {
            return $resultJson->setHttpResponseCode(400)->setData([
                'success' => false,
                'message' => sprintf('Şablon içe aktarılamadı: %s', $e->getMessage()),
            ]);
        }
    }
}
