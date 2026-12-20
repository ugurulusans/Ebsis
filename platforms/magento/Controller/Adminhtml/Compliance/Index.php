<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Controller\Adminhtml\Compliance;

use Ebsis\Compliance\Model\ComplianceServiceProvider;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\PageFactory;

/**
 * Renders the ETBIS / EBSIS Compliance Dashboard in Magento Adminhtml.
 * Gracefully displays a plain Turkish warning instead of a fatal Class-not-found error
 * if the required `ebsis/core` package is missing.
 */
class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Ebsis_Compliance::dashboard';

    public function __construct(
        Context $context,
        private readonly ComplianceServiceProvider $complianceServiceProvider,
        private readonly PageFactory $resultPageFactory
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $resultPage = $this->resultPageFactory->create();
        $resultPage->setActiveMenu('Ebsis_Compliance::dashboard');
        $resultPage->getConfig()->getTitle()->prepend(__('ETBIS Compliance'));
        $resultPage->getConfig()->getTitle()->prepend(__('Compliance Dashboard'));

        if (!$this->complianceServiceProvider->isCoreAvailable()) {
            $this->messageManager->addErrorMessage(__($this->complianceServiceProvider->getCoreMissingMessage()));
            $resultPage->getLayout()->unsetElement('ebsis.compliance.dashboard');
        }

        return $resultPage;
    }
}
